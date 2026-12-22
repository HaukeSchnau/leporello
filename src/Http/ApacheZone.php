<?php

declare(strict_types=1);

namespace Leporello\Http;

/**
 * The zone of Apache's local time, which `%{TIME}` gives, so the wake-up is written on Apache's
 * wall clock. PHP learns it from Htaccess::TIME_VARIABLE on every request Apache hands over, and HtmlCache keeps
 * it for the CLI and Exports, which have no Apache in front of them. UTC until learned.
 */
final readonly class ApacheZone
{
    /** Zones differ from UTC by whole quarter hours, and rounding absorbs the second between Apache's clock read and PHP's. */
    private const int ROUNDING = 15 * 60;

    /** @param int|null $unmatchedOffset Apache's offset from UTC in seconds, when neither the Site's zone nor UTC had it */
    private function __construct(public \DateTimeZone $zone, private ?int $unmatchedOffset = null) {}

    /**
     * What Apache's `%{TIME}` says about its zone at $now: the Site's zone or UTC, whichever has
     * that offset now. When neither has it, the zone stays as it was, and the offset is kept for
     * the panel's warning.
     *
     * @return self|null null when $apacheTime is not a `%{TIME}` value
     */
    public function learn(string $apacheTime, int $now, \DateTimeZone $siteZone): ?self
    {
        $utc = new \DateTimeZone('UTC');
        $wallClock = \DateTimeImmutable::createFromFormat('!YmdHis', $apacheTime, $utc);
        if (preg_match('/\A\d{14}\z/', $apacheTime) !== 1 || $wallClock === false) {
            return null;
        }
        $offset = (int) round(($wallClock->getTimestamp() - $now) / self::ROUNDING) * self::ROUNDING;
        $at = new \DateTimeImmutable("@$now");
        foreach ([$siteZone, $utc] as $zone) {
            if ($zone->getOffset($at) === $offset) {
                return new self($zone);
            }
        }

        return new self($this->zone, $offset);
    }

    /** The zone a file holds, or UTC for a missing or unreadable one. */
    public static function fromFile(string|false $json): self
    {
        $decoded = is_string($json) ? json_decode($json, true) : null;
        $offset = is_array($decoded) && is_int($decoded['unmatchedOffset'] ?? null) ? $decoded['unmatchedOffset'] : null;
        try {
            return new self(new \DateTimeZone(is_array($decoded) && is_string($decoded['zone'] ?? null) ? $decoded['zone'] : 'UTC'), $offset);
        } catch (\Exception) {
            return new self(new \DateTimeZone('UTC'));
        }
    }

    public function toFile(): string
    {
        return json_encode(['zone' => $this->zone->getName(), 'unmatchedOffset' => $this->unmatchedOffset], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
    }

    /**
     * The panel's warning when Apache's zone matched neither the Site's zone nor UTC, so the
     * wake-up may come early or late.
     *
     * @return array{code: 'apacheZone', message: string, offset: string, siteZone: string}|null
     */
    public function warning(\DateTimeZone $siteZone): ?array
    {
        if ($this->unmatchedOffset === null) {
            return null;
        }
        $minutes = intdiv(abs($this->unmatchedOffset), 60);
        $offset = sprintf('%s%02d:%02d', $this->unmatchedOffset < 0 ? '-' : '+', intdiv($minutes, 60), $minutes % 60);
        $site = $siteZone->getName();

        return [
            'code' => 'apacheZone',
            'message' => "Der Webserver läuft auf UTC$offset. Das passt weder zur Zeitzone der Website ($site) noch zu UTC, deshalb können geplante Änderungen zu früh oder zu spät live gehen.",
            'offset' => $offset,
            'siteZone' => $site,
        ];
    }
}
