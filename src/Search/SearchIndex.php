<?php

declare(strict_types=1);

namespace Leporello\Search;

use Leporello\AtomicFiles;
use Leporello\Changes\ChangeLog;
use Leporello\Changes\FieldChange;
use Leporello\Changes\MediaChanges;
use Leporello\Changes\SiteLock;
use Leporello\Content\Page;
use Leporello\Media\Library;
use Leporello\Media\Upload;
use Leporello\Media\Uses;
use Leporello\Render\UrlTree;
use Leporello\SiteFiles;
use Leporello\TestHooks;

/**
 * The Site's search index in `search/`, beside `content/`: on a webspace in the docroot, where
 * `.htaccess` serves it at `/search/`, and in a Site's repository at its root. Each language has
 * its own folder:
 *
 * - `search/<lang>/manifest.json` names the current version, and the seq and Schema it was built from
 * - `search/<lang>/<version>/` holds that version's files (LanguageIndex)
 *
 * Every Publish brings it up to the log's head, under a lock of its own once the Site lock is free
 * (refresh()). One that only touched files no
 * Page uses, such as an upload, changes nothing a visitor can find, so only the manifest's seq moves.
 * Otherwise a version is written in full into the temp folder and renamed into place, then the
 * manifest switches to it in one `rename`.
 * A crash before that leaves the old manifest serving the old version, and the next holder of the Site lock
 * sees the index behind the head and builds it again. A version is public, so the one before goes with the
 * switch: it would tell anyone who knows its folder what a Publish took away, a Page, a hidden Section or a
 * sentence. A visitor whose page loaded the old manifest finds it gone, and the search client loads the new one.
 *
 * `storage/search/release` names the release that last saw the index up to date with its own Schema. Another release
 * that goes live brings it up after the answer to its first request (Front). The release before may still be
 * finishing a Publish then: it leaves the index to the live one, and takes the name away so that one looks again.
 *
 * Only listed Pages are searched: a draft is not public, and an unlisted Page is only for whoever has its link. A PDF, a sound file or a film is searched in a language while a
 * searched Page in that language holds or links it (PageText), after the Pages, by its URL in the library.
 */
