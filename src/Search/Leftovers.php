<?php

declare(strict_types=1);

namespace Leporello\Search;

use Leporello\Content\Page;
use Leporello\Schema\Site;

/**
 * Where a value that a Publish replaced still stands: a deadline moved in one place that another Page still gives as it
 * was. Only a Fact is asked about, and only one that another of its kind took the place of in the same line, so a
 * rewritten sentence asks nothing.
 *
 * It must not cry wolf, since whoever reads three of these in vain reads no more. A day to come with its year, a street and
 * a name spelled anew are the same thing wherever they stand. These may be right where they still are:
 *
 * - A price, a time, and a day that is over or lacks its year are anybody's, and whoever takes over a job from someone
 *   leaves them their other ones. They count only beside a word that the changed place has too and few Pages do.
 * - A phone number or an email address in someone's entry may be one that several share, and that person got their own.
 *   It counts only where that person is named as well. In the Site Fields it is the Site's own, and counts everywhere.
 * - A Page listed by a date that is over tells what was, and there only days to come count.
 *
 * @phpstan-type Line array{path: string, text: string, kind: 'text'|'value'|'name'}
 * @phpstan-type Place array{page: string, field: string, lang?: string, text: list<string>}
 * @phpstan-type Gone array{fact: Fact, days: list<Fact>, words: list<string>, of: ?string, isRenamed: bool}
 */
