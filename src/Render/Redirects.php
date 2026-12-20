<?php

declare(strict_types=1);

namespace Leporello\Render;

use Leporello\AtomicFiles;
use Leporello\Changes\ChangeLog;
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

        $state = UrlState::of($site->content, $site->schema());
        $old = [];
        foreach ($log->since(0) as [, , $changes]) {
            $before = $state->through($changes, false);
            if ($before === $state) {
                continue;
            }
            $state = $before;
            foreach ($state->urls() as $path => $byLang) {
                foreach ($byLang as $lang => $url) {
                    $old[$url] ??= [(string) $state->id($path), $lang];
                }
            }
        }

        // Only once the head is applied in full: Publish commits an entry before it changes `content/`,
        // so URLs read before then would be stored for a seq they do not belong to.
        $tmp = "$site->content/.changes/tmp";
        if ($stored !== null && is_dir(dirname($stored)) && (is_dir($tmp) || mkdir($tmp, 0777, true)) && self::isFinished($log, $head, "$site->content/.changes/pending")) {
            $files->replace($stored, Json::encode(['seq' => $head, 'old' => $old]));
        }

        return $old;
    }

    /**
     * The old URLs a stored table holds, if it was built for $head.
     *
     * @return array<string, array{string, string}>|null
     */
    private static function kept(string $json, int $head): ?array
    {
        $kept = json_decode($json, true);
        if (!is_array($kept) || ($kept['seq'] ?? null) !== $head || !is_array($kept['old'] ?? null)) {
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
