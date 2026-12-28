<?php

declare(strict_types=1);

namespace Leporello\Render;

use Leporello\Content\Page;
use Leporello\Content\Pages;
use Leporello\ContentError;
use Leporello\Schema\Pages as PagesField;
use Leporello\Schema\Site;

/**
 * `$pages` in a template: the Pages of a Template, for a list such as the upcoming events. Behind
 * `$page` and a link, it also gives the Pages around a Page and the Page a link leads to. It notes what
 * the render showed of other Pages, so the HTML cache lets go of it when one of them changes.
 */
final class Listing
{
    /** @var array<string, true> */
    private array $listed = [];

    /** @var array<string, true> */
    private array $shown = [];

    /** @var array<string, string> Page ID => path in `content/`; of two Pages with one ID, the first wins */
    private array $paths = [];

    /** @var array<string, list<int|string>> the paths right inside each folder, in order */
    private array $folders = [];

    /**
     * @param array<int|string, array{Page, array<string, string>}> $pages each Page and its URL in each language it exists in, by path in `content/`, in order (Pages::inOrder())
     * @param string $lang the language being rendered
     * @param string $origin what makes those URLs absolute
     * @param string $current the ID of the Page being rendered
     * @param \Closure(Page, self): Values $values reads a Page's Fields as part of this render
     */
    public function __construct(
        private readonly Site $schema,
        private readonly array $pages,
        private readonly string $lang,
        public readonly string $origin,
        public readonly string $current,
        private readonly \Closure $values,
    ) {
        foreach ($pages as $path => [$page]) {
            $this->paths[$page->id] ??= (string) $path;
            $this->folders[self::folder((string) $path)][] = $path;
        }
    }

    /**
     * Every listed Page of a Template that exists in the language being rendered: the newest first when the
     * Template lists them by a date, whichever folder each lies in, and otherwise in the order the editors
     * gave them (Pages::inOrder()). As in the menu, drafts and unlisted Pages stay out. A template sorts and filters the list by the Pages'
     * own Fields:
     *
     *     $termine = $pages->of(\Site\TerminPage::class);
     *     usort($termine, static fn ($a, $b) => $a->start->raw() <=> $b->start->raw());
     *
     * @template T of PageView
     * @param class-string<T> $class the typed class of the Template's Pages, such as `\Site\TerminPage::class`
     * @return list<T>
     */
    public function of(string $class): array
    {
        return $this->matching($class, $this->template($class));
    }

    /**
     * The same list as of(), limited to Pages whose Pages Field names $target.
     *
     * @template T of PageView
     * @param class-string<T> $class
     * @return list<T>
     */
    public function naming(string $class, PageView $target, string $field): array
    {
        $name = $this->template($class);
        $template = $this->schema->template($name);
        $pages = $template?->field($field);
        if (!$pages instanceof PagesField) {
            throw new ContentError("$name has no Pages Field $field.");
        }
        $id = $target->url()->page;
        $path = $this->paths[$id] ?? null;
        if ($path === null || !$pages->allows($this->pages[$path][0]->template)) {
            return [];
        }

        return $this->matching($class, $name, static function (Page $page) use ($id, $field, $pages, $template): bool {
            $ids = $page->field($field);

            return is_array($ids) && in_array($id, $ids, true)
                && ($pages->condition() === null || !isset($template->hidden((object) $page->fields())[$field]));
        });
    }

    /**
     * @template T of PageView
     * @param class-string<T> $class
     * @param ?\Closure(Page): bool $matches
     * @return list<T>
     */
    private function matching(string $class, string $template, ?\Closure $matches = null): array
    {
        $this->listed[$template] = true;
        $pages = array_filter($this->pages, fn (array $entry): bool => $entry[0]->template === $template
            && $this->isListed(...$entry)
            && ($matches === null || $matches($entry[0])));
        $dated = $this->schema->template($template)?->dateField();
        if ($dated !== null) {
            uasort($pages, static fn (array $a, array $b): int => strcmp(Pages::dateKey($a[0]->field($dated)), Pages::dateKey($b[0]->field($dated))));
        }
        $views = [];
        foreach ($pages as [$page]) {
            $view = $this->view($page);
            if ($view instanceof $class) {
                $views[] = $view;
            }
        }

        return $views;
    }

