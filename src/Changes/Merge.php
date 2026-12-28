<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\Json;

/**
 * Takes one change back out of a value that others changed since: a text by its paragraphs, a list by its entries. A whole
 * Page is often one long text, where the next typo someone mends must not keep an earlier change from being undone.
 */
final class Merge
{
    /**
     * $now without what turned $before into $after.
     *
     * @return ?array{mixed} the value alone, or null when someone changed the same paragraph or entry since, or it is no such value
     */
    public static function without(mixed $before, mixed $after, mixed $now): ?array
    {
        [$was, $is, $live] = [self::parts($before), self::parts($after), self::parts($now)];
        if ($was === null || $is === null || $live === null) {
            return null;
        }
        $keys = static fn (array $parts): array => array_map(static fn (mixed $part): string => Json::canonical($part), array_values($parts));
        $back = TextWords::hunks($keys($is), $keys($was), 1);
        $since = TextWords::hunks($keys($is), $keys($live), 1);
        $merged = $live;
        // From the end, so that what goes in or out moves no place still to come.
        foreach (array_reverse($back) as [$from, $to, $start, $end]) {
            $by = 0;
            foreach ($since as [$first, $last, $new, $newer]) {
                // One beside the other is no conflict, unless something came or went there: then nobody knows in which order they stand.
                $isBetween = $from === $to || $first === $last;
                if ($isBetween ? $first <= $to && $last >= $from : $first < $to && $last > $from) {
                    return null;
                }
                $by = $last <= $from ? $newer - $last : $by;
            }
            array_splice($merged, $from + $by, $to - $from, array_slice($was, $start, $end - $start));
        }
        if ($merged === []) {
            return [null];
        }

        return [$now instanceof \stdClass ? (object) (['content' => $merged] + get_object_vars($now)) : $merged];
    }

    /** @return ?list<mixed> the blocks of a rich text or the entries of a list, null for any other value */
    private static function parts(mixed $value): ?array
    {
        $parts = $value instanceof \stdClass && ($value->type ?? null) === 'doc' ? $value->content ?? null : $value;

        return is_array($parts) && array_is_list($parts) && array_filter($parts, static fn (mixed $part): bool => !$part instanceof \stdClass) === [] ? $parts : null;
    }
}
