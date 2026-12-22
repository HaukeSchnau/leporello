<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Assert;

/**
 * A webspace on a faked clock. The clock is libfaketime's, frozen at whatever clockAt() writes into
 * the clock file, so the web server, PHP-FPM and the `leporello` CLI all see the same second. Needs
 * FpmWebspace.
 *
 * `LEPORELLO_TEST_FAKETIME` names libfaketime's `libfaketimeMT.so.1`. Without it the test is skipped.
 */
trait FakeClock
{
    /**
     * Sets the clock to 2027-12-19 12:00 UTC and returns the environment that puts a process on it.
     *
     * @param string $zone the local zone of every process on the clock, Apache's `%{TIME}` included
     * @return array<string, string>
     */
    private function fakeClock(string $zone): array
    {
        $faketime = getenv('LEPORELLO_TEST_FAKETIME');
        if ($faketime === false || !is_file($faketime)) {
            Assert::markTestSkipped('Set LEPORELLO_TEST_FAKETIME to libfaketime\'s libfaketimeMT.so.1.');
        }
        if ($zone !== 'UTC') {
            // glibc runs a process in UTC when it finds no file for its TZ, and says nothing.
            Assert::assertFileExists((getenv('TZDIR') ?: '/usr/share/zoneinfo') . "/$zone", "The servers could not run in $zone: set TZDIR to a zoneinfo folder.");
        }
        mkdir($this->clockFolder());
        $this->clockAt('2027-12-19T12:00:00Z');

        return [
            'LD_PRELOAD' => $faketime,
            'FAKETIME_TIMESTAMP_FILE' => $this->clockFile(),
            // Seconds since the epoch: any other format is read in local time, which repeats an hour
            // when daylight saving ends.
            'FAKETIME_FMT' => '%s',
            // Read the file on every clock call, so a new time holds from the next request on.
            'FAKETIME_NO_CACHE' => '1',
            'FAKETIME_DONT_FAKE_MONOTONIC' => '1',
            'TZ' => $zone,
        ];
    }

    private function removeClock(): void
    {
        if (is_dir($this->clockFolder())) {
            self::removeTree($this->clockFolder());
        }
    }

    /** Freezes the clock of the servers and of `leporello` runs at an instant. */
    private function clockAt(string $instant): void
    {
        // By rename, never in place: libfaketime exits the process that reads a half-written file,
        // and a server process that dies holding a connection answers it with nothing.
        file_put_contents($this->clockFile() . '.tmp', strtotime($instant) . "\n");
        rename($this->clockFile() . '.tmp', $this->clockFile());
    }

    /**
     * The wake-up's `%{TIME}` conditions in `.htaccess`, without the doctor check's probe, whose
     * deadline never changes.
     *
     * @return list<string>
     */
    private function wakeUpConditions(): array
    {
        preg_match_all('/^RewriteCond %\{TIME\} .*$/m', $this->read('.htaccess'), $conditions);

        return array_values(array_diff($conditions[0], ['RewriteCond %{TIME} <20000101000000']));
    }

    private function clockFile(): string
    {
        return $this->clockFolder() . '/clock';
    }

    /** Holds the clock file and what `leporello` runs in the background print, outside the Site. */
    private function clockFolder(): string
    {
        return "$this->site.clock";
    }
}
