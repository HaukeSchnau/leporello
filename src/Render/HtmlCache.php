<?php

declare(strict_types=1);

namespace Leporello\Render;

use Leporello\AtomicFiles;
use Leporello\Changes\ChangeLog;
use Leporello\Changes\Schedule;
use Leporello\Content\Ids;
use Leporello\Content\Page;
use Leporello\Content\Pages;
use Leporello\Forms\Submissions;
use Leporello\Http\ApacheZone;
use Leporello\Http\Htaccess;
use Leporello\Media\Library;
use Leporello\SiteFiles;
use Leporello\TestHooks;

/**
 * The webspace's `cache/`: one `index.html` per canonical path, and a Feed under its own name, which
 * `.htaccess` serves without PHP. Two rules keep it true to `content/`:
 *
 * - A Page's cache file is deleted before its `page.json` changes, so a crash never leaves a
 *   cached page older than the file it came from.
 * - `cache/.seq` holds the seq the cache is true at. While it is below the log's head, refresh() deletes
 *   what the newer entries make stale, and the next visit renders it. It never renders itself: a change
 *   can show on every Page, and a request that rendered them all would run into the host's time limit.
 *   Only Publish runs it, once the head is applied in full, for itself and for every PHP request
 *   that finds the cache behind, so one that a crash cut short finishes on the next one.
 *   An entry touches its Pages in every language. Some clear the whole cache, because any Page may show
 *   what they change:
 *   - creating, moving or deleting a Page, or replacing it whole, and changing its slug
 *     Translation, change its URL, and any Page may link to it
 *   - adding or removing a Translation can make a Page exist in a language or stop, which changes
 *     the URL links to it take there
 *   - a Page's place among its siblings orders the menu and lists, those its child Pages are in too
 *   - a Page at the top of the URL tree is in the menu on every Page
 *   - the Site Fields, whose Page sits at the top too, may show on every Page
 * - `cache/.lists` maps each cached path to what it shows of other Pages (Listing::shown()): the Templates
 *   whose Pages it lists, and single Pages such as its parent, its children or a link's target. Beside them
 *   are the media files its render read (Links::read()), for their URL, which changes with the version, or
 *   for their Fields. refresh() deletes the paths that show a touched Page or file or list its Template, and
 *   leaves the rest.
 * - `cache/.release` names the release that rendered it. A Deploy brings new templates and a new
 *   layout, so the first PHP request on another release clears the whole cache.
 *
 * It also keeps the next wake-up: the earliest `publishAt` still pending, the earliest date
 * boundary that a cached Page compared with (see Dates), or the earliest end of a form
 * submission's retention period (see Submissions), whichever comes first. A `publishAt`
 * that has passed stays the wake-up until `due` applies its set, and a boundary until refresh()
 * lets go of its Page, so no other writer ever moves the wake-up past them. `.htaccess` serves the
 * cache only until then, and `cache/.wake` holds it for PHP. `cache/.boundaries` maps each cached
 * path to its next boundary; it lives and dies with the cache, and storing a Page adds its own.
 * `.htaccess` writes the wake-up on Apache's wall clock, in the zone `cache/.zone` holds: what PHP
 * last learned from Apache (see ApacheZone). Clearing the cache keeps it, and without it the
 * wake-up is written in UTC until the next PHP request through Apache learns the zone again.
 *
 * Every write here happens under the Site lock, which the caller holds.
 */
