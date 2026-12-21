<?php

declare(strict_types=1);

namespace Leporello\Users;

use Leporello\SiteFiles;

/**
 * Failed logins, counted per account and per client address in `storage/throttle/`, one file per
 * counter named by the SHA-256 of what it counts. Five failures within 15 minutes on either counter
 * refuse further logins until the oldest of them is 15 minutes old. Requests for a reset link count
 * the same way on counters of their own, so asking for links never locks anyone out of logging in.
 */
final readonly class Throttle
{
    public const int FAILURES = 5;
    public const int WINDOW_SECONDS = 15 * 60;

    /** @param string $kind '' for logins, whose counters predate the others */
    private function __construct(
        private string $folder,
        private string $kind,
    ) {}

    public static function of(SiteFiles $site): self
    {
        return new self($site->storage('throttle'), '');
    }

    /** Every request for a reset link counts, as a failure does, whether or not an account has the address. */
    public static function resets(SiteFiles $site): self
    {
        return new self($site->storage('throttle'), 'reset-');
    }

    /**
     * Wrong second-factor codes count on counters of their own, keyed by the account's ID. A right
     * password never clears them, so knowing it buys no more guesses at the code.
     */
    public static function secondFactors(SiteFiles $site): self
    {
        return new self($site->storage('throttle'), 'factor-');
    }

    /**
     * Runs $attempt unless a counter is full. A null result is a failure and counts on both
     * counters; a success clears the account's counter. Both counters stay locked while $attempt
     * runs, so parallel guesses cannot slip past the limit.
     *
     * @template T of object
     * @param string $account the normalized address, whether or not an account has it
     * @param string $address the client's IP address
     * @param \Closure(): ?T $attempt
     * @return ?T
     * @throws TooManyFailures
     */
    public function attempt(string $account, string $address, \Closure $attempt): ?object
    {
        $counters = [
            'account' => "$this->folder/" . hash('sha256', "{$this->kind}account:$account") . '.json',
            'address' => "$this->folder/" . hash('sha256', "{$this->kind}address:" . self::addressKey($address)) . '.json',
        ];
        // A fixed lock order, so two attempts never wait on each other.
        ksort($counters);
        $handles = [];
        try {
            foreach ($counters as $kind => $file) {
                $handle = fopen($file, 'c+');
                if ($handle === false || !flock($handle, LOCK_EX)) {
                    throw new \RuntimeException('Could not lock a throttle counter.');
                }
                $handles[$kind] = $handle;
            }
            $now = time();
            $failures = array_map(static fn ($handle): array => self::recent($handle, $now), $handles);
            $wait = 0;
            foreach ($failures as $times) {
                if (count($times) >= self::FAILURES) {
                    $wait = max($wait, $times[count($times) - self::FAILURES] + self::WINDOW_SECONDS - $now);
                }
            }
            if ($wait > 0) {
                throw new TooManyFailures($wait);
            }

            $result = $attempt();
            if ($result === null) {
                foreach ($handles as $kind => $handle) {
                    self::write($handle, array_slice([...$failures[$kind], $now], -self::FAILURES));
                }
            } else {
                self::write($handles['account'], []);
            }

            return $result;
        } finally {
            foreach ($handles as $handle) {
                flock($handle, LOCK_UN);
                fclose($handle);
            }
        }
    }

    /** IPv6 clients usually hold a whole /64, so they count as one. */
    private static function addressKey(string $address): string
    {
        $packed = @inet_pton($address);
        if ($packed === false) {
            return $address;
        }

        return strlen($packed) === 16 ? bin2hex(substr($packed, 0, 8)) . '::/64' : $address;
    }

    /**
     * @param resource $handle
     * @return list<int> the failure times within the window, oldest first
     */
    private static function recent($handle, int $now): array
    {
        rewind($handle);
        $times = json_decode((string) stream_get_contents($handle), true);

        return array_values(array_filter(
            is_array($times) ? $times : [],
            static fn (mixed $time): bool => is_int($time) && $time > $now - self::WINDOW_SECONDS,
        ));
    }

    /**
     * Rewrites the counter in place: a rename would leave the lock on the old file.
     *
     * @param resource $handle
     * @param list<int> $times
     */
    private static function write($handle, array $times): void
    {
        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, (string) json_encode($times));
        fflush($handle);
    }
}
