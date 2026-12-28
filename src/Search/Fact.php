<?php

declare(strict_types=1);

namespace Leporello\Search;

/**
 * A value that a Page states and other Pages repeat in their own spelling: a day, a time, a phone number, an email
 * address, a price, a street with its number, or whom an entry is about. `$key` is the same for every spelling.
 */
final readonly class Fact
{
    private const array MONTHS = ['jan' => 1, 'feb' => 2, 'mär' => 3, 'mae' => 3, 'mar' => 3, 'apr' => 4, 'mai' => 5, 'may' => 5, 'jun' => 6, 'jul' => 7, 'aug' => 8, 'sep' => 9, 'okt' => 10, 'oct' => 10, 'nov' => 11, 'dez' => 12, 'dec' => 12];
    private const array NAMES = [1 => 'Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];
    private const string MONTH = '(?<month>Jan(?:uary?)?|Feb(?:ruary?)?|März|Maerz|Mär|March|Mar|April?|Mai|May|June?|Juni|July?|Juli|Aug(?:ust)?|Sept?(?:ember)?|O[kc]t(?:ober)?|Nov(?:ember)?|De[zc](?:ember)?)(?![\p{L}])\.?';
    /** The first day of "21. bis 23. Mai", of which only the second has its month. */
    private const string FIRST = '(?:(?<first>\d{1,2})\.?\s*(?:bis(?:\s+zum)?|und|[–\/-])\s*(?:\p{L}+,?\s+)?)?';
    private const string YEAR = '(?<year>(?:19|20)\d\d)';

    /** In this order, since a day looks like a time, and a phone number like either. */
    private const array PATTERNS = [
        [FactKind::Mail, '/[\w.+-]+@[\w-]+(?:\.[\w-]+)+/u'],
        [FactKind::Day, '/(?<!\d)(?<year>\d{4})-(?<month>\d\d)-(?<day>\d\d)(?!\d)/'],
        [FactKind::Day, '/(?<![\d.,])' . self::FIRST . '(?<day>\d{1,2})\.?(?:st|nd|rd|th)?\s*' . self::MONTH . '(?:,?\s*' . self::YEAR . ')?(?![\p{L}\d])/iu'],
        [FactKind::Day, '/(?<![\d.,])' . self::FIRST . '(?<day>\d{1,2})\.\s?(?<month>\d{1,2})\.(?:\s?(?<year>(?:19|20)\d\d|\d\d(?![\d.:]|\s*(?:Uhr|€|bis|–|-))))?(?!\d)/u'],
        [FactKind::Day, '/(?<![\p{L}])' . self::MONTH . '\s+(?<day>\d{1,2})(?:st|nd|rd|th)?(?:,?\s+' . self::YEAR . ')?(?!\.?\d)/iu'],
        [FactKind::Time, '/(?<=T|\b)(?<hour>\d{1,2}):(?<minute>\d\d)(?!\d)(?:\s*Uhr)?/u'],
        [FactKind::Time, '/(?<![\d,])(?<hour>\d{1,2})(?:\.(?<minute>\d\d))?(?=\s*(?:Uhr\s*)?(?:bis|[–-])\s*\d{1,2}(?:[.:]\d\d)?\s*Uhr)/u'],
        [FactKind::Time, '/(?<![\d,])(?<hour>\d{1,2})(?:\.(?<minute>\d\d))?\s*Uhr/u'],
        [FactKind::Price, '/(?<![\d,.])\d{1,3}(?:\.?\d{3})*(?:,(?:\d\d|-|–))?\s*(?:€|Euro\b|EUR\b)|€\s*\d+(?:[.,]\d\d)?/u'],
        [FactKind::Phone, '/(?<![\p{L}\d])(?:\+\s?\d{2}|0)[\d\s()\/.–-]{5,}\d/u'],
        [FactKind::Street, '/(?:\p{Lu}[\p{L}.]*[ -]){0,3}[\p{L}-]*(?:stra(?:ß|ss)e|str\.|weg|platz|allee|ring|damm|gasse|ufer|chaussee|deich|kamp|stieg|markt)\s+\d{1,3}(?:\s?[a-z](?!\p{L}))?/iu'],
    ];

    public function __construct(
        public FactKind $kind,
        public string $key,
        /** As it is written, or for a day and a time, as one writes it. */
        public string $said,
        /** Where it stands, in bytes. */
        public int $at,
        public int $length,
        /** The year of a day, null when only the day and the month are there. */
        public ?int $year = null,
    ) {}

    /**
     * @param 'text'|'value'|'name' $kind what PageText::lines() says the text is
     * @return list<self> in the order they stand
     */
    public static function in(string $text, string $kind = 'text'): array
    {
        if ($kind === 'name') {
            $name = self::person($text);

            return $name === null ? [] : [new self(FactKind::Name, $name, $name, (int) strpos($text, $name), strlen($name))];
        }
        $facts = [];
        foreach (self::PATTERNS as [$is, $pattern]) {
            preg_match_all($pattern, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);
            foreach ($matches as $match) {
                [$whole, $at] = $match[0];
                $parts = array_map(static fn (array $part): ?string => $part[0], $match);
                $of = match ($is) {
                    FactKind::Day => self::days($parts, $at, strlen((string) $whole)),
                    FactKind::Time => self::time($parts, $at, strlen((string) $whole)),
                    default => self::other($is, (string) $whole, $at),
                };
                array_push($facts, ...$of);
                // A match leaves a gap of its length, so that nothing in it counts as something else.
                $text = $of === [] ? $text : substr_replace($text, str_repeat("\x01", strlen((string) $whole)), $at, strlen((string) $whole));
            }
        }
        usort($facts, static fn (self $a, self $b): int => $a->at <=> $b->at);

        return self::withYears($facts, $text);
    }

    /** Whether both state the same. A day without its year may be any year's. */
    public function is(self $other): bool
    {
        return $this->kind === $other->kind && $this->key === $other->key && ($this->year === null || $other->year === null || $this->year === $other->year);
    }

    /** Whether a look at $text can find it there at all, which spares most texts the whole reading. */
    public function mayBeIn(string $text): bool
    {
        return match ($this->kind) {
            FactKind::Day => str_contains($text, (string) (int) substr($this->key, 3)),
            FactKind::Time => str_contains($text, (string) (int) $this->key),
            FactKind::Name => str_contains($text, $this->key),
            FactKind::Mail => str_contains(mb_strtolower($text, 'UTF-8'), $this->key),
            FactKind::Phone => str_contains((string) preg_replace('/\D/', '', $text), $this->key),
            FactKind::Price => str_contains((string) preg_replace('/\D/', '', $text), (string) (int) $this->key),
            FactKind::Street => preg_match('/\d+/', $this->key, $number) === 1 && str_contains($text, $number[0]),
        };
    }

    /** The day as Schema\Date writes it, or null when it lacks the year. */
    public function date(): ?string
    {
        return $this->year === null ? null : "$this->year-$this->key";
    }

    /** Who a text names, without the form of address and the titles. */
    private static function person(string $text): ?string
    {
        $name = trim((string) preg_replace('/^(?:(?:Frau|Herrn?|Dr\.|Prof\.|med\.|phil\.|rer\.|nat\.)\s*)+/u', '', trim($text)));

        // One word alone may be any noun.
        return preg_match('/\p{L}\S*\s+\S*\p{L}/u', $name) === 1 ? $name : null;
    }

    /**
     * @param array<?string> $match
     * @return list<self>
     */
    private static function days(array $match, int $at, int $length): array
    {
        $named = mb_strtolower(mb_substr((string) $match['month'], 0, 3, 'UTF-8'), 'UTF-8');
        $month = self::MONTHS[$named] ?? (int) $match['month'];
        $year = ($match['year'] ?? null) === null ? null : (int) $match['year'];
        $year = $year !== null && $year < 100 ? 2000 + $year : $year;
        $days = [];
        foreach ([$match['first'] ?? null, $match['day']] as $day) {
            if ($day !== null && $month >= 1 && $month <= 12 && (int) $day >= 1 && (int) $day <= 31) {
                $days[] = new self(FactKind::Day, sprintf('%02d-%02d', $month, (int) $day), (int) $day . '. ' . self::NAMES[$month] . ($year === null ? '' : " $year"), $at, $length, $year);
            }
        }

        return $days;
    }

    /**
     * @param array<?string> $match
     * @return list<self>
     */
    private static function time(array $match, int $at, int $length): array
    {
        [$hour, $minute] = [(int) $match['hour'], (int) ($match['minute'] ?? 0)];

        return $hour > 24 || $minute > 59 ? [] : [new self(FactKind::Time, sprintf('%02d:%02d', $hour, $minute), $minute === 0 ? "$hour Uhr" : sprintf('%d:%02d Uhr', $hour, $minute), $at, $length)];
    }

    /** @return list<self> */
    private static function other(FactKind $kind, string $text, int $at): array
    {
        $key = match ($kind) {
            FactKind::Phone => ltrim((string) preg_replace('/\D/', '', (string) preg_replace('/^(?:\+|00)\s?49|\(0\)/', '', $text)), '0'),
            FactKind::Price => number_format((float) str_replace(['.', ','], ['', '.'], (string) preg_replace('/[^\d,.]|(?<=\d)\.(?=\d\d\b(?!\d))/', '', $text)), 2, '.', ''),
            FactKind::Mail => mb_strtolower($text, 'UTF-8'),
            default => str_replace(['strasse', 'str.', ' '], ['str', 'str', ''], Tokens::fold(mb_strtolower($text, 'UTF-8'))),
        };

        return $kind === FactKind::Phone && strlen($key) < 6 ? [] : [new self($kind, $key, trim($text), $at, strlen($text))];
    }

    /**
     * "28. Januar bis 4. Februar 2027" says the year once.
     *
     * @param list<self> $facts
     * @return list<self>
     */
    private static function withYears(array $facts, string $text): array
    {
        $dated = [];
        $next = null;
        foreach (array_reverse($facts) as $fact) {
            $gap = $next === null ? '' : substr($text, $fact->at + $fact->length, max(0, $next->at - $fact->at - $fact->length));
            if ($fact->kind === FactKind::Day && $fact->year === null && $next?->kind === FactKind::Day && $next->year !== null && strlen($gap) <= 30 && preg_match('/^\s*(?:bis|und|oder|,|[–\/-])/u', $gap) === 1) {
                $fact = new self($fact->kind, $fact->key, "$fact->said $next->year", $fact->at, $fact->length, $next->year);
            }
            $dated[] = $next = $fact;
        }

        return array_reverse($dated);
    }
}
