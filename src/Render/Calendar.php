<?php

declare(strict_types=1);

namespace Leporello\Render;

/**
 * An iCalendar file (RFC 5545) for a Feed such as `site/templates/termine.ics.php`, which programs subscribe
 * to. It escapes and folds what it is given, and names each event by its Page's ID, so an event that moves
 * or changes its title stays the same one in a subscriber's calendar:
 *
 *     $kalender = new Calendar($page->title, $dates);
 *     foreach ($pages->of(\Site\TerminPage::class) as $termin) {
 *         $kalender->event($termin, $termin->start, $termin->ende, ['DESCRIPTION' => $termin->kurztext]);
 *     }
 *     echo $kalender;
 */
final class Calendar implements \Stringable
{
    /** @var list<string> */
    private array $lines;

    public function __construct(string|Text $name, private readonly Dates $dates)
    {
        $this->lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Leporello//Leporello//EN', 'X-WR-CALNAME:' . self::text($name)];
    }

    /**
     * Adds the event a Page is about, with its title and URL. Without a time, $start and $end are whole
     * days, and the event lasts through the day of $end. An $end that is not after $start is left out, and
     * so is an event without a $start.
     *
     * @param array<string, string|Text> $texts more text properties by name, such as DESCRIPTION and LOCATION; an empty one is left out
     */
    public function event(PageView $page, Date $start, ?Date $end = null, array $texts = []): void
    {
        if ($start->isEmpty()) {
            return;
        }
        $allDay = $start->raw() === $start->day();
        $ends = $end === null || $end->isEmpty() ? null : $this->dates->at($end->raw() === $end->day() || $allDay ? "{$end->day()}T24:00" : $end);
        $url = $page->url()->absolute();
        array_push(
            $this->lines,
            'BEGIN:VEVENT',
            "UID:$url->page",
            // An iCalendar without METHOD says here when its data was made.
            'DTSTAMP:' . self::utc($this->dates->rendered()),
            'DTSTART' . self::moment($this->dates->at($start), $allDay),
        );
        if ($ends !== null && $ends > $this->dates->at($start)) {
            $this->lines[] = 'DTEND' . self::moment($ends, $allDay);
        }
        foreach (['SUMMARY' => $page->title()] + $texts as $name => $value) {
            $text = self::text($value);
            if ($text !== '') {
                $this->lines[] = "$name:$text";
            }
        }
        if (!$url->isEmpty()) {
            $this->lines[] = "URL:{$url->raw()}";
        }
        $this->lines[] = 'END:VEVENT';
    }

    public function __toString(): string
    {
        return implode('', array_map(self::folded(...), [...$this->lines, 'END:VCALENDAR']));
    }

    /** In UTC, so the file needs no description of the Site's zone. A whole day has no zone. */
    private static function moment(\DateTimeImmutable $at, bool $allDay): string
    {
        return $allDay ? ';VALUE=DATE:' . $at->format('Ymd') : ':' . self::utc($at);
    }

    private static function utc(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THis\Z');
    }

    /** A value as iCalendar's TEXT, which holds no control characters. */
    private static function text(string|Text $value): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $value instanceof Text ? $value->raw() : $value);

        return str_replace(['\\', ';', ',', "\n"], ['\\\\', '\;', '\,', '\n'], (string) preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', '', $text));
    }

    /** The line cut into lines of at most 75 bytes, never inside a character. Each one after the first starts with a space. */
    private static function folded(string $line): string
    {
        $folded = '';
        for ($room = 75; strlen($line) > $room; $room = 74) {
            $cut = mb_strcut($line, 0, $room, 'UTF-8');
            $folded .= "$cut\r\n ";
            $line = substr($line, strlen($cut));
        }

        return "$folded$line\r\n";
    }
}
