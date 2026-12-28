<?php

declare(strict_types=1);

namespace Leporello\Search;

/** The words around a hit. */
final class Excerpt
{
    /** How many characters before the match an excerpt starts at most. */
    private const int BEFORE = 60;

    /**
     * At most $most characters of $text around the match at $offset, cut at spaces, with an ellipsis where text is
     * left out. All are counted in characters.
     */
    public static function around(string $text, int $offset, int $length, int $most): string
    {
        $all = mb_strlen($text, 'UTF-8');
        if ($all <= $most) {
            return $text;
        }
        $start = max(0, $offset - self::BEFORE);
        $space = $start === 0 ? false : mb_strpos($text, ' ', $start, 'UTF-8');
        if ($space !== false && $space < $offset) {
            $start = $space + 1;
        }
        $end = min($all, $start + $most);
        $space = $end === $all ? false : mb_strrpos(mb_substr($text, 0, $end + 1, 'UTF-8'), ' ', 0, 'UTF-8');
        if ($space !== false && $space >= $offset + $length) {
            $end = $space;
        }

        return ($start > 0 ? '…' : '') . trim(mb_substr($text, $start, $end - $start, 'UTF-8')) . ($end < $all ? '…' : '');
    }
}
