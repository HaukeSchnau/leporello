<?php

declare(strict_types=1);

namespace Leporello\Render;

use Leporello\Content\Page;
use Leporello\Content\Pages;
use Leporello\Schema\Template;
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

    /** Where the Page sits in `content/` that visitors see at a path without one. */
    public const string MISSING = '404';

    /** One URL segment, as `content/` names folders. */
    public const string SEGMENT = '/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/';

    /** The webspace's own folders, the panel's prefix, the MCP endpoint and the search index. A Page there would be shadowed or denied. */
    private const array RESERVED = ['content', 'storage', 'media', 'cache', 'pointers', 'releases', 'panel', 'mcp', 'assets', 'search'];

    /**
     * @param array<int|string, array{Page, array<string, string>}> $pages by path in `content/`, in order (Pages::inOrder()): the Page and its URL by language
     * @param array<string, array{string, string}> $routes public URL => path in `content/` and language
     * @param list<string> $languages the source language first
     * @param Page $site the Page of the Site Fields, which has no URL
     * @param list<string> $shown the IDs of the drafts a URL serves all the same
     */
    private function __construct(
        private array $pages,
        private array $routes,
        private array $languages,
        public string $origin,
        public Page $site,
        private array $shown,
    ) {}

    /**
     * @param ?array<int|string, Page> $pages by path in `content/`, in place of the Pages there now: a preview's
     * @param list<string> $shown the IDs of the Pages a URL serves though they are drafts: those a previewed Change set touches
     */
    public static function of(SiteFiles $site, ?array $pages = null, array $shown = []): self
    {
        $schema = $site->schema();
        $languages = [$schema->sourceLanguage(), ...$schema->translationLanguages()];
        $pages ??= UrlState::pagesIn($site->content, $schema->translationLanguages());
        $siteFields = Page::emptySite(1);
        foreach ($pages as $path => $page) {
            if ($page->id === Page::SITE) {
                $siteFields = $page;
                unset($pages[$path]);
            }
        }
        $urls = UrlState::fromPages($pages, $languages)->urls();

        $withUrls = [];
        $routes = [];
        foreach (Pages::inOrder($pages, $schema) as $tree => $page) {
            $withUrls[$tree] = [$page, $urls[$tree]];
            foreach ($page->status === 'draft' && !in_array($page->id, $shown, true) ? [] : $urls[$tree] as $lang => $url) {
                // Of two Pages with one URL, the first in order wins. Publish refuses a second one, and `check` reports it.
                $routes[$url] ??= [(string) $tree, $lang];
            }
        }

        return new self($withUrls, $routes, $languages, $site->config()->origin(), $siteFields, $shown);
    }

    /** The status of a new Page at $tree in `content/`: public and in menus, but for the one that answers paths without a Page. */
    public static function newStatus(string $tree): string
    {
        return $tree === self::MISSING ? 'unlisted' : 'listed';
    }

    /**
     * Why no URL may reach a Page at $tree in `content/`, or null when one may.
     *
     * @param list<string> $reserved what the Schema keeps besides, such as each translation language, which owns `/<lang>/`
     */
    public static function unreachable(string $tree, array $reserved): ?string
    {
        $first = explode('/', $tree)[0];

        return match (true) {
            $first === 'home' && $tree !== 'home' => 'sits under the home Page, which is / and has no child Pages',
            in_array($first, [...self::RESERVED, ...$reserved], true) => "starts with the reserved slug $first, which " . ($first === Template::SITE ? 'holds the Site Fields' : 'the webspace or a language uses'),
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
            if ($page->id === $id && ($page->status !== 'draft' || in_array($id, $this->shown, true))) {
                return $urls[$lang] ?? $urls[$this->languages[0]];
            }
        }

        return null;
    }

    /**
     * The Page with this ID that a URL may reach, public or not, and its URL in each language it exists in.
     *
     * @return array{Page, array<string, string>}|null
     */
    public function byId(string $id): ?array
    {
        foreach ($this->pages as $found) {
            if ($found[0]->id === $id) {
                return $found;
            }
        }

        return null;
    }

    /**
     * Every Page a URL may reach, drafts included, and its URL in each language it exists in.
     *
     * @return array<int|string, array{Page, array<string, string>}> by path in `content/`, in order
     */
    public function pages(): array
    {
        return $this->pages;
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
     * The menu in $lang: the listed Pages at the top of the URL tree that exist in it, in order.
     *
     * @return list<array{Page, string}> each Page and its URL in $lang
     */
    public function menu(string $lang): array
    {
        $menu = [];
        foreach ($this->pages as $tree => [$page, $urls]) {
            if (!str_contains((string) $tree, '/') && $page->status === 'listed' && isset($urls[$lang])) {
                $menu[] = [$page, $urls[$lang]];
            }
        }

        return $menu;
    }

    /**
     * Every URL that serves a Page, in order and each Page's languages in Schema order.
     *
     * @return list<string>
     */
    public function live(): array
    {
        return array_keys($this->routes);
    }
}
