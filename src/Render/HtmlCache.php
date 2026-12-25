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
use Leporello\SiteFiles;
use Leporello\TestHooks;

/**
 * The webspace's `cache/`: one `index.html` per canonical path, which `.htaccess` serves without
 * PHP. Two rules keep it true to `content/`:
 *
 * - A Page's cache file is deleted before its `page.json` changes, so a crash never leaves a
 *   cached page older than the file it came from.
 * - `cache/.seq` holds the seq the cache was last rendered at. While it is below the log's head,
 *   refresh() re-renders the Pages the newer entries touched, in every language they exist in.
 *   Only Publish runs it, once the head is applied in full, for itself and for every PHP request
 *   that finds the cache behind, so a re-render a crash cut short finishes on the next one. Some
 *   entries clear the rest of the cache too, because other Pages show what they change:
 *   - creating, moving or deleting a Page, or replacing it whole, and changing its slug
 *     Translation, change its URL, and any Page may link to it
 *   - adding or removing a Translation can make a Page exist in a language or stop, which changes
 *     the URL links to it take there
 *   - a Page's place among its siblings orders the menu and lists, those its child Pages are in too
 *   - a Page at the top of the URL tree is in the menu on every Page
 *   - the Site Fields, whose Page sits at the top too, may show on every Page
 *   - a media file's URL changes with its version, and any Page may show it or its Fields
 * - `cache/.lists` maps each cached path to what it shows of other Pages (Listing::shown()): the Templates
 *   whose Pages it lists, and single Pages such as its parent, its children or a link's target. refresh()
 *   re-renders the paths that list a touched Page's Template along with the Page, and leaves the rest.
 *   The paths that show the Page itself are only deleted, and rendered at their next visit: a Page in
 *   a menu's second level is on every Page.
 * - `cache/.release` names the release that rendered it. A Deploy brings new templates and a new
 *   layout, so the first PHP request on another release clears the whole cache.
 *
 * It also keeps the next wake-up: the earliest `publishAt` still pending, the earliest date
 * boundary ahead that a cached Page compared with (see Dates), or the earliest end of a form
 * submission's retention period (see Submissions), whichever comes first. A `publishAt`
 * that has passed stays the wake-up until `due` applies its set, so a writer other than `due`
 * never moves the wake-up past it. `.htaccess` serves the
 * cache only until then, and `cache/.wake` holds it for PHP. `cache/.boundaries` maps each cached
 * path to its next boundary; it lives and dies with the cache, so re-rendering rebuilds it.
 * `.htaccess` writes the wake-up on Apache's wall clock, in the zone `cache/.zone` holds: what PHP
 * last learned from Apache (see ApacheZone). Clearing the cache keeps it, and without it the
 * wake-up is written in UTC until the next PHP request through Apache learns the zone again.
 *
 * Every write here happens under the Site lock, which the caller holds.
 */
