<?php

declare(strict_types=1);

namespace Leporello\Render;

use Leporello\Content\Page;
use Leporello\Content\Pages;
use Leporello\ContentError;
use Leporello\SiteFiles;

/**
 * Every Page's URL in every language, read from `content/` as it is now. The source language sits at
 * the root, where a Page's path in `content/` is its URL and `content/home/` is `/`. Each other
 * language sits under `/<lang>/`, where each segment is that Page's slug Translation (`$slug`), or its
 * folder name when it has none.
 *
 * A Page exists in a language other than the source when it holds at least one Translation into it.
 * Drafts have URLs, so their cached HTML can be found and deleted, but no URL serves them.
 */
final readonly class UrlTree
{
    /** The slug Translation's path in `translations.<lang>`. */
    public const string SLUG = '$slug';

    /** One URL segment, as `content/` names folders. */
    public const string SEGMENT = '/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/';

    /** The webspace's own folders, the panel's prefix and the MCP endpoint. A Page there would be shadowed or denied. */
    private const array RESERVED = ['content', 'storage', 'media', 'cache', 'pointers', 'releases', 'panel', 'mcp'];

    /**
     * @param array<string, array{Page, array<string, string>}> $pages by path in `content/`, in path order: the Page and its URL by language
     * @param array<string, array{string, string}> $routes public URL => path in `content/` and language
     * @param list<string> $languages the source language first
     */
    private function __construct(
        private array $pages,
        private array $routes,
        private array $languages,
        public string $origin,
    ) {}

    public static function of(SiteFiles $site): self
    {
        $schema = $site->schema();
        $languages = [$schema->sourceLanguage(), ...$schema->translationLanguages()];
        $pages = [];
        foreach (Pages::files($site->content) as $file) {
            $tree = substr(dirname($file), strlen($site->content) + 1);
            if ($tree === '' || self::unreachable($tree, $schema->translationLanguages()) !== null) {
                continue;
            }
            try {
                $pages[$tree] = Page::fromJson((string) file_get_contents($file), "content/$tree/page.json");
            } catch (ContentError) {
                // `check` reports it. One broken file must not take every other Page down with it.
                continue;
            }
        }
        ksort($pages, SORT_STRING);

        $withUrls = [];
        $routes = [];
        foreach ($pages as $tree => $page) {
            $urls = [];
            foreach ($languages as $i => $lang) {
                $translations = $page->translations()[$lang] ?? null;
                if ($i === 0 || ($translations instanceof \stdClass && get_object_vars($translations) !== [])) {
                    $urls[$lang] = self::url($tree, $i === 0 ? null : $lang, $pages);
                }
            }
            $withUrls[$tree] = [$page, $urls];
            foreach ($page->status === 'draft' ? [] : $urls as $lang => $url) {
                // Of two Pages with one URL, the first in path order wins.
                $routes[$url] ??= [$tree, $lang];
            }
        }

        return new self($withUrls, $routes, $languages, 'https://' . $schema->allowedHosts()[0]);
    }

    /**
     * Why no URL may reach a Page at $tree in `content/`, or null when one may.
     *
     * @param list<string> $translationLanguages each of them owns `/<lang>/`
     */
    public static function unreachable(string $tree, array $translationLanguages): ?string
    {
        $first = explode('/', $tree)[0];

        return match (true) {
            $first === 'home' && $tree !== 'home' => 'sits under the home Page, which is / and has no child Pages',
            in_array($first, [...self::RESERVED, ...$translationLanguages], true) => "starts with the reserved slug $first, which the webspace or a language uses",
            default => null,
        };
    }

    /**
     * The public Page at a canonical URL, the language it is in there, and its URL in each language.
     *
     * @return array{Page, string, array<string, string>}|null
     */
    public function page(string $url): ?array
    {
        $route = $this->routes[$url] ?? null;

        return $route === null ? null : [$this->pages[$route[0]][0], $route[1], $this->pages[$route[0]][1]];
    }

    /**
     * Where a URL under `/<lang>/` that serves no Page sends its visitor. When the rest of the URL is a
     * public Page's source-language path, it goes to that Page in the language if the Page has it, and
     * in the source language if not.
     */
    public function redirect(string $url): ?string
    {
        if (isset($this->routes[$url])) {
            return null;
        }
        foreach (array_slice($this->languages, 1) as $lang) {
            if (!str_starts_with($url, "/$lang/")) {
                continue;
            }
            $route = $this->routes[substr($url, strlen($lang) + 1)] ?? null;
            if ($route !== null && $route[1] === $this->languages[0]) {
                $urls = $this->pages[$route[0]][1];

                return $urls[$lang] ?? $urls[$this->languages[0]];
            }
        }

        return null;
    }

    /**
     * The public Page's URL in $lang, or in the source language when it has no Translation into $lang.
     * Null for a draft or a Page that is not there.
     */
    public function href(string $id, string $lang): ?string
    {
        foreach ($this->pages as [$page, $urls]) {
            if ($page->id === $id && $page->status !== 'draft') {
                return $urls[$lang] ?? $urls[$this->languages[0]];
            }
        }

        return null;
    }

    /**
     * The Page's URL in each language it exists in, public or not.
     *
     * @return array<string, string> language => URL
     */
    public function urls(string $tree): array
    {
        return $this->pages[$tree][1] ?? [];
    }

    /**
     * The URL of every Page at $tree or below it, in every language.
     *
     * @return list<string>
     */
    public function urlsUnder(string $tree): array
    {
        $urls = [];
        foreach ($this->pages as $at => [, $byLang]) {
            if ($at === $tree || str_starts_with($at, "$tree/")) {
                array_push($urls, ...array_values($byLang));
            }
        }

        return $urls;
    }

    /**
     * The menu in $lang: the listed Pages at the top of the URL tree that exist in it, the home Page first.
     *
     * @return list<array{Page, string}> each Page and its URL in $lang
     */
    public function menu(string $lang): array
    {
        $home = [];
        $menu = [];
        foreach ($this->pages as $tree => [$page, $urls]) {
            if (!str_contains($tree, '/') && $page->status === 'listed' && isset($urls[$lang])) {
                if ($tree === 'home') {
                    $home[] = [$page, $urls[$lang]];
                } else {
                    $menu[] = [$page, $urls[$lang]];
                }
            }
        }

        return [...$home, ...$menu];
    }

    /**
     * Every URL that serves a Page, in path order and each Page's languages in Schema order.
     *
     * @return list<string>
     */
    public function live(): array
    {
        return array_keys($this->routes);
    }

    /**
     * The Page's URL in a language: in the source language its path, elsewhere each segment's slug
     * Translation into the language, or the segment itself.
     *
     * @param array<string, Page> $pages by path in `content/`
     */
    private static function url(string $tree, ?string $lang, array $pages): string
    {
        if ($tree === 'home') {
            return $lang === null ? '/' : "/$lang/";
        }
        $folders = explode('/', $tree);
        $segments = $folders;
        if ($lang !== null) {
            foreach (array_keys($folders) as $i) {
                $slug = $pages[implode('/', array_slice($folders, 0, $i + 1))] ?? null;
                $slug = $slug?->translation($lang, self::SLUG);
                $slug = $slug instanceof \stdClass ? $slug->value ?? null : null;
                if (is_string($slug) && preg_match(self::SEGMENT, $slug) === 1) {
                    $segments[$i] = $slug;
                }
            }
        }

        return ($lang === null ? '' : "/$lang") . '/' . implode('/', $segments) . '/';
    }
}
