<?php

declare(strict_types=1);

namespace Leporello\Render;

/**
 * A date Field's value in a template: a day, with a time of day when the Field has one, on the Site's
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

        return $this->tags?->mark($this->field, $text) ?? $text;
    }

    /**
     * The value as stored, `YYYY-MM-DD` or `YYYY-MM-DDTHH:MM`, for `<time datetime>` and for sorting:
     * values of one Field compare as text in the order they come. An empty value is ''.
     */
    public function raw(): string
    {
        return $this->value ?? '';
    }

    /** The day alone, `YYYY-MM-DD`. An empty value is ''. */
    public function day(): string
    {
        return substr($this->raw(), 0, 10);
    }
}