final readonly class Leftovers
{
    private const int EXCERPT = 110;
    /** Two words that start with as many letters are taken for one, as "Anmeldeschluss" and "Anmeldung". */
    private const int SHARED = 5;
    /** A word on more than one of so many Pages says nothing about what a line is about. */
    private const int RARE = 12;

    private PageText $text;

    public function __construct(private Site $schema)
    {
        $dump = json_decode(json_encode($schema->toDump(), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        $this->text = new PageText(is_array($dump) ? $dump : [], forTeam: true);
    }

    /**
     * @param \Closure(): iterable<Page> $pages the Pages visitors see and the Site Fields, asked for only when there is something to look for
     * @param string $today as Schema\Date writes it
     * @return list<array{said: string, places: non-empty-list<Place>}> each value that still stands somewhere, with a place for each Field
     */
    public function __invoke(Page $before, Page $after, \Closure $pages, string $today): array
    {
        $gone = $this->gone($before, $after);
        if ($gone === []) {
            return [];
        }
        $languages = [null, ...$this->schema->translationLanguages()];
        $texts = [];
        foreach ($pages() as $page) {
            $page = $page->id === $after->id ? $after : $page;
            $hidden = self::hidden($page);
            $source = $this->text->lines($page, null);
            foreach ($languages as $lang) {
                $lines = $lang === null ? $source : array_values(array_udiff($this->text->lines($page, $lang), $source, static fn (array $a, array $b): int => [$a['path'], $a['text']] <=> [$b['path'], $b['text']]));
                $texts[] = [$page, $lang, array_values(array_filter($lines, static fn (array $line): bool => array_intersect(explode('/', $line['path']), $hidden) === [])), $this->isOver($page, $today)];
            }
        }
        $isRare = self::isRare(array_column($texts, 2));
        $found = [];
        foreach ($gone as $one) {
            $isShared = static fn (string ...$around): bool => self::shares($one['words'], self::words($around), $isRare);
            $places = [];
            foreach ($texts as [$page, $lang, $lines, $isOver]) {
                foreach ($lines as $i => $line) {
                    $at = "$page->id {$line['path']} $lang";
                    $match = isset($places[$at]) ? null : self::match($one, $isShared, $lines, $i, $isOver, $today);
                    if ($match !== null) {
                        $places[$at] = ['page' => $page->id, 'field' => $line['path']] + ($lang === null ? [] : ['lang' => $lang]) + ['text' => $match];
                    }
                }
            }
            if ($places !== []) {
                $found[] = ['said' => $one['fact']->said, 'places' => array_values($places)];
            }
        }

        return $found;
    }

    /**
     * What the changes replaced: each Fact that a line held and the line in its place doesn't, when that has another of its kind.
     *
     * @return list<Gone>
     */
    private function gone(Page $before, Page $after): array
    {
        $gone = [];
        foreach ([null, ...$this->schema->translationLanguages()] as $lang) {
            [$was, $is] = [$this->text->lines($before, $lang), $this->text->lines($after, $lang)];
            $now = [];
            foreach ($is as $line) {
                $now[$line['path']][] = $line['text'];
            }
            foreach ($was as $i => $line) {
                $facts = in_array($line['text'], $now[$line['path']] ?? [], true) || $this->isListingDate($before, $line) ? [] : Fact::in($line['text'], $line['kind']);
                $next = $facts === [] ? [] : self::nextOf($line, $facts, array_diff($now[$line['path']] ?? [], array_column(array_filter($was, static fn (array $other): bool => $other['path'] === $line['path']), 'text')));
                foreach ($next === [] ? [] : $facts as $fact) {
                    $isNew = static fn (Fact $other): bool => $other->kind === $fact->kind && !self::holds($facts, $other);
                    $isKept = $fact->kind === FactKind::Time && !self::isSameDay($facts, $next);
                    if (!$isKept && !self::holds($next, $fact) && array_filter($next, $isNew) !== [] && array_filter($gone, static fn (array $other): bool => $other['fact']->is($fact)) === []) {
                        $gone[] = [
                            'fact' => $fact,
                            'days' => self::days($facts),
                            'words' => array_values(array_diff(self::words([is_string($title = $before->field('title')) ? $title : '', ...self::around($was, $i)]), self::words([$fact->said]))),
                            'of' => $before->id === Page::SITE ? null : self::named($was, $i),
                            'isRenamed' => array_intersect(explode(' ', $fact->key), explode(' ', $next[0]->key)) !== [],
                        ];
                    }
                }
            }
        }

        return $gone;
    }

    /**
     * The day a piece of news stands under is said nowhere else, unlike that of an event.
     *
     * @param Line $line
     */
    private function isListingDate(Page $page, array $line): bool
    {
        $template = $this->schema->template($page->template);

        return $template !== null && $line['kind'] === 'value' && $template->dateField() === $line['path'] && !$template->looksAhead();
    }

    /**
     * The Facts of the line that took the place of $line: the one most like it but for its Facts, none when no line is.
     *
     * @param Line $line
     * @param non-empty-list<Fact> $facts
     * @param array<string> $new
     * @return list<Fact>
     */
    private static function nextOf(array $line, array $facts, array $new): array
    {
        $rest = static function (string $text, array $facts): array {
            foreach ($facts as $fact) {
                $text = $fact instanceof Fact ? substr_replace($text, str_repeat(' ', $fact->length), $fact->at, $fact->length) : $text;
            }

            return array_unique(preg_split('/[^\p{L}\p{N}]+/u', $text, flags: PREG_SPLIT_NO_EMPTY) ?: []);
        };
        $words = $rest($line['text'], $facts);
        $best = [0.49, []];
        foreach ($new as $text) {
            $others = Fact::in($text, $line['kind']);
            $theirs = $rest($text, $others);
            $all = count(array_unique([...$words, ...$theirs]));
            $alike = $all === 0 || $line['kind'] !== 'text' ? 1.0 : count(array_intersect($words, $theirs)) / $all;
            $best = $alike > $best[0] ? [$alike, $others] : $best;
        }

        return $best[1];
    }

    /**
     * @param Gone $gone
     * @param \Closure(string...): bool $isShared whether texts have a word of the changed place that few Pages have
     * @param list<Line> $lines
     * @return list<string>|null the words around it, of which every second part is the value; null when the line doesn't hold it
     */
    private static function match(array $gone, \Closure $isShared, array $lines, int $i, bool $isOver, string $today): ?array
    {
        ['text' => $text, 'kind' => $kind] = $lines[$i];
        $fact = $gone['fact'];
        if ($kind === 'value' || !$fact->mayBeIn($text)) {
            return null;
        }
        if ($fact->kind === FactKind::Name) {
            $at = $isOver || preg_match('/(?<![\p{L}\p{N}])' . preg_quote($fact->key, '/') . '(?![\p{L}\p{N}])/u', $text, $match, PREG_OFFSET_CAPTURE) !== 1 ? null : $match[0][1];

            return $at === null || (!$gone['isRenamed'] && !$isShared(...self::around($lines, $i))) ? null : self::excerpt($text, $at, strlen($fact->key));
        }
        $facts = Fact::in($text);
        $isAhead = $fact->kind === FactKind::Day && $fact->date() >= $today;
        foreach ($facts as $held) {
            if (!$held->is($fact) || ($isOver && !($isAhead && $held->year !== null))) {
                continue;
            }
            $counts = match ($fact->kind) {
                FactKind::Day => ($isAhead && $held->year !== null) || (($fact->date() ?? $today) >= self::yearBefore($today) && $isShared(...self::around($lines, $i))),
                FactKind::Time => self::isSameDay($gone['days'], self::days($facts)) || $isShared(...self::around($lines, $i)),
                FactKind::Price => $isShared(...self::around($lines, $i)),
                FactKind::Phone, FactKind::Mail => $gone['of'] === null || str_contains(implode("\n", self::around($lines, $i)), $gone['of']),
                default => true,
            };
            if ($counts) {
                return self::excerpt($text, $held->at, $held->length);
            }
        }

        return null;
    }

    private static function yearBefore(string $today): string
    {
        return ((int) substr($today, 0, 4) - 1) . substr($today, 4);
    }

    /**
     * Whom the entry a line is in is about, null outside of one that names someone.
     *
     * @param list<Line> $lines
     */
    private static function named(array $lines, int $i): ?string
    {
        $entry = dirname($lines[$i]['path']);
        foreach ($lines as $line) {
            if ($line['kind'] === 'name' && dirname($line['path']) === $entry) {
                return Fact::in($line['text'], 'name')[0]->key ?? trim($line['text']);
            }
        }

        return null;
    }

    /** Whether the Page is an event that is over, or news from before today. */
    private function isOver(Page $page, string $today): bool
    {
        $field = $this->schema->template($page->template)?->dateField();
        $date = $field === null ? null : $page->field($field);

        return is_string($date) && substr($date, 0, 10) < $today;
    }

    /** @return list<string> the IDs of the Sections that visitors don't see */
    private static function hidden(Page $page): array
    {
        $hidden = [];
        foreach ($page->fields() as $value) {
            foreach (is_array($value) ? $value : [] as $part) {
                if ($part instanceof \stdClass && ($part->hidden ?? false) === true && is_string($part->id ?? null)) {
                    $hidden[] = $part->id;
                }
            }
        }

        return $hidden;
    }

    /**
     * A line with what stands beside it: the rest of its entry, or in a text the lines before and after.
     *
     * @param list<Line> $lines
     * @return list<string>
     */
    private static function around(array $lines, int $i): array
    {
        $entry = str_contains($lines[$i]['path'], '/it_') ? substr($lines[$i]['path'], 0, (int) strrpos($lines[$i]['path'], '/') + 1) : null;
        $beside = array_filter($lines, static fn (array $line, int $j): bool => ($entry !== null && str_starts_with($line['path'], $entry)) || ($line['path'] === $lines[$i]['path'] && abs($i - $j) <= 1), ARRAY_FILTER_USE_BOTH);

        return array_column($beside, 'text');
    }

    /**
     * @param array<string> $texts
     * @return list<string> each word that is long enough to be about something, as Tokens::fold() writes it
     */
    private static function words(array $texts): array
    {
        preg_match_all('/\p{L}{' . self::SHARED . ',}/u', Tokens::fold(mb_strtolower(implode("\n", $texts), 'UTF-8')), $match);

        return array_values(array_unique($match[0]));
    }

    /**
     * @param list<string> $some
     * @param list<string> $others
     * @param \Closure(string): bool $isRare
     */
    private static function shares(array $some, array $others, \Closure $isRare): bool
    {
        foreach ($some as $one) {
            foreach ($others as $other) {
                $start = substr($one, 0, strspn($one ^ $other, "\0"));
                if (strlen($start) >= self::SHARED && $isRare($start)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param list<list<Line>> $texts
     * @return \Closure(string): bool whether few Pages have a word that starts so. It reads them once, with the first question.
     */
    private static function isRare(array $texts): \Closure
    {
        $plain = null;
        $known = [];

        return static function (string $start) use ($texts, &$plain, &$known): bool {
            $plain ??= array_map(static fn (array $lines): string => Tokens::fold(mb_strtolower(implode("\n", array_column($lines, 'text')), 'UTF-8')), $texts);

            return $known[$start] ??= count(array_filter($plain, static fn (string $text): bool => str_contains($text, $start))) <= max(3, intdiv(count($texts), self::RARE));
        };
    }

    /** @param list<Fact> $facts */
    private static function holds(array $facts, Fact $fact): bool
    {
        return array_filter($facts, $fact->is(...)) !== [];
    }

    /**
     * @param list<Fact> $facts
     * @return list<Fact>
     */
    private static function days(array $facts): array
    {
        return array_values(array_filter($facts, static fn (Fact $fact): bool => $fact->kind === FactKind::Day));
    }

    /**
     * @param list<Fact> $some
     * @param list<Fact> $others
     */
    private static function isSameDay(array $some, array $others): bool
    {
        return array_filter(self::days($some), static fn (Fact $day): bool => self::holds($others, $day)) !== [];
    }

    /** @return list<string> */
    private static function excerpt(string $text, int $at, int $length): array
    {
        $before = ltrim((string) preg_replace('/\s+/u', ' ', substr($text, 0, $at)));
        $value = (string) preg_replace('/\s+/u', ' ', trim(substr($text, $at, $length)));
        $whole = $before . $value . (string) preg_replace('/\s+/u', ' ', substr($text, $at + $length));
        $shown = Excerpt::around($whole, mb_strlen($before, 'UTF-8'), mb_strlen($value, 'UTF-8'), self::EXCERPT);
        $from = (int) strpos($shown, $value, max(0, min(strlen($shown), strlen($before) - strlen($whole) + strlen($shown))));

        return [substr($shown, 0, $from), $value, substr($shown, $from + strlen($value))];
    }
}
