<?php

declare(strict_types=1);

namespace Leporello\Changes;

/**
 * What changed in a text, in the few words that did: `„… um 8 Uhr …“ statt „7 Uhr“`, `„und Kuchen“ ergänzt`.
 * Texts are compared word by word, so one that was edited in two places says both.
 *
 * A Hunk is where words left the text before and came into the one after: from and to in each.
 *
 * @phpstan-type Hunk array{int, int, int, int}
 */
final class TextWords
{
    /** No quote is longer, in characters. */
    public const int QUOTE = 60;

    /** The words around a change that say where it is. */
    private const int AROUND = 3;

    /** Changes with fewer words between them than this are one. */
    private const int APART = 3;

    /** More pairs of words than these are not compared one by one: the whole stretch counts as another. */
    private const int MOST_PAIRS = 250_000;

    public static function quoted(string $text, int $most = self::QUOTE): string
    {
        return '„' . strtr(self::short($text, $most), ['„' => '‚', '“' => '‘', '”' => '‘', '"' => '‘']) . '“';
    }

    /** One line of $text, cut at a word where it is longer than $most. */
    public static function short(string $text, int $most = self::QUOTE): string
    {
        $line = trim((string) preg_replace('/\s+/u', ' ', $text));
        if (mb_strlen($line) <= $most) {
            return $line;
        }
        $cut = mb_substr($line, 0, $most - 1);
        $space = mb_strrpos($cut, ' ');

        return rtrim($space === false || $space < $most / 2 ? $cut : mb_substr($cut, 0, $space), ' ,;:') . ' …';
    }

    /** @return list<string> */
    public static function words(string $text): array
    {
        return preg_split('/\s+/u', $text, flags: PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /** @return list<string> what became of $before, a phrase for each place */
    public static function changed(string $before, string $after): array
    {
        if (mb_strlen($before) <= self::QUOTE && mb_strlen($after) <= self::QUOTE) {
            return [self::quoted($after) . ' statt ' . self::quoted($before)];
        }
        [$was, $is] = [self::words($before), self::words($after)];
        $hunks = self::hunks($was, $is);

        return $hunks === [] ? ['Abstände oder Zeilen geändert'] : array_map(static fn (array $hunk): string => self::phrase($was, $is, $hunk), $hunks);
    }

    /**
     * One change in words, with those around it when it is too small to say by itself where it is.
     *
     * @param list<string> $was
     * @param list<string> $is
     * @param Hunk $hunk
     * @param array{int, int} $within the words of $is that stand in the same paragraph
     */
    public static function phrase(array $was, array $is, array $hunk, ?array $within = null): string
    {
        [$from, $to, $start, $end] = $hunk;
        $gone = array_slice($was, $from, $to - $from);
        $came = array_slice($is, $start, $end - $start);
        if ($gone === [] && count($came) >= self::AROUND) {
            return self::quoted(implode(' ', $came)) . ' ergänzt';
        }
        if ($came === [] && count($gone) >= self::AROUND) {
            return self::quoted(implode(' ', $gone)) . ' gestrichen';
        }
        [$first, $last] = $within ?? [0, count($is)];
        $left = max($first, $start - self::AROUND);
        $right = max($end, min($last, $end + self::AROUND));
        $now = ($left > $first ? '… ' : '') . implode(' ', array_slice($is, $left, $right - $left)) . ($right < $last ? ' …' : '');
        $long = mb_strlen($now) > self::QUOTE + 4 ? implode(' ', $came) : $now;

        return match (true) {
            $gone === [] => self::quoted(implode(' ', $came)) . ' ergänzt: ' . self::quoted($now, 2 * self::QUOTE),
            $came === [] => self::quoted(implode(' ', $gone)) . ' gestrichen' . ($left === $right ? '' : ': ' . self::quoted($now, 2 * self::QUOTE)),
            default => self::quoted($long, self::QUOTE + 4) . ' statt ' . self::quoted(implode(' ', $gone)),
        };
    }

    /**
     * Where two rows of words differ, in order. Two places with fewer than $apart words between them are one.
     *
     * @param list<string> $was
     * @param list<string> $is
     * @return list<Hunk>
     */
    public static function hunks(array $was, array $is, int $apart = self::APART): array
    {
        $most = min(count($was), count($is));
        for ($start = 0; $start < $most && $was[$start] === $is[$start]; $start++);
        for ($end = 0; $end < $most - $start && $was[count($was) - 1 - $end] === $is[count($is) - 1 - $end]; $end++);
        $a = array_slice($was, $start, count($was) - $end - $start);
        $b = array_slice($is, $start, count($is) - $end - $start);
        if ($a === [] && $b === []) {
            return [];
        }
        $hunks = [];
        foreach ($a === [] || $b === [] || count($a) * count($b) > self::MOST_PAIRS ? [[0, count($a), 0, count($b)]] : self::between($a, $b) as [$from, $to, $first, $last]) {
            $before = array_pop($hunks);
            if ($before !== null && $from + $start - $before[1] < $apart) {
                $hunks[] = [$before[0], $to + $start, $before[2], $last + $start];
            } else {
                array_push($hunks, ...($before === null ? [] : [$before]), ...[[$from + $start, $to + $start, $first + $start, $last + $start]]);
            }
        }

        return $hunks;
    }

    /**
     * The differences around the longest row of words that both hold.
     *
     * @param non-empty-list<string> $a
     * @param non-empty-list<string> $b
     * @return list<Hunk>
     */
    private static function between(array $a, array $b): array
    {
        [$rows, $columns] = [count($a), count($b)];
        // The longest common row from each pair of words on, row by row from the end.
        $table = [array_fill(0, $columns + 1, 0)];
        for ($i = $rows - 1; $i >= 0; $i--) {
            $below = $table[count($table) - 1];
            $row = array_fill(0, $columns + 1, 0);
            for ($j = $columns - 1; $j >= 0; $j--) {
                $row[$j] = $a[$i] === $b[$j] ? $below[$j + 1] + 1 : max($below[$j], $row[$j + 1]);
            }
            $table[] = $row;
        }
        $table = array_reverse($table);
        $hunks = [];
        [$i, $j, $from, $first] = [0, 0, 0, 0];
        while ($i < $rows || $j < $columns) {
            if ($i < $rows && $j < $columns && $a[$i] === $b[$j]) {
                if ($i > $from || $j > $first) {
                    $hunks[] = [$from, $i, $first, $j];
                }
                [$from, $first] = [++$i, ++$j];
            } elseif ($j < $columns && ($i === $rows || $table[$i][$j + 1] >= $table[$i + 1][$j])) {
                $j++;
            } else {
                $i++;
            }
        }
        if ($i > $from || $j > $first) {
            $hunks[] = [$from, $i, $first, $j];
        }

        return $hunks;
    }
}
