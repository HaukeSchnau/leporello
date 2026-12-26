<?php

declare(strict_types=1);

namespace Leporello\Render;

/**
 * `$page` in a Template, a Section template and `site/layout.php`, each Page of a list from `$pages`, and
 * each Page around another. The Pages around it are those that are listed and exist in the language
 * being rendered, in the order of the URL tree, each its Template's typed class.
 */
abstract readonly class PageView extends View
{
    /**
     * @param array<string, array<mixed>> $fields
     * @param ?string $url the Page's URL in the language being rendered, or null for one no URL serves, such as a new Page in the panel's preview
     */
    final public function __construct(Values $values, \stdClass $stored, array $fields, private ?string $url, private Hreflang $hreflang)
    {
        parent::__construct($values, '', $stored, $fields);
    }

    /** Where the Page is, for a link to it from a list. On a List path it is that one, for the canonical link. */
    public function url(): Url
    {
        return new Url($this->values->page(), '$path', $this->url, $this->values->pages->origin);
    }

    /** Whether it is the Page being rendered, for `aria-current` in a menu. */
    public function isCurrent(): bool
    {
        return $this->values->page() === $this->values->pages->current;
    }

    /** The Page above it, or null at the top of the URL tree. */
    public function parent(): ?self
    {
        return $this->values->pages->parent($this->values->page());
    }

    /**
     * The Pages above it, from the top down, for a breadcrumb. One that is not listed is left out.
     *
     * @return list<self>
     */
    public function ancestors(): array
    {
        return $this->values->pages->ancestors($this->values->page());
    }

    /** @return list<self> the Pages right below it */
    public function children(): array
    {
        return $this->values->pages->children($this->values->page());
    }

    /** @return list<self> the Pages beside it, itself included, as a submenu shows them; isCurrent() tells it apart */
    public function siblings(): array
    {
        return $this->values->pages->siblings($this->values->page());
    }

    /**
     * The entries of a list that this URL shows: the first ones on the Page itself, and the next ones at
     * `/aktuelles/seite-2/` and so on, as many at a time as the Template's `paged()` says. A URL after the
     * last page is not found. A Template without `paged()` shows them all.
     *
     * @template T
     * @param array<T> $entries every entry, filtered and in order
     * @return Paged<T>
     */
    public function paged(array $entries): Paged
    {
        return $this->values->paged($entries);
    }

    /** The option this URL filters the list by, as the Template's `filteredBy()` allows it, or null for all entries. */
    public function filter(): ?\BackedEnum
    {
        return $this->values->filter();
    }

    /** Where the Page's list shows only the entries that chose $option, or all of them for null. */
    public function filterUrl(?\BackedEnum $option): Url
    {
        return $this->values->url(new ListPart($option === null ? null : (string) $option->value));
    }

    /** Which page of its list this URL shows, 1 for the first, for a title or a link in the layout. */
    public function pageNumber(): int
    {
        return $this->values->pageNumber();
    }

    /** Where the Page's Feed is, such as `/termine.ics` for `feed('ics')`. */
    public function feed(string $format): Url
    {
        return $this->values->feed($format);
    }

    /** The name of its Tone, which its Sections without Tones of their own have, for a `data-tone` in the layout. */
    public function tone(): string
    {
        return $this->values->tone();
    }

    /** @return list<PageLanguage> the languages the Page exists in, the source language first, for a switch between them */
    public function languages(): array
    {
        $languages = [];
        foreach ($this->values->pages->urls($this->values->page()) as $lang => $url) {
            $languages[] = new PageLanguage($lang, new Url($this->values->page(), '$path', $url, $this->values->pages->origin), $lang === $this->lang());
        }

        return $languages;
    }

    public function hreflang(): Hreflang
    {
        return $this->hreflang;
    }

    /** The Page's `title` Field, which also labels it in `$menu`, for the layout's `<title>`. Empty when its Template has none. */
    public function title(): Text
    {
        $title = $this->declares('title') ? $this->read('title') : null;

        return $title instanceof Text ? $title : new Text($this->values->page(), 'title', null);
    }
}