    /**
     * @param list<string> $ids
     * @param list<string> $templates
     * @return list<PageView>
     */
    public function selected(array $ids, array $templates): array
    {
        $views = [];
        foreach ($ids as $id) {
            $view = $this->page($id, $templates);
            if ($view !== null) {
                $views[] = $view;
            }
        }

        return $views;
    }

    /**
     * The public Page a link leads to, listed or not, or null for a draft or a Page that is gone.
     *
     * @param list<string> $templates allowed Templates, all when empty
     */
    public function page(string $id, array $templates = []): ?PageView
    {
        $path = $this->paths[$id] ?? null;
        if ($path === null) {
            return null;
        }
        $this->shown["/$path"] = true;
        [$page] = $this->pages[$path];

        return $page->status === 'draft' || ($templates !== [] && !in_array($page->template, $templates, true)) ? null : $this->view($page);
    }

    /** The Page's parent, for PageView::parent(). */
    public function parent(string $id): ?PageView
    {
        return $this->at(self::folder($this->paths[$id] ?? ''));
    }

    /** @return list<PageView> for PageView::ancestors() */
    public function ancestors(string $id): array
    {
        $ancestors = [];
        for ($path = self::folder($this->paths[$id] ?? ''); $path !== ''; $path = self::folder($path)) {
            array_unshift($ancestors, $this->at($path));
        }

        return array_values(array_filter($ancestors));
    }

    /** @return list<PageView> for PageView::children() */
    public function children(string $id): array
    {
        return isset($this->paths[$id]) ? $this->under($this->paths[$id]) : [];
    }

    /** @return list<PageView> for PageView::siblings() */
    public function siblings(string $id): array
    {
        return isset($this->paths[$id]) ? $this->under(self::folder($this->paths[$id])) : [];
    }

    /**
     * The Page's URL in each language it exists in, none for a Page that is not in the URL tree.
     *
     * @return array<string, string>
     */
    public function urls(string $id): array
    {
        return isset($this->paths[$id]) ? $this->pages[$this->paths[$id]][1] : [];
    }

    /** The path of the folder a path in `content/` sits in, '' at the top. */
    public static function folder(string $path): string
    {
        return substr($path, 0, (int) strrpos($path, '/'));
    }

    private function at(string $path): ?PageView
    {
        $this->shown["/$path"] = true;
        [$page, $urls] = $this->pages[$path] ?? [null, []];

        return $page !== null && $this->isListed($page, $urls) ? $this->view($page) : null;
    }

    /** @return list<PageView> the Pages right inside a folder of `content/`, in order */
    private function under(string $folder): array
    {
        $this->shown["/$folder/"] = true;
        $views = [];
        foreach ($this->folders[$folder] ?? [] as $path) {
            [$page, $urls] = $this->pages[$path];
            if ($this->isListed($page, $urls)) {
                $views[] = $this->view($page);
            }
        }

        return $views;
    }

    /** @param array<string, string> $urls */
    private function isListed(Page $page, array $urls): bool
    {
        return $page->status === 'listed' && isset($urls[$this->lang]);
    }

    private function view(Page $page): PageView
    {
        return ($this->values)($page, $this)->view();
    }

    private function template(string $class): string
    {
        foreach ($this->schema->templateNames() as $name) {
            if (TemplateClasses::page($name) === $class) {
                return $name;
            }
        }
        throw new ContentError("\$pages->of() takes the class of a Template's Pages, such as \Site\TerminPage::class, not $class.");
    }

    /** @return list<string> the Templates whose Pages the render listed, found or not */
    public function templates(): array
    {
        return array_keys($this->listed);
    }

    /**
     * What the render showed of other Pages: `termin` for the list of a Template's Pages, `/termine/markt`
     * for one Page by its path in `content/`, and `/termine/` for the Pages right below one. Pages it
     * looked for and left out count too, since a change can bring them in.
     *
     * @return list<string>
     */
    public function shown(): array
    {
        return [...$this->templates(), ...array_keys($this->shown)];
    }
}
