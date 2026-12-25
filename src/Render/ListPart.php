<?php

declare(strict_types=1);

namespace Leporello\Render;

/**
 * Which part of its list a Page shows, as its List path says: `/aktuelles/oberstufe/seite-2/` is the second
 * page of the entries filtered by `oberstufe`. A Page at its own URL shows the first page of all of them.
 */
final class ListPart
{
    /** How many pages the list has: what the render found, so 1 until a template pages a list. */
    public int $count = 1;

    public function __construct(
        public readonly ?string $filter = null,
        public readonly int $number = 1,
    ) {}

    /** What comes after the Page's URL, '' for the first page of all entries. */
    public function path(string $lang): string
    {
        return ($this->filter === null ? '' : "$this->filter/") . ($this->number === 1 ? '' : self::word($lang) . "-$this->number/");
    }

    /** What a numbered page is called in a URL. */
    public static function word(string $lang): string
    {
        return $lang === 'de' ? 'seite' : 'page';
    }
}
