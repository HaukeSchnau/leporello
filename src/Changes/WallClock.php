<?php

declare(strict_types=1);

namespace Leporello\Changes;

/**
 * The Site's wall clock, on which a person schedules a change: `2027-12-20T00:00`, without an offset.
 * What is stored is the instant in UTC. A time that the clocks skip in spring has no instant, and one
 * that they repeat in autumn means its first occurrence.
 */
final readonly class WallClock
{
    private const string FORMAT = 'Y-m-d\TH:i';

    public function __construct(private \DateTimeZone $zone) {}

    /** Whether $time is written as a date and time of the calendar, whatever the clocks do then. */
    public static function reads(mixed $time): bool
    {
        if (!is_string($time) || preg_match('/\A\d{4}-\d\d-\d\dT\d\d:\d\d\z/', $time) !== 1) {
            return false;
        }

        // DateTime rolls 2027-02-30 over to March; a real time reads back as it was written.
        $read = date_create_immutable($time, new \DateTimeZone('UTC'));

        return $read !== false && $read->format(self::FORMAT) === $time;
    }

    /** The Unix time at which the Site's clocks first show $time, or null when they skip it. */
    public function instant(string $time): ?int
    {
        $asUtc = (new \DateTimeImmutable($time, new \DateTimeZone('UTC')))->getTimestamp();
        // Around a change of the clocks, the offset before it gives the earlier of two instants.
        foreach ([-86400, 86400] as $aside) {
            $instant = $asUtc - $this->zone->getOffset(new \DateTimeImmutable('@' . ($asUtc + $aside)));
            if ($this->at($instant)->format(self::FORMAT) === $time) {
                return $instant;
            }
        }

        return null;
    }

    /** The stored instant $utc as the Site's clocks show it. */
    public function show(string $utc, string $format = self::FORMAT): string
    {
        return (new \DateTimeImmutable($utc))->setTimezone($this->zone)->format($format);
    }

    private function at(int $instant): \DateTimeImmutable
    {
        return (new \DateTimeImmutable("@$instant"))->setTimezone($this->zone);
    }
}
