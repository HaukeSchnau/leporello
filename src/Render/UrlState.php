<?php

declare(strict_types=1);

namespace Leporello\Render;

use Leporello\Changes\FieldChange;
use Leporello\Content\Page;
use Leporello\Content\Pages;
use Leporello\Content\Unreadable;
use Leporello\ContentError;
use Leporello\Schema\Site;
use Leporello\Schema\Template;

/**
 * What decides each Page's URLs and whether visitors find it there, and nothing else: where it sits in `content/`, the
 * Translation paths it holds in each language, its slug Translations, and whether it is a draft. It is small enough to move through the Change log
 * in either direction, so the URLs a Site had at every seq can be worked out from its URLs now (the
 * redirects), and the URLs a Change set would leave before it goes live (Publish).
 *
 * @phpstan-type Entry array{id: string, isDraft: bool, langs: array<string, list<string>>, slugs: array<string, string>}
 * @phpstan-type Problem array{page: string, field: string, lang?: string, message: string}
 */
final readonly class UrlState
{
    /**
     * @param array<int|string, Entry> $pages by path in `content/`, in path order; PHP turns a path of digits only, such as `2027`, into an integer key
     * @param list<string> $languages the source language first
     */
    private function __construct(
        private array $pages,
        private array $languages,
    ) {}

    public static function of(string $content, Site $schema): self
    {
        return self::fromPages(self::pagesIn($content, $schema->translationLanguages()), [$schema->sourceLanguage(), ...$schema->translationLanguages()]);
    }

    /**
     * @param array<int|string, Page> $pages by path in `content/`; that of the Site Fields has no URL and is left out
     * @param list<string> $languages the source language first
     */
    public static function fromPages(array $pages, array $languages): self
    {
        return new self(self::sorted(array_map(self::entry(...), array_filter($pages, static fn (Page $page): bool => $page->id !== Page::SITE))), $languages);
    }

    /**
     * Every Page in `content/` that a URL may reach, and the one of the Site Fields, by path in path order. A page.json that does not
     * parse is left out: `check` reports it, and one broken file must not take every other Page down with it.
     * A read that fails is different. The Page is there, so leaving it out would answer 404 for it, and
     * other Pages would be cached without it in their menu.
     *
     * @param list<string> $translationLanguages
     * @return array<int|string, Page>
     * @throws Unreadable when the host fails to read a page.json or to look into a folder
     */
    public static function pagesIn(string $content, array $translationLanguages): array
    {
        $pages = [];
        foreach (Pages::files($content) as $file) {
            $tree = substr(dirname($file), strlen($content) + 1);
            if ($tree === '' || UrlTree::unreachable($tree, $translationLanguages) !== null) {
                continue;
            }
            $json = @file_get_contents($file);
            if ($json === false) {
                if (Unreadable::isThere($file)) {
                    throw new Unreadable($file);
                }
                // Moved or deleted since the folder was listed.
                continue;
            }
            try {
                $pages[$tree] = Page::fromJson($json, "content/$tree/page.json");
            } catch (ContentError) {
                continue;
            }
        }
        // Never written from here, so its format says nothing.
        $pages[Template::SITE] ??= Page::emptySite(1);
        ksort($pages, SORT_STRING);

        return $pages;
    }

    /**
     * The state after the changes ($forward) or before them, read from their `after` or `before`. A move
     * carries the Page's child Pages along, as the folder rename does.
     *
     * @param list<FieldChange> $changes one Change set's
     */
    public function through(array $changes, bool $forward): self
    {
        $source = $this->languages[0];
        $changes = array_values(array_filter($changes, static fn (FieldChange $change) => in_array($change->field, ['$page', '$path', Page::STATUS], true) || $change->translates($source)));
        if ($changes === []) {
            return $this;
        }
        $side = static fn (FieldChange $change): mixed => $forward ? $change->after : $change->before;
        $index = self::index($this->pages);
        $placed = [];
        foreach ($changes as $change) {
            if ($change->field === '$path') {
                $at = $side($change);
                $placed[$change->page] = is_string($at) ? $at : null;
            }
        }

        $moved = [];
        $resolve = function (string $path) use (&$resolve, &$moved, $index, $placed): ?string {
            if (array_key_exists($path, $moved)) {
                return $moved[$path];
            }
            $id = $this->pages[$path]['id'];
            $slash = strrpos($path, '/');
            $parent = $slash === false ? null : substr($path, 0, $slash);

            return $moved[$path] = match (true) {
                $index[$id] === $path && array_key_exists($id, $placed) => $placed[$id],
                $parent === null || !isset($this->pages[$parent]) => $path,
                default => ($at = $resolve($parent)) === null ? null : $at . substr($path, (int) $slash),
            };
        };
        $pages = [];
        foreach ($this->pages as $path => $entry) {
            $at = $resolve((string) $path);
            if ($at !== null) {
                $pages[$at] ??= $entry;
            }
        }
        $index = self::index($pages);
        foreach ($changes as $change) {
            $page = $side($change);
            // Without a `$path` beside it, as `adopt` and a content format step record one, the Page stays where it is.
            $at = $placed[$change->page] ?? $index[$change->page] ?? null;
            if ($change->field === '$page' && $page !== null && $at !== null) {
                $pages[$at] = self::entry(Page::fromDecoded($page, "$change->page \$page"));
            }
        }

        $index = self::index($pages);
        foreach ($changes as $change) {
            $at = $index[$change->page] ?? null;
            if ($at !== null && $change->field === Page::STATUS) {
                $pages[$at] = ['isDraft' => $side($change) === 'draft'] + $pages[$at];
            }
            if ($at === null || $change->lang === null || !$change->translates($source)) {
                continue;
            }
            $entry = $pages[$at];
            $translation = $side($change);
            $paths = array_values(array_diff($entry['langs'][$change->lang] ?? [], [$change->field]));
            $entry['langs'][$change->lang] = $translation === null ? $paths : [...$paths, $change->field];
            if ($entry['langs'][$change->lang] === []) {
                unset($entry['langs'][$change->lang]);
            }
            if ($change->field === UrlTree::SLUG) {
                unset($entry['slugs'][$change->lang]);
                $slug = self::slug($translation);
                if ($slug !== null) {
                    $entry['slugs'][$change->lang] = $slug;
                }
            }
            $pages[$at] = $entry;
        }

        return new self(self::sorted($pages), $this->languages);
    }

    /** The ID of the Page at a path in `content/`. */
    public function id(string $path): ?string
    {
        return $this->pages[$path]['id'] ?? null;
    }

    public function isDraft(string $path): bool
    {
        return $this->pages[$path]['isDraft'] ?? false;
    }

    /**
     * Each Page's URL in each language it exists in, by path in path order. A Page exists in the source
     * language, and in another once it holds a Translation into it. Its URL there is its path with each
     * segment replaced by that Page's slug Translation, where it has one.
     *
     * @return array<int|string, array<string, string>> path => language => URL
     */
    public function urls(): array
    {
        $urls = [];
        foreach ($this->pages as $path => $entry) {
            $path = (string) $path;
            if (UrlTree::unreachable($path, array_slice($this->languages, 1)) !== null) {
                continue;
            }
            foreach ($this->languages as $i => $lang) {
                if ($i === 0 || isset($entry['langs'][$lang])) {
                    $urls[$path][$lang] = $this->url($path, $i === 0 ? null : $lang);
                }
            }
        }

        return $urls;
    }

    /**
     * Every URL two or more Pages share, with its language and their paths in path order.
     *
     * @return array<string, array{string, list<string>}>
     */
    public function clashes(): array
    {
        $byUrl = [];
        foreach ($this->urls() as $path => $byLang) {
            foreach ($byLang as $lang => $url) {
                $byUrl[$url] ??= [$lang, []];
                $byUrl[$url][1][] = (string) $path;
            }
        }

        return array_filter($byUrl, static fn (array $sharing) => count($sharing[1]) > 1);
    }

    /**
     * The URLs the changes would make two Pages share, each named on the Pages the changes touch.
     *
     * @param list<FieldChange> $changes one Change set's
     * @return list<Problem>
     */
    public function clashesAfter(array $changes): array
    {
        $had = $this->clashes();
        $after = $this->through($changes, true);
        $touched = array_map(static fn (FieldChange $change) => $change->page, $changes);
        $problems = [];
        foreach ($after->clashes() as $url => [$lang, $paths]) {
            if (isset($had[$url])) {
                continue;
            }
            $ids = array_map(static fn (string $path) => $after->pages[$path]['id'], $paths);
            foreach (array_intersect($ids, $touched) ?: $ids as $id) {
                $problems[] = $this->clash($id, $lang, $url, $ids);
            }
        }

        return $problems;
    }

    /**
     * The problem of one Page that shares its URL with other Pages.
     *
     * @param list<string> $ids every Page at the URL
     * @return Problem
     */
    public function clash(string $id, string $lang, string $url, array $ids): array
    {
        $other = array_values(array_diff($ids, [$id]))[0] ?? $id;

        return ['page' => $id]
            + ($lang === $this->languages[0] ? ['field' => '$path'] : ['field' => UrlTree::SLUG, 'lang' => $lang])
            + ['message' => "its URL $url is the URL of $other too"];
    }

    private function url(string $path, ?string $lang): string
    {
        if ($path === 'home') {
            return $lang === null ? '/' : "/$lang/";
        }
        $folders = explode('/', $path);
        $segments = $folders;
        if ($lang !== null) {
            foreach (array_keys($folders) as $i) {
                $segments[$i] = $this->pages[implode('/', array_slice($folders, 0, $i + 1))]['slugs'][$lang] ?? $folders[$i];
            }
        }

        return ($lang === null ? '' : "/$lang") . '/' . implode('/', $segments) . '/';
    }

    /** @return Entry */
    private static function entry(Page $page): array
    {
        $langs = [];
        $slugs = [];
        foreach ($page->translations() as $lang => $byPath) {
            $paths = $byPath instanceof \stdClass ? array_map(strval(...), array_keys(get_object_vars($byPath))) : [];
            if ($paths !== []) {
                $langs[$lang] = $paths;
            }
            $slug = self::slug($page->translation($lang, UrlTree::SLUG));
            if ($slug !== null) {
                $slugs[$lang] = $slug;
            }
        }

        return ['id' => $page->id, 'isDraft' => $page->status === 'draft', 'langs' => $langs, 'slugs' => $slugs];
    }

    /**
     * @param array<int|string, Entry> $pages
     * @return array<string, string> each Page's path in `content/`, by its ID
     */
    private static function index(array $pages): array
    {
        $index = [];
        foreach ($pages as $path => $entry) {
            $index[$entry['id']] ??= (string) $path;
        }

        return $index;
    }

    /** A slug Translation's value, when it is one URL segment. */
    private static function slug(mixed $translation): ?string
    {
        $value = $translation instanceof \stdClass ? $translation->value ?? null : null;

        return is_string($value) && preg_match(UrlTree::SEGMENT, $value) === 1 ? $value : null;
    }

    /**
     * @param array<int|string, Entry> $pages
     * @return array<int|string, Entry>
     */
    private static function sorted(array $pages): array
    {
        ksort($pages, SORT_STRING);

        return $pages;
    }
}
