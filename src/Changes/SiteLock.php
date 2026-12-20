<?php

declare(strict_types=1);

namespace Leporello\Changes;

/** The one `flock` per Site. Every write to `page.json`, the log and an existing pending file holds it. */
final class SiteLock
{
    /**
     * @template T
     * @param string $changes the Site's `content/.changes/` folder
     * @param \Closure(): T $work
     * @return T
     */
    public static function hold(string $changes, \Closure $work): mixed
    {
        $lock = fopen("$changes/lock", 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new \RuntimeException('Could not take the Site lock.');
        }
        try {
            return $work();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
