<?php

declare(strict_types=1);

namespace Leporello\Render;

use Leporello\ContentError;

/**
 * Leporello's date helpers, the only way a template reads the clock. A render reads it once, so
 * every part of a Page sees the same instant. `check` flags templates that read it any other way.
 *
 * Every comparison with a moment still ahead records that moment as a boundary: the Page renders
 * differently from then on. The HTML cache wakes the Site at the earliest one.
 */
final class Dates
{
    private ?int $nextBoundary = null;

    /** @param \DateTimeZone $zone the Site's zone, whose wall clock templates write */
    public function __construct(
        private readonly \DateTimeImmutable $now,
        private readonly \DateTimeZone $zone,
    ) {}

    /** The instant of this render, in UTC. */
    public function now(): \DateTimeImmutable
    {
        return $this->now;
    }

    /**
     * Whether $moment has come: a date as `YYYY-MM-DD`, which starts at midnight, or a date and
     * time as `YYYY-MM-DDTHH:MM`, both on the Site's wall clock. `YYYY-MM-DDT24:00` is the end of
     * that day, as in ISO 8601, so a date range ends with its last day: `"{$bis}T24:00"`.
     */
    public function hasPassed(string $moment): bool
    {
        $instant = $this->instant($moment);
        if ($instant <= $this->now->getTimestamp()) {
            return true;
        }
        $this->nextBoundary = min($this->nextBoundary ?? $instant, $instant);

        return false;
    }

    /** The earliest moment ahead that a comparison so far depended on, as a Unix time. */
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
