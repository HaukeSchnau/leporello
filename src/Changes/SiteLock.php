<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\Doctor;
use Leporello\SiteFiles;
use Leporello\TestHooks;

/**
 * The one lock per Site, and a second one for who builds the search index (SearchIndex). Every write to `page.json`, the Change log and an existing pending file
 * happens while it is held. Readers never take it, and neither does creating a fresh pending file.
 *
 * `flock` on `.changes/lock` is the default. Where `flock` does not exclude, the `mkdir` lock
 * holds `.changes/lock.d` instead. A holder that dies leaves that folder behind, so it carries a
 * lease: after `$lease` seconds, the next writer steals it. The lease must outlast the slowest Publish.
 * File times have whole seconds, so a lease runs between `$lease` and `$lease + 1` seconds.
 */
final readonly class SiteLock
{
    public const int DEFAULT_LEASE = 30;

    private function __construct(
        private string $folder,
        private bool $directory,
        private int $lease,
        private string $points = '',
    ) {}

    /**
     * A lock of its own, in the Site's mode, for the one who builds the search index. Whoever wants both takes
     * the Site lock first. Its lease is that of the Site lock.
     */
    public static function forSearch(SiteFiles $site): self
    {
        $folder = $site->storage('search');
        is_dir("$folder/tmp") || @mkdir("$folder/tmp");

        return new self($folder, Doctor::lockMode($site) !== 'flock', self::lease(), 'search-');
    }

    /**
     * The Site's lock in the mode the doctor check chose: `mkdir` where `flock` does not exclude,
     * with the lease in seconds from `LEPORELLO_LOCK_LEASE`.
     */
    public static function of(SiteFiles $site): self
    {
        $changes = "$site->content/.changes";
        if (Doctor::lockMode($site) === 'flock') {
            return self::flock($changes);
        }

        return self::mkdir($changes, self::lease());
    }

    private static function lease(): int
    {
        $lease = getenv('LEPORELLO_LOCK_LEASE');
        if ($lease !== false && !ctype_digit($lease)) {
            throw new \UnexpectedValueException("LEPORELLO_LOCK_LEASE must be a whole number of seconds, not $lease.");
        }

        return $lease === false ? self::DEFAULT_LEASE : (int) $lease;
    }

    public static function flock(string $changes): self
    {
        return new self($changes, false, self::DEFAULT_LEASE);
    }

    public static function mkdir(string $changes, int $lease = self::DEFAULT_LEASE): self
    {
        return new self($changes, true, $lease);
    }

    /**
     * @template T
     * @param callable(): T $work
     * @param ?\Closure(): void $meanwhile runs again and again while a lock with a lease is waited for, and once it is taken
     * @return T
     */
    public function hold(callable $work, ?\Closure $meanwhile = null): mixed
    {
        $held = $this->directory ? $this->holdDirectory($work, true, $meanwhile) : $this->holdFlock($work, true);

        return $held === null ? throw new \LogicException('A lock that waits always runs its work.') : $held[0];
    }

    /** Starts the lease anew, for the holder who has to wait for something else. */
    public function renew(): void
    {
        foreach ($this->directory ? glob("$this->folder/lock.d/*") ?: [] : [] as $token) {
            @touch($token);
        }
    }

    /**
     * Runs $work under the lock if no one holds it now, and nothing otherwise.
     *
     * @template T
     * @param callable(): T $work
     * @return ?array{T} what $work returned, or null when the lock was taken
     */
    public function holdIfFree(callable $work): ?array
    {
        return $this->directory ? $this->holdDirectory($work, false) : $this->holdFlock($work, false);
    }

    /**
     * @template T
     * @param callable(): T $work
     * @return ?array{T}
     */
    private function holdFlock(callable $work, bool $wait): ?array
    {
        $lock = fopen("$this->folder/lock", 'c');
        if ($lock === false) {
            throw new \RuntimeException('Could not take the Site lock.');
        }
        if (!flock($lock, $wait ? LOCK_EX : LOCK_EX | LOCK_NB)) {
            fclose($lock);

            return $wait ? throw new \RuntimeException('Could not take the Site lock.') : null;
        }
        try {
            TestHooks::crashPoint("{$this->points}locked");
            $result = $work();
            TestHooks::crashPoint("{$this->points}unlocking");

            return [$result];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * The holder is the one whose claim folder took the name `lock.d`. A claim carries one file
     * named by its token, so a steal deletes exactly the claim it judged expired and never a fresh
     * one. A rename onto an empty `lock.d`, which a steal or a release leaves, replaces it.
     *
     * @template T
     * @param callable(): T $work
     * @param ?\Closure(): void $meanwhile
     * @return ?array{T}
     */
    private function holdDirectory(callable $work, bool $wait, ?\Closure $meanwhile = null): ?array
    {
        $lock = "$this->folder/lock.d";
        $token = bin2hex(random_bytes(8));
        $claim = "$this->folder/tmp/lock-$token";
        if (!mkdir($claim)) {
            throw new \RuntimeException("Could not create the lock claim $claim.");
        }
        while (true) {
            $meanwhile?->__invoke();
            // The lease runs from the moment the claim lands, not from when this writer started waiting.
            touch("$claim/$token");
            if (@rename($claim, $lock)) {
                break;
            }
            $this->stealExpired($lock);
            if (!$wait) {
                if (@rename($claim, $lock)) {
                    break;
                }
                @unlink("$claim/$token");
                @rmdir($claim);

                return null;
            }
            usleep(random_int(1_000, 10_000));
        }
        try {
            $meanwhile?->__invoke();
            TestHooks::crashPoint("{$this->points}locked");
            $result = $work();
            TestHooks::crashPoint("{$this->points}unlocking");

            return [$result];
        } finally {
            if (!@unlink("$lock/$token")) {
                throw new \RuntimeException("The Site lock was stolen: this Publish took longer than the {$this->lease} s lease.");
            }
            @rmdir($lock);
        }
    }

    private function stealExpired(string $lock): void
    {
        foreach (@scandir($lock) ?: [] as $token) {
            $path = "$lock/$token";
            clearstatcache(true, $path);
            $mtime = @filemtime($path);
            if ($token !== '.' && $token !== '..' && $mtime !== false && time() - $mtime > $this->lease) {
                @unlink($path);
            }
        }
    }
}
