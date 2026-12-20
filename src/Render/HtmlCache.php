<?php

declare(strict_types=1);

namespace Leporello\Render;

use Leporello\AtomicFiles;
use Leporello\Changes\ChangeLog;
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
 *   refresh() re-renders the Pages the newer entries touched, in every language they exist in.
 *   Publish and every PHP request run it, so a re-render a crash cut short finishes on the next
 *   one. Some entries clear the rest of the cache too, because other Pages show what they change:
 *   - creating, moving or deleting a Page, or replacing it whole, and changing its slug
 *     Translation, change its URL, and any Page may link to it
 *   - adding or removing a Translation can make a Page exist in a language or stop, which changes
 *     the URL links to it take there
 *   - a Page at the top of the URL tree is in the menu on every Page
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
            $pages = new Pages($this->site->content, $this->files);
            $source = $this->site->schema()->sourceLanguage();
            $touched = [];
            $clearAll = false;
            foreach ($this->log->since($rendered) as [, , $changes]) {
                foreach ($changes as $change) {
                    $touched[$change->page] = true;
                    $clearAll = $clearAll
                        || in_array($change->field, ['$path', '$page', UrlTree::SLUG], true)
                        || ($change->translates($source) && ($change->before === null || $change->after === null))
                        || !str_contains($pages->pathOf($change->page) ?? '/', '/');
                }
            }
            if ($clearAll) {
                $this->clear($this->folder);
            }
            $this->rerender($pages, array_keys($touched));
        }
        if ($rendered !== $head) {
            $this->files->replace("$this->folder/.seq", "$head\n");
        }
        $htaccess = $this->htaccess();
        if (!$htaccess->isWrittenTo($this->webspace)) {
            $htaccess->writeTo($this->webspace, $this->files);
        }
    }

    /** The HTML cached for a path, or null when there is none. */
    public function cached(string $path): ?string
    {
        $html = preg_match(self::CANONICAL, $path) === 1 ? @file_get_contents("$this->folder{$path}index.html") : false;

        return $html === false ? null : $html;
    }

    /** Stores the HTML for a canonical path, which the Renderer resolved to a Page. */
    public function store(string $path, string $html): void
    {
        if (preg_match(self::CANONICAL, $path) !== 1) {
            throw new \LogicException("$path is not a canonical path.");
        }
        self::ensureFolder($this->folder . $path);
        $this->files->replace("$this->folder{$path}index.html", $html);
    }

    /** Deletes the cached HTML of the Page at $tree in `content/`, in every language. Call it before its page.json changes. */
    public function forget(string $tree): void
    {
        foreach ($this->urls($tree) as $url) {
            $file = "$this->folder{$url}index.html";
            if (is_file($file) && !unlink($file)) {
                throw new \RuntimeException("Could not delete the cached $file.");
            }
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

    /** @param list<string> $ids Page IDs */
    private function rerender(Pages $pages, array $ids): void
    {
        foreach ($ids as $id) {
            $tree = $pages->pathOf($id);
            if ($tree === null) {
                continue;
            }
            $this->forget($tree);
            foreach (UrlTree::of($this->site)->urls($tree) as $url) {
                try {
                    $html = $this->renderer->render($url);
                } catch (\Throwable $e) {
                    // The Change set is live either way. A Page that fails stays uncached, and its next visit renders it again.
                    error_log("Leporello: re-rendering $url failed: $e");
                    continue;
                }
                if ($html !== null) {
                    $this->store($url, $html);
                }
            }
        }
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

    /**
     * Deletes everything inside $folder but the cache's `.seq`, so a re-render a crash cuts short after
     * a clear starts again from the same seq.
     */
    private function clear(string $folder): void
    {
        foreach (array_diff(scandir($folder) ?: [], ['.', '..', ...($folder === $this->folder ? ['.seq'] : [])]) as $entry) {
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
