<?php

declare(strict_types=1);

namespace Leporello\Render;

/**
 * A date Field's value in a template: a day, with a time of day when it has one, on the Site's
 * wall clock. Printing it writes it out in the language being rendered, `13. März 2027, 10:00 Uhr` or
 * `13 March 2027, 10:00`, and it knows which Field it came from. An empty value is ''. The date
 * helpers take it as it is: `$dates->hasPassed($page->start)`.
 */
final readonly class Date implements \Stringable
{
    /** A value as `page.json` holds it: `YYYY-MM-DD` or `YYYY-MM-DDTHH:MM`. */
    public const string STORED = '/\A\d{4}-(?:0[1-9]|1[0-2])-\d\d(?:T\d\d:\d\d)?\z/';

    private const array MONTHS = [
        'de' => ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'],
        'en' => ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'],
    ];

    private const array DAYS = [
        'de' => ['Sonntag', 'Montag', 'Dienstag', 'Mittwoch', 'Donnerstag', 'Freitag', 'Samstag'],
        'en' => ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'],
    ];

    /** @param string $lang the language it prints in: German, or English for any other */
    public function __construct(
        public string $page,
        public string $field,
        private ?string $value,
        private string $lang,
        private ?FieldTags $tags = null,
    ) {}

    public function __toString(): string
    {
        if ($this->value === null) {
            return '';
        }
        [$year, $month, $day] = array_map(intval(...), explode('-', $this->day()));
        $time = substr($this->value, 11);

        $text = $this->lang === 'de'
            ? "$day. " . self::MONTHS['de'][$month - 1] . " $year" . ($time === '' ? '' : ", $time Uhr")
            : "$day " . self::MONTHS['en'][$month - 1] . " $year" . ($time === '' ? '' : ", $time");

        $this->tags?->note($this->field, $text);

        return $this->tags?->mark($this->field, $text) ?? $text;
    }

    /**
     * The value as stored, `YYYY-MM-DD` or `YYYY-MM-DDTHH:MM`, for `<time datetime>` and for sorting:
     * values of one Field compare as text in the order they come, a day before the times of that day. An empty value is ''.
     */
    public function raw(): string
    {
        return $this->value ?? '';
    }

    public function isEmpty(): bool
    {
        return $this->value === null;
    }

    /** Whether it has a time of day. A day without one is meant as a whole, such as an event that lasts all day. */
    public function hasTime(): bool
    {
        return $this->raw() !== $this->day();
    }

    /**
     * The date in a format of PHP's `date()`, with the names of days and months in the language it
     * prints in: `format('D, d.m.')` is `So, 14.02.`. An empty value is ''.
     */
    public function format(string $format): Text
    {
        if ($this->value === null) {
            return new Text($this->page, $this->field, null);
        }
        $at = new \DateTimeImmutable($this->value, new \DateTimeZone('UTC'));
        $lang = $this->lang === 'de' ? 'de' : 'en';
        $month = self::MONTHS[$lang][(int) $at->format('n') - 1];
        $day = self::DAYS[$lang][(int) $at->format('w')];
        $names = ['F' => $month, 'M' => mb_substr($month, 0, 3), 'l' => $day, 'D' => substr($day, 0, $lang === 'de' ? 2 : 3)];
        $text = preg_replace_callback('/\\\\.|[^\\\\]/su', static fn (array $sign): string => $names[$sign[0]] ?? $at->format($sign[0]), $format);

        return new Text($this->page, $this->field, $text, $this->tags);
    }

    /** The day alone, `YYYY-MM-DD`. An empty value is ''. */
    public function day(): string
    {
        return substr($this->raw(), 0, 10);
    }
}