final readonly class SearchIndex
{
    public const string FOLDER = 'search';

    /** Goes up when the index's layout or its terms change, so every Site builds its index again. */
    private const int FORMAT = 3;

    private string $folder;
    /** The Content's temp folder, which sits on the same file system as `search/`. */
    private string $tmp;
    private AtomicFiles $files;

    public function __construct(private SiteFiles $site)
    {
        $this->folder = dirname($site->content) . '/' . self::FOLDER;
        $this->tmp = "$site->content/.changes/tmp";
        $this->files = new AtomicFiles($this->tmp);
    }

    /**
     * Brings each language's index up to $seq if it is behind or another Schema built it. The caller holds the
     * Site lock. Building takes most of a Publish and would keep every visitor of a Page that isn't cached
     * waiting, so it is left for when the Site lock is free. Only when a Page went offline or was deleted does
     * it run here, since the search must not find that Page any more.
     *
     * Safe to repeat and to cut short.
     *
     * @param ?int $from the head when the caller took the lock. An index that was current then stays as it is
     *     when no change since is on a Page or on a file a Page uses.
     * @return ?\Closure(): void what is left to do, which needs no Site lock
     */
    public function refresh(int $seq, ?int $from = null): ?\Closure
    {
        [$dump, $uses, $schema] = $this->inputs();
        $isDone = true;
        $hides = false;
        foreach (self::languages($dump) as $lang) {
            $manifest = self::manifestIn("$this->folder/$lang");
            $isDone = $isDone && $manifest !== null && $this->isCurrent($lang, $seq, $schema) && $this->others("$this->folder/$lang", $manifest['version']) === [];
            // Without a manifest the first build may still be running, and would bring in a Page hidden meanwhile. The
            // entry at $from may be of a Publish that died, which the caller has just finished.
            $hides = $hides || self::hidSince($this->site, $manifest['seq'] ?? max(0, ($from ?? 1) - 1));
        }
        if ($isDone) {
            $this->markSeen();

            return null;
        }
        $update = fn (?\Closure $meanwhile = null) => SiteLock::forSearch($this->site)->hold(fn () => $this->update($seq, $from, $dump, $uses, $schema), $meanwhile);
        if (!$hides) {
            return $update;
        }
        $update($this->keepingSiteLock());

        return null;
    }

    /**
     * Whether this release has seen the index up to date. A cheap question, for every request.
     *
     * @phpstan-impure
     */
    public function isSeen(): bool
    {
        return @file_get_contents($this->seenFile()) === $this->seen();
    }

    /** Whether somebody builds an index right now. */
    public function isBeingBuilt(): bool
    {
        return SiteLock::forSearch($this->site)->holdIfFree(static fn (): bool => true) === null;
    }

    private function markSeen(): void
    {
        if (!$this->isSeen()) {
            $this->site->storage('search');
            $this->files->replace($this->seenFile(), $this->seen());
        }
    }

    private function seenFile(): string
    {
        return $this->site->storagePath('search') . '/release';
    }

    private function seen(): string
    {
        return basename($this->site->code) . "\n";
    }

    /**
     * Leaves the index to the release that went live meanwhile, whose Schema this one doesn't know. What may still
     * tell of a Page that is gone from it goes at once, and the search finds nothing until that release has built it.
     */
    private function handOver(): void
    {
        @unlink($this->seenFile());
        foreach (glob("$this->folder/*", GLOB_ONLYDIR) ?: [] as $dir) {
            if (self::hidSince($this->site, self::manifestIn($dir)['seq'] ?? 0)) {
                $this->files->removeFolder($dir);
            }
        }
    }

    /**
     * For a holder of the Site lock who waits for the search lock: the wait and the own build together may outlast the lease.
     *
     * @return \Closure(): void
     */
    private function keepingSiteLock(): \Closure
    {
        return SiteLock::of($this->site)->renew(...);
    }

    /**
     * What an index is built from besides the Pages. The caller holds the Site lock.
     *
     * @return array{array<mixed>, array<string, mixed>, string} the dump, where each file is used, and hash()
     */
    private function inputs(): array
    {
        $dump = self::dump($this->site);
        $uses = (new Uses($this->site->content, $this->files))->refresh()['uses'];

        return [$dump, $uses, self::hash($dump, $this->site, $uses)];
    }

    /**
     * Builds what refresh() found to do. The caller holds the search lock, and may have let go of the Site lock.
     * Then a Publish may write Pages meanwhile. Its log entry is there before it writes the first one, so
     * while the head is still $seq, every Page read is as it was then. Otherwise that Publish builds the index.
     * The same goes for a release that went live meanwhile.
     *
     * @param array<mixed> $dump
     * @param array<string, mixed> $uses where each file is used, by its ID
     */
    private function update(int $seq, ?int $from, array $dump, array $uses, string $schema): void
    {
        if (!$this->site->isLive()) {
            $this->handOver();

            return;
        }
        if ($this->isOvertaken($seq)) {
            return;
        }
        $stale = [];
        foreach (self::languages($dump) as $lang) {
            $manifest = self::manifestIn("$this->folder/$lang");
            if ($manifest !== null) {
                // A run that died right after its switch left the version it was about to delete, and a release before this one kept it.
                $this->removeAllBut("$this->folder/$lang", $manifest['version']);
            }
            if (!$this->isCurrent($lang, $seq, $schema)) {
                $stale[] = $lang;
            }
        }
        if ($stale !== [] && $from !== null && $this->findsTheSame($from, $uses)) {
            foreach (array_filter($stale, fn (string $lang) => $this->isCurrent($lang, $from, $schema)) as $i => $lang) {
                $this->changeManifest("$this->folder/$lang", ['seq' => $seq]);
                unset($stale[$i]);
            }
        }
        if ($stale === []) {
            $this->markSeen();

            return;
        }
        try {
            $indexes = self::indexes($this->site, $dump, array_filter(array_map(fn (string $lang): string => "$this->folder/$lang", array_combine($stale, $stale)), static fn (string $dir): bool => (self::manifestIn($dir)['schema'] ?? null) === $schema));
        } catch (\Throwable $e) {
            // A Page moved away while it was read.
            $indexes = $this->isOvertaken($seq) ? [] : throw $e;
        }
        if (!$this->site->isLive()) {
            $this->handOver();

            return;
        }
        if ($this->isOvertaken($seq)) {
            return;
        }
        foreach ($stale as $lang) {
            $this->switchTo($lang, $indexes[$lang], $seq, $schema);
        }
        $this->markSeen();
    }

    /**
     * Whether another Publish went live after $seq.
     *
     * @phpstan-impure
     */
    private function isOvertaken(int $seq): bool
    {
        return self::log($this->site)->head() !== $seq;
    }

    /**
     * Builds the index at $seq as refresh() does, and deletes what no build of this release brings up to date any
     * more: a language the Schema dropped, or all of it when another release is live. After a redaction, whose old
     * value it may hold. The caller holds the Site lock. Safe to repeat and to cut short.
     */
    public function forget(int $seq): void
    {
        [$dump, $uses, $schema] = $this->inputs();
        SiteLock::forSearch($this->site)->hold(function () use ($seq, $dump, $uses, $schema): void {
            $this->update($seq, null, $dump, $uses, $schema);
            foreach (glob("$this->folder/*", GLOB_ONLYDIR) ?: [] as $dir) {
                if (!in_array(basename($dir), self::languages($dump), true) || !$this->site->isLive()) {
                    $this->files->removeFolder($dir);
                }
            }
        }, $this->keepingSiteLock());
    }

    /**
     * Whether every change since $from is on a file that no Page uses.
     *
     * @param array<string, mixed> $uses where each file is used, by its ID
     */
    private function findsTheSame(int $from, array $uses): bool
    {
        foreach ((new ChangeLog("{$this->site->content}/.changes/log", $this->files))->since($from) as [, , $changes]) {
            $findable = array_filter($changes, static fn (FieldChange $change): bool => !MediaChanges::addresses($change) || isset($uses[$change->page]));
            // An entry without changes is a redaction, after which no old text may stay.
            if ($changes === [] || $findable !== []) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string, mixed> $entries what changes in the manifest of the language folder $dir */
    private function changeManifest(string $dir, array $entries): void
    {
        $json = json_decode((string) file_get_contents("$dir/manifest.json"), true);
        $this->files->replace("$dir/manifest.json", json_encode($entries + (is_array($json) ? $json : []), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR) . "\n");
    }

    /**
     * @param array<mixed> $dump
     * @param array<string, string> $before the folder of each language whose current version this Schema built
     * @return array<string, LanguageIndex> each language's index of the Site's Content as it is now
     */
    private static function indexes(SiteFiles $site, array $dump, array $before = []): array
    {
        $languages = self::languages($dump);
        $text = new PageText($dump);
        $pages = array_fill_keys($languages, []);
        $linked = array_fill_keys($languages, []);
        foreach (UrlTree::of($site)->pages() as [$page, $urls]) {
            if ($page->status !== 'listed') {
                continue;
            }
            foreach ($urls as $lang => $url) {
                $found = $text->of($page, $lang === $languages[0] ? null : $lang);
                if ($found !== null) {
                    $pages[$lang][] = ['url' => $url, 'title' => $found[0], 'text' => $found[1]];
                    $linked[$lang] += array_fill_keys($found[2], true);
                }
            }
        }
        $library = Library::of($site);
        foreach ($linked as $lang => $ids) {
            ksort($ids, SORT_STRING);
            foreach (array_keys($ids) as $id) {
                $file = $library->get((string) $id);
                if ($file === null || Upload::kind($file->file()['type']) === 'image') {
                    continue;
                }
                $fields = PageText::file($file, $lang === $languages[0] ? null : $lang, $library->text($file->id));
                $pages[$lang][] = ['url' => (string) $library->url($file->id), 'title' => $fields['title'] ?? '', 'text' => implode("\n", array_diff_key($fields, ['title' => true]))];
            }
        }
        $indexes = [];
        foreach ($pages as $lang => $ofLang) {
            $indexes[$lang] = LanguageIndex::build($ofLang, $lang, $before[$lang] ?? null);
        }

        return $indexes;
    }

    /**
     * What decides what the index holds besides Content: the Schema, the index's own format, and
     * which PDFs that a Page uses have their text read, since reading one is no entry in the Change log.
     *
     * @param array<mixed> $dump
     * @param array<string, mixed> $uses where each file is used, by its ID
     */
    private static function hash(array $dump, SiteFiles $site, array $uses): string
    {
        $texts = implode("\n", Library::of($site)->texts($uses));

        return substr(hash('sha256', self::FORMAT . "\n" . json_encode($dump, JSON_THROW_ON_ERROR) . "\n$texts"), 0, 16);
    }

    /**
     * @param array<mixed> $dump
     * @return non-empty-list<string> the source language first
     */
    private static function languages(array $dump): array
    {
        $languages = array_values(array_filter(is_array($dump['languages'] ?? null) ? $dump['languages'] : [], is_string(...)));

        return $languages === [] ? throw new \LogicException('The dump names no language.') : $languages;
    }

    /**
     * The index for the Export, under `/search/`: each language's current version and its manifest.
     *
     * @return array<string, string> bytes by path
     */
    public static function exported(SiteFiles $site): array
    {
        $dump = self::dump($site);
        $files = new AtomicFiles("$site->content/.changes/tmp");
        $schema = self::hash($dump, $site, Uses::merged((new Uses($site->content, $files))->now()));
        $indexes = self::indexes($site, $dump);
        $seq = self::log($site)->head();
        $files = [];
        foreach ($indexes as $lang => $index) {
            $prefix = '/' . self::FOLDER . "/$lang";
            $files["$prefix/manifest.json"] = $index->manifest($seq, $schema);
            foreach ($index->files as $path => $bytes) {
                $files["$prefix/$index->version/$path"] = $bytes;
            }
        }

        return $files;
    }

    private function isCurrent(string $lang, int $seq, string $schema): bool
    {
        $manifest = self::manifestIn("$this->folder/$lang");

        return $manifest !== null
            && $manifest['seq'] === $seq
            && $manifest['schema'] === $schema
            && is_dir("$this->folder/$lang/{$manifest['version']}");
    }

    private function switchTo(string $lang, LanguageIndex $index, int $seq, string $schema): void
    {
        $dir = "$this->folder/$lang";
        self::ensureFolder($dir);
        if (!is_dir("$dir/$index->version")) {
            $temp = "$this->tmp/" . bin2hex(random_bytes(8)) . '.tmp';
            self::ensureFolder($temp);
            foreach ($index->files as $path => $bytes) {
                self::ensureFolder(dirname("$temp/$path"));
                if (file_put_contents("$temp/$path", $bytes) !== strlen($bytes)) {
                    throw new \RuntimeException("Could not write $temp/$path.");
                }
                if ($path === array_key_first($index->files)) {
                    TestHooks::crashPoint('indexStarted');
                }
            }
            if (!rename($temp, "$dir/$index->version")) {
                throw new \RuntimeException("Could not rename a temp folder to $dir/$index->version.");
            }
        }
        TestHooks::crashPoint('indexWritten');
        $this->files->replace("$dir/manifest.json", $index->manifest($seq, $schema));
        TestHooks::crashPoint('indexSwitched');
        $this->removeAllBut($dir, $index->version);
    }

    /** Deletes every version folder of $dir but $version. */
    private function removeAllBut(string $dir, string $version): void
    {
        foreach ($this->others($dir, $version) as $entry) {
            $this->files->removeFolder("$dir/$entry");
        }
    }

    /** @return list<string> the folders of $dir besides $version */
    private function others(string $dir, string $version): array
    {
        $entries = array_diff(scandir($dir) ?: [], ['.', '..', $version]);

        return array_values(array_filter($entries, static fn (string $entry): bool => is_dir("$dir/$entry")));
    }

    /** Whether a Page went offline, out of the lists or away after $seq. */
    private static function hidSince(SiteFiles $site, int $seq): bool
    {
        foreach (self::log($site)->since($seq) as [, , $changes]) {
            foreach ($changes as $change) {
                if (($change->field === Page::STATUS && in_array($change->after, ['draft', 'unlisted'], true)) || ($change->field === '$page' && $change->after === null)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function log(SiteFiles $site): ChangeLog
    {
        return new ChangeLog("$site->content/.changes/log", new AtomicFiles("$site->content/.changes/tmp"));
    }

    /** @return array{version: string, seq: int, schema: string}|null the manifest of the language folder $dir */
    private static function manifestIn(string $dir): ?array
    {
        $json = @file_get_contents("$dir/manifest.json");
        $manifest = $json === false ? null : json_decode($json, true);
        if (!is_array($manifest) || !is_string($manifest['version'] ?? null) || !is_int($manifest['seq'] ?? null) || !is_string($manifest['schema'] ?? null)) {
            return null;
        }

        return ['version' => $manifest['version'], 'seq' => $manifest['seq'], 'schema' => $manifest['schema']];
    }

    /** @return array<mixed> the Schema dump, decoded to arrays */
    private static function dump(SiteFiles $site): array
    {
        $dump = json_decode(json_encode($site->schema()->toDump(), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);

        return is_array($dump) ? $dump : [];
    }

    private static function ensureFolder(string $folder): void
    {
        if (!is_dir($folder) && !mkdir($folder, 0777, true) && !is_dir($folder)) {
            throw new \RuntimeException("Could not create $folder.");
        }
    }
}