final readonly class HtmlCache
{
    /** A canonical path, the only kind the cache holds. */
    private const string CANONICAL = '~\A/(?:[a-z0-9]+(?:-[a-z0-9]+)*/)*\z~';

    private string $folder;
    private AtomicFiles $files;
    private ChangeLog $log;
    private Renderer $renderer;
    private Schedule $schedule;
    private Submissions $submissions;

    private function __construct(private SiteFiles $site, private string $webspace)
    {
        $this->folder = "$webspace/cache";
        $tmp = "$site->content/.changes/tmp";
        self::ensureFolder($tmp);
        $this->files = new AtomicFiles($tmp);
        $this->log = new ChangeLog("$site->content/.changes/log", $this->files);
        $this->renderer = new Renderer($site);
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
     * @return int|null the next wake-up as a Unix time
     */
    public function refresh(): ?int
    {
        self::ensureFolder($this->folder);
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
                    if ($change->field === Page::SORT) {
                        // An order touches every Page of its folder, too many to render now: their next visits do.
                        $clearAll = true;
                        continue;
                    }
                    $touched[$change->page] = true;
                    $clearAll = $clearAll
                        || in_array($change->field, ['$path', '$page', UrlTree::SLUG], true)
                        || ($change->translates($source) && ($change->before === null || $change->after === null))
                        || Ids::isMedia($change->page)
                        || !str_contains($pages->pathOf($change->page) ?? '/', '/');
                }
            }
            if ($clearAll) {
                $this->clear($this->folder);
            }
            // After a clear, nothing cached is left that lists anything.
            [$lists, $shows] = $clearAll ? [[], []] : $this->showing($pages, array_keys($touched));
            array_map($this->forgetPath(...), $shows);
            $rerendered = $this->rerender($pages, array_keys($touched));
            foreach (array_diff($lists, $rerendered) as $path) {
                $this->rerenderPath($path);
            }
        }
        if ($rendered !== $head) {
            $this->files->replace("$this->folder/.seq", "$head\n");
        }
        $this->rerenderPassedBoundaries($now);

        return $this->writeWakeUp($now);
    }

    /** The HTML cached for a path, or null when there is none. */
    public function cached(string $path): ?string
    {
        $html = preg_match(self::CANONICAL, $path) === 1 ? @file_get_contents("$this->folder{$path}index.html") : false;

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
        if (!$rendered->hasForm) {
            $this->storeHtml($path, $rendered, $boundary);
        }
        $this->writeWakeUp(TestHooks::time());
    }

    /** Makes the next refresh() drop all cached HTML, as it does for a cache whose seq it does not know. */
    public function expire(): void
    {
        $file = "$this->folder/.seq";
        if (!@unlink($file) && is_file($file)) {
            throw new \RuntimeException('Could not delete cache/.seq.');
        }
    }

    /** Deletes the cached HTML of the Page at $tree in `content/`, in every language. Call it before its page.json changes. */
    public function forget(string $tree): void
    {
        foreach ($this->urls($tree) as $url) {
            $this->forgetPath($url);
        }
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
     * The cached paths that list a Template one of these Pages has, and those that show one of the Pages.
     *
     * @param list<string> $ids Page IDs
     * @return array{list<string>, list<string>}
     */
    private function showing(Pages $pages, array $ids): array
    {
        $templates = [];
        $paths = [];
        foreach ($ids as $id) {
            $path = $pages->pathOf($id);
            if ($path !== null) {
                $templates[] = $pages->get($id)->template;
                array_push($paths, "/$path", '/' . Listing::folder($path) . '/');
            }
        }
        $shown = $this->lists();

        return [
            array_keys(array_filter($shown, static fn (array $here): bool => array_intersect($here, $templates) !== [])),
            array_keys(array_filter($shown, static fn (array $here): bool => array_intersect($here, $paths) !== [])),
        ];
    }

    /**
     * @param list<string> $ids Page IDs
     * @return list<string> the paths it rendered
     */
    private function rerender(Pages $pages, array $ids): array
    {
        $rerendered = [];
        foreach ($ids as $id) {
            $tree = $pages->pathOf($id);
            if ($tree === null) {
                continue;
            }
            $this->forget($tree);
            foreach (UrlTree::of($this->site)->urls($tree) as $url) {
                $this->rerenderPath($url);
                $rerendered[] = $url;
            }
        }

        return $rerendered;
    }

    /**
     * Re-renders the cached Pages whose boundary has come, and forgets boundaries of paths no longer
     * cached. A path keeps its passed boundary until it is rendered again, so a run cut short leaves
     * the rest for the next one.
     */
    private function rerenderPassedBoundaries(int $now): void
    {
        $boundaries = $this->boundaries();
        $passed = array_keys(array_filter($boundaries, static fn (int $at): bool => $at <= $now));
        foreach ($passed as $path) {
            $this->rerenderPath($path);
        }
        $kept = array_filter($this->boundaries(), fn (int $at, string $path): bool => $at > $now && is_file("$this->folder{$path}index.html"), ARRAY_FILTER_USE_BOTH);
        if ($kept !== $boundaries) {
            $this->writeBoundaries($kept);
        }
    }

    private function forgetPath(string $path): void
    {
        $file = "$this->folder{$path}index.html";
        if (is_file($file) && !unlink($file)) {
            throw new \RuntimeException("Could not delete the cached $file.");
        }
    }

    private function rerenderPath(string $path): void
    {
        $this->forgetPath($path);
        $dates = $this->renderer->dates();
        try {
            $rendered = $this->renderer->render($path, $dates);
        } catch (\Throwable $e) {
            // The Change set is live either way. A Page that fails stays uncached, and its next visit renders it again.
            error_log("Leporello: re-rendering $path failed: $e");

            return;
        }
        if ($rendered !== null && !$rendered->hasForm) {
            $this->storeHtml($path, $rendered, $dates->nextBoundary());
        }
    }

    private function storeHtml(string $path, Rendered $rendered, ?int $boundary): void
    {
        if (preg_match(self::CANONICAL, $path) !== 1) {
            throw new \LogicException("$path is not a canonical path.");
        }
        self::ensureFolder($this->folder . $path);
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
        $this->files->replace("$this->folder{$path}index.html", $rendered->html);
    }

    /**
     * Stores the next wake-up for PHP, then writes it into `.htaccess`. A crash between the two
     * leaves `.htaccess` stale, which the next PHP request sees and fixes. Submissions are deleted
     * here, where the next one's end is asked for, so no wake-up ever moves past one that is due.
     */
    private function writeWakeUp(int $now): ?int
    {
        $wakeUp = $this->schedule->next();
        $submissionEnds = $this->submissions->deleteExpired($now);
        foreach ([...array_values($this->boundaries()), ...($submissionEnds === null ? [] : [$submissionEnds])] as $at) {
            if ($at > $now) {
                $wakeUp = min($wakeUp ?? $at, $at);
            }
        }
        $stored = $wakeUp === null ? "none\n" : "$wakeUp\n";
        if (@file_get_contents("$this->folder/.wake") !== $stored) {
            $this->files->replace("$this->folder/.wake", $stored);
        }
        $htaccess = $this->htaccess($wakeUp);
        if (!$htaccess->isWrittenTo($this->webspace)) {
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

    /** @return array<string, list<string>> what each cached path shows of other Pages; a path no longer cached may still be here */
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
     * Deletes everything inside $folder but three of the cache's own files: `.seq`, so a re-render a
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
