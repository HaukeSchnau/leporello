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

    /** The part that $path, what comes after a Page's URL in $lang, names. Whether the Page's list has that filter, only the Schema says. */
    public static function at(string $path, string $lang): self
    {
        $segments = explode('/', rtrim($path, '/'));
        $number = self::number(end($segments), $lang);
        if ($number !== null) {
            array_pop($segments);
        }

        return new self($segments === [] ? null : implode('/', $segments), $number ?? 1);
    }

    /** Which page of a list a segment of a URL in $lang means, such as 2 for `seite-2`, or null when it means none. */
    public static function number(string $segment, string $lang): ?int
    {
        return preg_match('/\A' . self::word($lang) . '-([1-9]\d{0,3})\z/', $segment, $match) === 1 ? (int) $match[1] : null;
    }

    /** What a numbered page is called in a URL. */
    private static function word(string $lang): string
    {
        return $lang === 'de' ? 'seite' : 'page';
    }
}
