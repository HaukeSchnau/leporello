<?php

declare(strict_types=1);

namespace Leporello\Render;

use Leporello\ContentError;

/**
 * Leporello's date helpers, the only way a template reads the clock. A render reads it once, so
 * every part of a Page sees the same instant. `check` flags templates that read it any other way.
 *
 * Every helper records the moment ahead from which it would answer differently as a boundary: the
 * Page renders differently from then on. The HTML cache wakes the Site at the earliest one.
 */
final class Dates
{
    private ?int $nextBoundary = null;
    private bool $read = false;

    /** @param \DateTimeZone $zone the Site's zone, whose wall clock templates write */
    public function __construct(
        private readonly \DateTimeImmutable $now,
        private readonly \DateTimeZone $zone,
    ) {}

    /**
     * The moment of this render on the Site's wall clock. Its day is right as long as the Page is
     * cached, since the next midnight is a boundary; its time of day is only when the Page rendered.
     * For the year alone, year() re-renders the Page once a year instead of once a day.
     */
    public function now(): \DateTimeImmutable
    {
        $now = $this->now->setTimezone($this->zone);
        $this->isAhead($now->modify('tomorrow')->getTimestamp());

        return $now;
    }

    /** The current year on the Site's wall clock, as in "© 2027". The next New Year is a boundary. */
    public function year(): int
    {
        $year = (int) $this->now->setTimezone($this->zone)->format('Y');
        $this->isAhead($this->instant(sprintf('%04d-01-01', $year + 1)));

        return $year;
    }

    /**
     * Whether $moment has come: a date Field's value, or a date as `YYYY-MM-DD`, which starts at
     * midnight, or a date and time as `YYYY-MM-DDTHH:MM`, on the Site's wall clock. `YYYY-MM-DDT24:00`
     * is the end of that day, as in ISO 8601, so a date range ends with its last day: `"{$bis}T24:00"`.
     * An empty date Field never passes.
     */
    public function hasPassed(string|Date $moment): bool
    {
        if ($moment instanceof Date) {
            return $moment->raw() !== '' && $this->hasPassed($moment->raw());
        }

        return !$this->isAhead($this->instant($moment));
    }

    /**
     * Whether the whole day of $date is over, whatever time of day it has: from the next midnight on.
     * An event stays in a list through its last day this way. An empty date Field never passes.
     */
    public function dayHasPassed(Date $date): bool
    {
        return $this->hasPassed($date->raw() === '' ? $date : "{$date->day()}T24:00");
    }

    /**
     * The moment a date names on the Site's clock, to write it for a program in PHP's formats:
     * `$dates->at($page->datum)->format(DATE_RSS)`. A day is its midnight.
     */
    public function at(string|Date $moment): \DateTimeImmutable
    {
        return (new \DateTimeImmutable('@' . $this->instant($moment instanceof Date ? $moment->raw() : $moment)))->setTimezone($this->zone);
    }

    /**
     * When this render happened, for a time stamp that says so, such as a Feed's `lastBuildDate`. It is no
     * boundary, so never compare a date with it: the Page would not change when that date passes.
     */
    public function rendered(): \DateTimeImmutable
    {
        $this->read = true;

        return $this->now->setTimezone($this->zone);
    }

    /** Whether the template read the clock, so what it printed belongs to this moment. */
    public function wereRead(): bool
    {
        return $this->read;
    }

    /** Whether $instant is still to come, which makes it a boundary. */
    private function isAhead(int $instant): bool
    {
        $this->read = true;
        if ($instant <= $this->now->getTimestamp()) {
            return false;
        }
        $this->nextBoundary = min($this->nextBoundary ?? $instant, $instant);

        return true;
    }

    /** The earliest moment ahead that anything read so far depended on, as a Unix time. */
    public function nextBoundary(): ?int
    {
        return $this->nextBoundary;
    }

    private function instant(string $moment): int
    {
        if (str_ends_with($moment, 'T24:00')) {
            $start = (new \DateTimeImmutable('@' . $this->instant(substr($moment, 0, -6))))->setTimezone($this->zone);

            return $start->modify('+1 day')->getTimestamp();
        }
        foreach (['!Y-m-d', '!Y-m-d\TH:i'] as $format) {
            // Checked in UTC, which has no gap: 02:30 on the spring change day exists as a moment,
            // and in the Site's zone it becomes 03:30.
            $utc = \DateTimeImmutable::createFromFormat($format, $moment, new \DateTimeZone('UTC'));
            $parsed = \DateTimeImmutable::createFromFormat($format, $moment, $this->zone);
            if ($utc !== false && $parsed !== false && $utc->format(substr($format, 1)) === $moment) {
                return $parsed->getTimestamp();
            }
        }
        throw new ContentError("The date helpers take a date as YYYY-MM-DD or YYYY-MM-DDTHH:MM, got $moment.");
    }
}
