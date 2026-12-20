<?php

declare(strict_types=1);

namespace Leporello\Render;

use Leporello\AtomicFiles;
use Leporello\Changes\ChangeLog;
use Leporello\Content\Ids;
use Leporello\Content\Pages;
use Leporello\Http\Htaccess;
use Leporello\SiteFiles;

/**
 * The webspace's `cache/`: one `index.html` per canonical path, which `.htaccess` serves without
 * PHP. Two rules keep it true to `content/`:
 *
 * - A Page's cache file is deleted before its `page.json` changes, so a crash never leaves a
 *   cached page older than the file it came from.
 * - `cache/.seq` holds the seq the cache was last rendered at. While it is below the log's head,
 *   refresh() re-renders the Pages the newer entries touched. Publish and every PHP request run it,
 *   so a re-render a crash cut short finishes on the next one. An entry that creates, moves or
 *   deletes a Page, or replaces it whole, or changes a media file, clears the rest of the cache too:
 *   any Page may link to it or show it, and a reference renders as its target's current URL.
 *
 * Every write here happens under the Site lock, which the caller holds.
 */
final readonly class HtmlCache
{
    private string $folder;
    private AtomicFiles $files;
    private ChangeLog $log;
    private Renderer $renderer;

    private function __construct(private SiteFiles $site, private string $webspace)
    {
        $this->folder = "$webspace/cache";
        $tmp = "$site->content/.changes/tmp";
        self::ensureFolder($tmp);
        $this->files = new AtomicFiles($tmp);
        $this->log = new ChangeLog("$site->content/.changes/log", $this->files);
        $this->renderer = new Renderer($site);
    }

    /** The webspace's cache, or null for a Site's repository, which has none. */
    public static function of(SiteFiles $site): ?self
    {
        return $site->webspace === null ? null : new self($site, $site->webspace);
    }

    /** Whether refresh() has work to do, checked without the lock. */
    public function isStale(): bool
    {
        return $this->renderedAt() !== $this->log->head() || !$this->htaccess()->isWrittenTo($this->webspace);
    }

    /** Brings the cache and `.htaccess` up to the log's head. Safe to repeat and to cut short. */
    public function refresh(): void
    {
        self::ensureFolder($this->folder);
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
                    // A media file's URL changes with its version, and any Page may show it.
                    $movesAPage = $movesAPage || in_array($change->field, ['$path', '$page'], true) || Ids::isMedia($change->page);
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
        $htaccess = $this->htaccess();
        if (!$htaccess->isWrittenTo($this->webspace)) {
            $htaccess->writeTo($this->webspace, $this->files);
        }
    }

    /** Stores the HTML for a canonical path, which the Renderer resolved to a Page. */
    public function store(string $path, string $html): void
    {
        if (preg_match('~\A/(?:[a-z0-9]+(?:-[a-z0-9]+)*/)*\z~', $path) !== 1) {
            throw new \LogicException("$path is not a canonical path.");
        }
        self::ensureFolder($this->folder . $path);
        $this->files->replace("$this->folder{$path}index.html", $html);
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
            if ($tree === null) {
                continue;
            }
            $this->forget($tree);
            $path = $this->renderer->urlOf($tree);
            try {
                $html = $this->renderer->render($path);
            } catch (\Throwable $e) {
                // The Change set is live either way. A Page that fails stays uncached, and its next visit renders it again.
                error_log("Leporello: re-rendering $path failed: $e");
                continue;
            }
            if ($html !== null) {
                $this->store($path, $html);
            }
        }
    }

    private function renderedAt(): ?int
    {
        $seq = @file_get_contents("$this->folder/.seq");

        return $seq !== false && preg_match('/\A\d+\n\z/', $seq) === 1 ? (int) $seq : null;
    }

    private function htaccess(): Htaccess
    {
        return new Htaccess($this->site->schema()->allowedHosts());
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