final readonly class HtmlCache
{
    /** The canonical path of a Page or a part of its list. The cache holds only these, and their Feeds. */
    private const string CANONICAL = '~\A/(?:[a-z0-9]+(?:-[a-z0-9]+)*/)*\z~';

    private string $folder;
    private AtomicFiles $files;
    private ChangeLog $log;
    private Schedule $schedule;
    private Submissions $submissions;

    private function __construct(private SiteFiles $site, private string $webspace)
    {
        $this->folder = "$webspace/cache";
        $tmp = "$site->content/.changes/tmp";
        self::ensureFolder($tmp);
        $this->files = new AtomicFiles($tmp);
        $this->log = new ChangeLog("$site->content/.changes/log", $this->files);
        $this->schedule = new Schedule("$site->content/.changes/pending", $site->schema()->sourceLanguage());
        $this->submissions = Submissions::of($site);
    }

    /** The webspace's cache, or null for a Site's repository, which has none. */
    public static function of(SiteFiles $site): ?self
    {
        return $site->webspace === null ? null : new self($site, $site->webspace);
    }

    /** Whether refresh() has work to do, checked without the lock. */
    public function isStale(): bool
    {
        $wakeUp = $this->storedWakeUp();

        return $this->renderedAt() !== $this->log->head()
            || !$this->renderedByThisRelease()
            || $this->wakeUpHasPassed()
            || !$this->htaccess($wakeUp === false ? null : $wakeUp)->isWrittenTo($this->webspace);
    }

    /** Whether the stored wake-up has come, or none is stored; the caller then runs `due`. Checked without the lock. */
    public function wakeUpHasPassed(): bool
    {
        $wakeUp = $this->storedWakeUp();

        return $wakeUp === false || ($wakeUp !== null && $wakeUp <= TestHooks::time());
    }

    /**
     * Brings the cache, the next wake-up and `.htaccess` up to the log's head and the clock, and
     * deletes the form submissions whose period has ended. Safe to repeat and to cut short.
     *
     * A release that a Deploy replaced meanwhile only lets go of all cached HTML, since what it just did may have
     * changed any of it. The cache and the rules in `.htaccess` are the live release's to write.
     *
     * @return int|null the next wake-up as a Unix time
     */
    public function refresh(): ?int
    {
        self::ensureFolder($this->folder);
        if (!$this->site->isLive()) {
            $this->clear($this->folder);

            return null;
        }
        $now = TestHooks::time();
        $head = $this->log->head();
        $rendered = $this->renderedAt();
        if ($rendered === null || $rendered > $head || !$this->renderedByThisRelease()) {
            // A cache with no known seq may hold anything, and another release's templates and layout made what it holds, so none of it is kept.
            $this->clear($this->folder);
            $this->files->replace("$this->folder/.release", $this->release());
        } elseif ($rendered < $head) {
            $pages = new Pages($this->site->content, $this->files);
            $source = $this->site->schema()->sourceLanguage();
            $touched = [];
            $clearAll = false;
            foreach ($this->log->since($rendered) as [, , $changes]) {
                foreach ($changes as $change) {
                    $touched[$change->page] = true;
                    if (Ids::isMedia($change->page)) {
                        continue;
                    }
                    $clearAll = $clearAll
                        || in_array($change->field, ['$path', '$page', UrlTree::SLUG, ...Page::OWN], true)
                        || ($change->translates($source) && ($change->before === null || $change->after === null))
                        || !str_contains($pages->pathOf($change->page) ?? '/', '/');
                }
            }
            if ($clearAll) {
                $this->clear($this->folder);
            } else {
                array_map($this->forgetPath(...), $this->showing($pages, array_keys($touched)));
            }
        }
        if ($rendered !== $head) {
            $this->files->replace("$this->folder/.seq", "$head\n");
        }
        $this->forgetPassedBoundaries($now);

        return $this->writeWakeUp($now);
    }

    /** The HTML cached for a path, or null when there is none. */
    public function cached(string $path): ?string
    {
        $html = self::isCanonical($path) ? @file_get_contents($this->file($path)) : false;

        return $html === false ? null : $html;
    }

    /** The zone of Apache's wall clock, as last learned. */
    public function apacheZone(): ApacheZone
    {
        return ApacheZone::fromFile(@file_get_contents("$this->folder/.zone"));
    }

    /**
     * What Apache's `%{TIME}` says about its zone, when that differs from the stored one. Checked
     * without the lock; storeApacheZone() stores it under the lock.
     */
    public function zoneLearnedFrom(string $apacheTime): ?ApacheZone
    {
        $stored = $this->apacheZone();
        $learned = $stored->learn($apacheTime, TestHooks::time(), $this->site->config()->zone);

        return $learned === null || $learned->toFile() === $stored->toFile() ? null : $learned;
    }

    /** Stores the zone of Apache's wall clock. The next refresh() writes `.htaccess` in it. */
    public function storeApacheZone(ApacheZone $zone): void
    {
        self::ensureFolder($this->folder);
        $this->files->replace("$this->folder/.zone", $zone->toFile());
    }

    /**
     * Stores the Page rendered for a canonical path, which the Renderer resolved, and moves the
     * wake-up to its boundary if that comes first. A Page with a form is never stored: each visitor
     * gets a fresh form token from PHP, and a post's answer is theirs alone.
     *
     * @param int|null $boundary the earliest date boundary its render compared with (Dates::nextBoundary())
     */
    public function store(string $path, Rendered $rendered, ?int $boundary): void
    {
        if (!$this->site->isLive()) {
            return;
        }
        $now = TestHooks::time();
        // A boundary that came while the Page rendered would be no wake-up any more, so nothing would end what the Page shows.
        if (!$rendered->hasForm && ($boundary === null || $boundary > $now)) {
            $this->storeHtml($path, $rendered, $boundary);
        }
        $this->writeWakeUp($now);
    }

    /** Makes the next refresh() drop all cached HTML, as it does for a cache whose seq it does not know. */
    public function expire(): void
    {
        $file = "$this->folder/.seq";
        if (!@unlink($file) && is_file($file)) {
            throw new \RuntimeException('Could not delete cache/.seq.');
        }
    }

    /** Deletes the cached HTML of the Page at $tree in `content/`, in every language, and what else shows it, such as its Feed. Call it before its page.json changes. */
    public function forget(string $tree): void
    {
        $showing = array_filter($this->lists(), static fn (array $shown): bool => in_array("/$tree", $shown, true));
        array_map($this->forgetPath(...), [...$this->urls($tree), ...array_keys($showing)]);
    }

    /** Deletes the cached HTML that shows the media file $id. Call it before the file changes. */
    public function forgetMedia(string $id): void
    {
        array_map($this->forgetPath(...), array_keys(array_filter($this->lists(), static fn (array $shown): bool => in_array($id, $shown, true))));
    }

    /**
     * Deletes the cached HTML of the Page at $tree and of every Page below it, in every language. Call
     * it before the Page moves or goes, or its slug changes. In each language the Pages below it sit
     * below its URL.
     */
    public function forgetTree(string $tree): void
    {
        $urls = $this->urls($tree);
        $this->forget($tree);
        foreach ($tree === 'home' ? [] : $urls as $url) {
            if (is_dir($this->folder . $url)) {
                $this->clear($this->folder . $url);
                rmdir($this->folder . $url);
            }
        }
    }

    /**
     * The cached paths of these Pages, and those that show one of them or of these media files, or list a
     * Template one of the Pages has.
     *
     * @param list<string> $ids Page and media IDs
     * @return list<string>
     */
    private function showing(Pages $pages, array $ids): array
    {
        $tree = UrlTree::of($this->site);
        $own = [];
        $seen = [];
        foreach ($ids as $id) {
            if (Ids::isMedia($id)) {
                $seen[] = $id;
                continue;
            }
            $path = $pages->pathOf($id);
            if ($path !== null) {
                array_push($own, ...array_values($tree->urls($path)));
                array_push($seen, $pages->get($id)->template, "/$path", '/' . Listing::folder($path) . '/');
            }
        }
        $shown = array_filter($this->lists(), static fn (array $here): bool => array_intersect($here, $seen) !== []);

        return array_values(array_unique([...$own, ...array_keys($shown)]));
    }

    /** Lets go of the cached Pages whose boundary has come, and of the boundaries of paths no longer cached. */
    private function forgetPassedBoundaries(int $now): void
    {
        $boundaries = $this->boundaries();
        $kept = [];
        foreach ($boundaries as $path => $at) {
            if ($at <= $now) {
                $this->forgetPath($path);
            } elseif (is_file($this->file($path))) {
                $kept[$path] = $at;
            }
        }
        if ($kept !== $boundaries) {
            $this->writeBoundaries($kept);
        }
    }

    private static function isCanonical(string $path): bool
    {
        return preg_match(self::CANONICAL, Feed::split($path)[0] ?? $path) === 1;
    }

    /** Where the cache keeps the answer at $path, as `.htaccess` finds it. */
    private function file(string $path): string
    {
        return $this->folder . $path . (str_ends_with($path, '/') ? 'index.html' : '');
    }

    private function forgetPath(string $path): void
    {
        $file = $this->file($path);
        if (is_file($file) && !unlink($file)) {
            throw new \RuntimeException("Could not delete the cached $file.");
        }
    }

    private function storeHtml(string $path, Rendered $rendered, ?int $boundary): void
    {
        if (!self::isCanonical($path)) {
            throw new \LogicException("$path is not a canonical path.");
        }
        self::ensureFolder(dirname($this->file($path)));
        $boundaries = $this->boundaries();
        if (($boundaries[$path] ?? null) !== $boundary) {
            if ($boundary === null) {
                unset($boundaries[$path]);
            } else {
                $boundaries[$path] = $boundary;
            }
            $this->writeBoundaries($boundaries);
        }
        $lists = $this->lists();
        if (($lists[$path] ?? []) !== $rendered->lists) {
            $lists[$path] = $rendered->lists;
            $this->files->replace("$this->folder/.lists", json_encode((object) array_filter($lists), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n");
        }
        // Last, so a crash never leaves a cached page whose boundary or lists nothing knows.
        $this->files->replace($this->file($path), $rendered->html);
    }

    /**
     * Stores the next wake-up for PHP, then writes it into `.htaccess`. A crash between the two
     * leaves `.htaccess` stale, which the next PHP request sees and fixes. Submissions are deleted
     * here, where the next one's end is asked for, so no wake-up ever moves past one that is due. A
     * boundary that came since the last refresh() stays the wake-up too, until a refresh lets go of its Page.
     */
    private function writeWakeUp(int $now): ?int
    {
        $ends = array_filter([$this->schedule->next(), $this->submissions->deleteExpired($now), ...array_values($this->boundaries())], is_int(...));
        $wakeUp = $ends === [] ? null : min($ends);
        $stored = $wakeUp === null ? "none\n" : "$wakeUp\n";
        if (@file_get_contents("$this->folder/.wake") !== $stored) {
            $this->files->replace("$this->folder/.wake", $stored);
        }
        $htaccess = $this->htaccess($wakeUp);
        if (!$htaccess->isWrittenTo($this->webspace)) {
            if (!Htaccess::hidesOldVersions($this->webspace)) {
                // Before the rule that looks for the marks: until it is there, an update isn't done.
                Library::of($this->site)->settleAll();
            }
            $htaccess->writeTo($this->webspace, $this->files);
        }

        return $wakeUp;
    }

    /** @return int|false|null the stored wake-up as a Unix time, null for none, false when none is stored */
    private function storedWakeUp(): int|false|null
    {
        $stored = @file_get_contents("$this->folder/.wake");

        return match (true) {
            $stored === "none\n" => null,
            is_string($stored) && preg_match('/\A\d+\n\z/', $stored) === 1 => (int) $stored,
            default => false,
        };
    }

    /** @return array<string, int> each cached path with a boundary ahead of its render, as a Unix time */
    private function boundaries(): array
    {
        $decoded = json_decode((string) @file_get_contents("$this->folder/.boundaries"), true);
        $boundaries = [];
        foreach (is_array($decoded) ? $decoded : [] as $path => $at) {
            if (is_string($path) && is_int($at)) {
                $boundaries[$path] = $at;
            }
        }

        return $boundaries;
    }

    /** @return array<string, list<string>> what each cached path shows of other Pages and of the media library; a path no longer cached may still be here */
    private function lists(): array
    {
        $decoded = json_decode((string) @file_get_contents("$this->folder/.lists"), true);
        $lists = [];
        foreach (is_array($decoded) ? $decoded : [] as $path => $templates) {
            if (is_string($path) && is_array($templates)) {
                $lists[$path] = array_values(array_filter($templates, is_string(...)));
            }
        }

        return $lists;
    }

    /** @param array<string, int> $boundaries */
    private function writeBoundaries(array $boundaries): void
    {
        $this->files->replace("$this->folder/.boundaries", json_encode((object) $boundaries, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n");
    }

    /**
     * The Page's URL in every language it exists in, and its source-language path even when its
     * page.json does not parse, so a broken Page's cache still goes.
     *
     * @return list<string>
     */
    private function urls(string $tree): array
    {
        $urls = UrlTree::of($this->site)->urls($tree);

        return array_values(array_unique([$tree === 'home' ? '/' : "/$tree/", ...array_values($urls)]));
    }

    /** Whether the release that renders now rendered the cache: `cache/.release` names it. */
    private function renderedByThisRelease(): bool
    {
        return @file_get_contents("$this->folder/.release") === $this->release();
    }

    private function release(): string
    {
        return basename($this->site->code) . "\n";
    }

    private function renderedAt(): ?int
    {
        $seq = @file_get_contents("$this->folder/.seq");

        return $seq !== false && preg_match('/\A\d+\n\z/', $seq) === 1 ? (int) $seq : null;
    }

    private function htaccess(?int $wakeUp): Htaccess
    {
        return new Htaccess($this->site->config()->hosts, $wakeUp, $this->apacheZone()->zone);
    }

    private static function ensureFolder(string $folder): void
    {
        if (!is_dir($folder) && !mkdir($folder, 0777, true) && !is_dir($folder)) {
            throw new \RuntimeException("Could not create $folder.");
        }
    }

    /**
     * Deletes everything inside $folder but three of the cache's own files: `.seq`, so a refresh a
     * crash cuts short after a clear starts again from the same seq; `.release`, which says what a
     * clear after a Deploy is for; and `.zone`, which comes from Apache, not from Content.
     */
    private function clear(string $folder): void
    {
        foreach (array_diff(scandir($folder) ?: [], ['.', '..', ...($folder === $this->folder ? ['.seq', '.release', '.zone'] : [])]) as $entry) {
            $path = "$folder/$entry";
            if (is_dir($path) && !is_link($path)) {
                $this->clear($path);
                rmdir($path);
            } else {
                unlink($path);
            }
        }
    }
}
