<?php

declare(strict_types=1);

namespace Leporello\Render;

use Leporello\AtomicFiles;
use Leporello\Changes\ChangeLog;
use Leporello\Changes\Schedule;
use Leporello\Content\Pages;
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
 *   refresh() re-renders the Pages the newer entries touched. Publish and every PHP request run it,
 *   so a re-render a crash cut short finishes on the next one. An entry that creates, moves or
 *   deletes a Page, or replaces it whole, clears the rest of the cache too: any Page may link to
 *   it, and a link renders as its target's current URL.
 *
 * It also keeps the next wake-up: the earliest `publishAt` still ahead, or the earliest date
 * boundary a cached Page compared with (see Dates), whichever comes first. `.htaccess` serves the
 * cache only until then, and `cache/.wake` holds it for PHP. `cache/.boundaries` maps each cached
 * path to its next boundary; it lives and dies with the cache, so re-rendering rebuilds it.
 *
 * Every write here happens under the Site lock, which the caller holds.
 */
final readonly class HtmlCache
{
    private string $folder;
    private AtomicFiles $files;
    private ChangeLog $log;
    private Renderer $renderer;
    private Schedule $schedule;

    private function __construct(private SiteFiles $site, private string $webspace)
    {
        $this->folder = "$webspace/cache";
        $tmp = "$site->content/.changes/tmp";
        self::ensureFolder($tmp);
        $this->files = new AtomicFiles($tmp);
        $this->log = new ChangeLog("$site->content/.changes/log", $this->files);
        $this->renderer = new Renderer($site);
        $this->schedule = new Schedule("$site->content/.changes/pending");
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
     * Brings the cache, the next wake-up and `.htaccess` up to the log's head and the clock. Safe
     * to repeat and to cut short.
     *
     * @return int|null the next wake-up as a Unix time
     */
    public function refresh(): ?int
    {
        self::ensureFolder($this->folder);
        $now = TestHooks::time();
        $head = $this->log->head();
        $rendered = $this->renderedAt();
        if ($rendered === null || $rendered > $head) {
            // A cache with no known seq may hold anything, so none of it is kept.
            $this->clear($this->folder);
        } elseif ($rendered < $head) {
            $pages = [];
            $movesAPage = false;
            foreach ($this->log->since($rendered) as [, , $changes]) {
                foreach ($changes as $change) {
                    $pages[$change->page] = true;
                    $movesAPage = $movesAPage || in_array($change->field, ['$path', '$page'], true);
                }
            }
            if ($movesAPage) {
                $this->clear($this->folder);
            }
            $this->rerender(array_keys($pages));
        }
        if ($rendered !== $head) {
            $this->files->replace("$this->folder/.seq", "$head\n");
        }
        $this->rerenderPassedBoundaries($now);

        return $this->writeWakeUp($now);
    }

    /**
     * Stores the HTML for a canonical path, which the Renderer resolved to a Page, and moves the
     * wake-up to its boundary if that comes first.
     *
     * @param int|null $boundary the earliest date boundary its render compared with (Dates::nextBoundary())
     */
    public function store(string $path, string $html, ?int $boundary): void
    {
        $this->storeHtml($path, $html, $boundary);
        $this->writeWakeUp(TestHooks::time());
    }

    /** Deletes the cached HTML of the Page at $tree in `content/`. Call it before its page.json changes. */
    public function forget(string $tree): void
    {
        $file = $this->folder . $this->renderer->urlOf($tree) . 'index.html';
        if (is_file($file) && !unlink($file)) {
            throw new \RuntimeException("Could not delete the cached $file.");
        }
    }

    /** Deletes the cached HTML of the Page at $tree and of every Page below it. Call it before the Page moves or goes. */
    public function forgetTree(string $tree): void
    {
        $this->forget($tree);
        if (is_dir("$this->folder/$tree")) {
            $this->clear("$this->folder/$tree");
            rmdir("$this->folder/$tree");
        }
    }

    /** @param list<string> $ids Page IDs */
    private function rerender(array $ids): void
    {
        $pages = new Pages($this->site->content, $this->files);
        foreach ($ids as $id) {
            $tree = $pages->pathOf($id);
            if ($tree !== null) {
                $this->rerenderPath($this->renderer->urlOf($tree));
            }
        }
    }

    /** Re-renders the cached Pages whose boundary has come, and forgets boundaries of paths no longer cached. */
    private function rerenderPassedBoundaries(int $now): void
    {
        $boundaries = $this->boundaries();
        $kept = array_filter($boundaries, fn (int $at, string $path): bool => $at > $now && is_file("$this->folder{$path}index.html"), ARRAY_FILTER_USE_BOTH);
        if ($kept === $boundaries) {
            return;
        }
        $this->writeBoundaries($kept);
        foreach (array_keys(array_diff_key($boundaries, $kept)) as $path) {
            if ($boundaries[$path] <= $now) {
                $this->rerenderPath($path);
            }
        }
    }

    private function rerenderPath(string $path): void
    {
        $file = "$this->folder{$path}index.html";
        if (is_file($file) && !unlink($file)) {
            throw new \RuntimeException("Could not delete the cached $file.");
        }
        $dates = $this->renderer->dates();
        try {
            $html = $this->renderer->render($path, $dates);
        } catch (\Throwable $e) {
            // The Change set is live either way. A Page that fails stays uncached, and its next visit renders it again.
            error_log("Leporello: re-rendering $path failed: $e");

            return;
        }
        if ($html !== null) {
            $this->storeHtml($path, $html, $dates->nextBoundary());
        }
    }

    private function storeHtml(string $path, string $html, ?int $boundary): void
    {
        if (preg_match('~\A/(?:[a-z0-9]+(?:-[a-z0-9]+)*/)*\z~', $path) !== 1) {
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
        $this->files->replace("$this->folder{$path}index.html", $html);
    }

    /**
     * Stores the next wake-up for PHP, then writes it into `.htaccess`. A crash between the two
     * leaves `.htaccess` stale, which the next PHP request sees and fixes.
     */
    private function writeWakeUp(int $now): ?int
    {
        $wakeUp = $this->schedule->nextAfter($now);
        foreach ($this->boundaries() as $at) {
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

    /** @param array<string, int> $boundaries */
    private function writeBoundaries(array $boundaries): void
    {
        $this->files->replace("$this->folder/.boundaries", json_encode((object) $boundaries, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n");
    }

    private function renderedAt(): ?int
    {
        $seq = @file_get_contents("$this->folder/.seq");

        return $seq !== false && preg_match('/\A\d+\n\z/', $seq) === 1 ? (int) $seq : null;
    }

    private function htaccess(?int $wakeUp): Htaccess
    {
        return new Htaccess($this->site->schema()->allowedHosts(), $wakeUp);
    }

    private static function ensureFolder(string $folder): void
    {
        if (!is_dir($folder) && !mkdir($folder, 0777, true) && !is_dir($folder)) {
            throw new \RuntimeException("Could not create $folder.");
        }
    }

    /** Deletes everything inside $folder. */
    private function clear(string $folder): void
    {
        foreach (array_diff(scandir($folder) ?: [], ['.', '..']) as $entry) {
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
