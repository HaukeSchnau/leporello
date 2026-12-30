<?php

declare(strict_types=1);

namespace Leporello\Render;

use Leporello\AtomicFiles;
use Leporello\Changes\ChangeLog;
use Leporello\Changes\ChangeSet;
use Leporello\Changes\FieldChange;
use Leporello\Json;
use Leporello\SiteFiles;

/**
 * Where the URLs a Page had before go now. The Change log is their source: walking it back from the
 * Site as it is gives the URLs at every seq, and each URL that serves no Page now leads to the Page that
 * had it last, at that Page's URL now. So a Page renamed twice redirects from both old URLs straight to
 * the newest, and a Page that takes over an old URL wins over the redirect.
 *
 * - The Page is still there in that language: 301 to its URL there.
 * - The Page lost its Translation into that language: 302 to its source-language URL, because the
 *   Translation may come back and browsers keep a 301 for good.
 * - The Page is deleted: 410, so search engines drop the URL instead of retrying it.
 * - The Page is a draft now: no redirect, so the old URL gives away nothing about it.
 *
 * A URL that a Page had only as a draft is none of these: nobody ever saw it, so it stays a 404.
 *
 * Pruning deletes old entries but keeps the old URLs only they knew of, so a redirect outlives the
 * history it came from.
 *
 * On a webspace the old URLs are kept in `cache/.redirects` for the log's head, so a visit to an old URL
 * reads one file instead of the whole log. It is derived: a cleared cache builds it again.
 */
