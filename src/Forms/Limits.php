<?php

declare(strict_types=1);

namespace Leporello\Forms;

use Leporello\TestHooks;
use Leporello\Users\Throttle;

/**
 * How many form posts the Site takes: 5 a minute from one client address, whatever they hold, and
 * 100 stored submissions a day for the whole Site, so a flood neither fills `storage/` nor the
 * client's inbox. Both counters live in one file, `storage/forms/.limits.json`, which holds only
 * the times of the last day and hashes of the addresses of the last minute.
 *
 * @phpstan-type Counts array{addresses: array<string, list<int>>, received: list<int>}
 */
final readonly class Limits
{
    public const int PER_ADDRESS = 5;
    public const int ADDRESS_WINDOW = 60;
    public const int PER_DAY = 100;
    private const int DAY = 86400;

    public function __construct(private string $file) {}

    /** Counts a post from $address, and says whether it is within the limit. */
    public function attempt(string $address): bool
    {
        $key = hash('sha256', Throttle::addressKey($address));

        return $this->counted(static function (array $counts, int $now) use ($key): ?array {
            $times = $counts['addresses'][$key] ?? [];
            if (count($times) >= self::PER_ADDRESS) {
                return null;
            }
            $counts['addresses'][$key] = [...$times, $now];

            return $counts;
        });
    }

    /** Counts a submission the Site is about to store, and says whether the day has room for it. */
    public function receive(): bool
    {
        return $this->counted(static function (array $counts, int $now): ?array {
            if (count($counts['received']) >= self::PER_DAY) {
                return null;
            }
            $counts['received'][] = $now;

            return $counts;
        });
    }

    /**
     * Runs $count on the counters, the times out of their window dropped, under an exclusive lock, so
     * parallel posts cannot pass a limit.
     *
     * @param \Closure(Counts, int): ?Counts $count the counters with the post counted, or null when a limit is reached
     */
    private function counted(\Closure $count): bool
    {
        $handle = fopen($this->file, 'c+');
        if ($handle === false || !flock($handle, LOCK_EX)) {
            throw new \RuntimeException('Could not lock the form limits.');
        }
        try {
            $now = TestHooks::time();
            $stored = json_decode((string) stream_get_contents($handle), true);
            $stored = is_array($stored) ? $stored : [];
            $counts = ['addresses' => [], 'received' => self::since($stored['received'] ?? null, $now - self::DAY)];
            foreach (is_array($stored['addresses'] ?? null) ? $stored['addresses'] : [] as $key => $times) {
                $recent = self::since($times, $now - self::ADDRESS_WINDOW);
                if ($recent !== []) {
                    $counts['addresses'][(string) $key] = $recent;
                }
            }
            $counted = $count($counts, $now);
            // Rewritten in place: a rename would leave the lock on the old file.
            ftruncate($handle, 0);
            rewind($handle);
            $counts = $counted ?? $counts;
            fwrite($handle, (string) json_encode(['addresses' => (object) $counts['addresses'], 'received' => $counts['received']]));
            fflush($handle);

            return $counted !== null;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /** @return list<int> the times in $times after $after */
    private static function since(mixed $times, int $after): array
    {
        return array_values(array_filter(is_array($times) ? $times : [], static fn (mixed $time): bool => is_int($time) && $time > $after));
    }
}