final readonly class Redirects
{
    /**
     * @param array<string, array{string, string}> $old each URL a Page had, and that Page's ID and language there
     * @param string $source the source language
     */
    private function __construct(
        private array $old,
        private UrlTree $tree,
        private string $source,
    ) {}

    public static function of(SiteFiles $site, ?UrlTree $tree = null): self
    {
        return new self(self::old($site), $tree ?? UrlTree::of($site), $site->schema()->sourceLanguage());
    }

    /**
     * The status and `Location` for a URL that once served a Page and serves none now, or null.
     *
     * @return array{301|302, string}|array{410, null}|null
     */
    public function at(string $url): ?array
    {
        $old = $this->old[$url] ?? null;
        if ($old === null || $this->tree->page($url) !== null) {
            return null;
        }
        [$id, $lang] = $old;
        $found = $this->tree->byId($id);
        if ($found === null) {
            return [410, null];
        }
        [$page, $urls] = $found;

        return match (true) {
            $page->status === 'draft' => null,
            isset($urls[$lang]) => [301, $urls[$lang]],
            default => [302, $urls[$this->source]],
        };
    }

    /** The Page that had $url last, one that is deleted or a draft by now too, or null when none had it. */
    public function pageOnceAt(string $url): ?string
    {
        return $this->old[$url][0] ?? null;
    }

    /**
     * Every redirect, for the Export to write as rules.
     *
     * @return array<string, array{301|302, string}|array{410, null}> old URL => status and `Location`
     */
    public function all(): array
    {
        $all = [];
        foreach (array_keys($this->old) as $url) {
            $redirect = $this->at($url);
            if ($redirect !== null) {
                $all[$url] = $redirect;
            }
        }

        return $all;
    }

    /** @return array<string, array{string, string}> */
    private static function old(SiteFiles $site): array
    {
        $files = new AtomicFiles("$site->content/.changes/tmp");
        $log = new ChangeLog("$site->content/.changes/log", $files);
        $head = $log->head();
        $stored = $site->webspace === null ? null : "$site->webspace/cache/.redirects";
        $kept = $stored === null ? null : self::kept((string) @file_get_contents($stored), $head);
        if ($kept !== null) {
            return $kept;
        }

        $old = array_map(static fn (array $to) => [$to[0], $to[1]], self::walk($site, $log));

        // Only once the head is applied in full: Publish commits an entry before it changes `content/`,
        // so URLs read before then would be stored for a seq they do not belong to.
        $tmp = "$site->content/.changes/tmp";
        if ($stored !== null && is_dir(dirname($stored)) && (is_dir($tmp) || mkdir($tmp, 0777, true)) && self::isFinished($log, $head, "$site->content/.changes/pending")) {
            $files->replace($stored, Json::encode(['seq' => $head, 'old' => $old]));
        }

        return $old;
    }

    /**
     * Keeps the old URLs that only the entries up to $last know of, before pruning deletes those
     * entries, so a Page's old URL keeps its redirect however far back its history is pruned. They
     * go to `content/.changes/pruned-urls.json`, which is Content: nothing else can work them out
     * again. Running it again before the entries are gone writes the same file.
     */
    public static function keepPruned(SiteFiles $site, int $last): void
    {
        $files = new AtomicFiles("$site->content/.changes/tmp");
        $kept = [];
        foreach (self::walk($site, new ChangeLog("$site->content/.changes/log", $files)) as $url => [$id, $lang, $seq]) {
            if ($seq <= $last) {
                $kept[$url] = [$id, $lang];
            }
        }
        $files->replace(self::prunedFile($site), Json::encode(['seq' => $last, 'old' => (object) $kept]));
    }

    /**
     * Each URL a Page had online before, with that Page's ID and language there and the seq whose entry
     * stepping back past found it, or 0 for one that pruning kept. Walking back from the Site as it is,
     * the newest Page to have a URL is the one it leads to.
     *
     * @return array<string, array{string, string, int}>
     */
    private static function walk(SiteFiles $site, ChangeLog $log): array
    {
        $state = UrlState::of($site->content, $site->schema());
        $old = [];
        foreach (array_reverse($log->seqs()) as $seq) {
            unset($changes);
            [$id, $changes] = $log->at($seq);
            if (ChangeSet::isAdoption($id)) {
                // The Pages it records were there before it, so their older URLs lie further back.
                $changes = array_values(array_filter($changes, static fn (FieldChange $change): bool => $change->before !== null || !in_array($change->field, ['$page', '$path'], true)));
            }
            $before = $state->through($changes, false);
            if ($before === $state) {
                continue;
            }
            $state = $before;
            foreach ($state->urls() as $path => $byLang) {
                // Nobody ever saw a draft at its URL.
                foreach ($state->isDraft((string) $path) ? [] : $byLang as $lang => $url) {
                    $old[$url] ??= [(string) $state->id((string) $path), $lang, $seq];
                }
            }
        }
        $pruned = self::urls((string) @file_get_contents(self::prunedFile($site))) ?? [];
        foreach ($pruned as $url => [$id, $lang]) {
            $old[$url] ??= [$id, $lang, 0];
        }

        return $old;
    }

    private static function prunedFile(SiteFiles $site): string
    {
        return "$site->content/.changes/pruned-urls.json";
    }

    /**
     * The old URLs a stored table holds, if it was built for $head.
     *
     * @return array<string, array{string, string}>|null
     */
    private static function kept(string $json, int $head): ?array
    {
        $kept = json_decode($json, true);

        return is_array($kept) && ($kept['seq'] ?? null) === $head ? self::urls($json) : null;
    }

    /**
     * The old URLs a stored `{seq, old}` file holds, or null when it holds none.
     *
     * @return array<string, array{string, string}>|null
     */
    private static function urls(string $json): ?array
    {
        $kept = json_decode($json, true);
        if (!is_array($kept) || !is_array($kept['old'] ?? null)) {
            return null;
        }
        $old = [];
        foreach ($kept['old'] as $url => $to) {
            if (!is_array($to) || !is_string($to[0] ?? null) || !is_string($to[1] ?? null)) {
                return null;
            }
            $old[(string) $url] = [$to[0], $to[1]];
        }

        return $old;
    }

    private static function isFinished(ChangeLog $log, int $head, string $pending): bool
    {
        if ($head === 0) {
            return true;
        }
        $live = $log->changeSet($head);

        return $live !== null && !is_file("$pending/$live->id.json");
    }
}
