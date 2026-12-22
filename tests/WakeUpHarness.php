<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Assert;

/**
 * A webspace on a faked clock with scheduled Change sets, for the wake-up tests. The clock is
 * libfaketime's, frozen at whatever clockAt() writes into the clock file, so the web server,
 * PHP-FPM and the `leporello` CLI all see the same second. Needs FpmWebspace.
 *
 * `LEPORELLO_TEST_FAKETIME` names libfaketime's `libfaketimeMT.so.1`. Without it the test is skipped.
 */
trait WakeUpHarness
{
    private const string HOME = 'pg_01JFQ9H0ME0000000000000000';
    protected const string HOME_TITLE = 'Backstube Möwe – Brot & Kuchen';
    protected const string CHRISTMAS = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z';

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

    /** Writes an approved Change set that sets the home Page's title at $publishAt. */
    private function schedule(string $id, string $publishAt, string $before, string $after): void
    {
        @mkdir("$this->site/content/.changes/pending");
        file_put_contents("$this->site/content/.changes/pending/$id.json", json_encode([
            'id' => $id,
            'status' => 'approved',
            'format' => 1,
            'author' => 'user:anna',
            'publishAt' => $publishAt,
            'changes' => [['page' => self::HOME, 'field' => 'title', 'lang' => 'de', 'before' => $before, 'after' => $after]],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /** @return array<string, string> the panel session's cookie and CSRF token as request headers */
    private function logIn(string $email, string $password): array
    {
        $login = $this->finishLogin($this->request('POST', '/panel/api/login', ['Content-Type' => 'application/json'], (string) json_encode(['email' => $email, 'password' => $password])), $email);
        Assert::assertSame(200, $login['status'], $login['body']);
        if (preg_match('/\Aleporello_session=[^;]*/', $login['headers']['set-cookie'], $cookie) !== 1) {
            Assert::fail('The login sets no session cookie.');
        }
        $csrf = self::decode($login['body'])['csrf'];
        Assert::assertIsString($csrf);

        return ['Cookie' => $cookie[0], 'X-Leporello-Csrf' => $csrf, 'Content-Type' => 'application/json'];
    }

    /** @return list<int> the seqs in the Change log */
    private function logged(): array
    {
        $seqs = array_map(static fn (string $file): int => (int) basename($file, '.json'), glob("$this->site/content/.changes/log/*/*.json") ?: []);
        sort($seqs);

        return $seqs;
    }

    /**
     * Sends $count GETs before reading any answer, so the server has them all in hand at once.
     *
     * @return list<array{status: int, body: string}>
     */
    private function getAtOnce(int $count, string $path): array
    {
        $port = substr($this->address, strrpos($this->address, ':') + 1);
        $sockets = [];
        for ($i = 0; $i < $count; $i++) {
            $socket = stream_socket_client("tcp://$this->address", $errorCode, $error, 5);
            Assert::assertIsResource($socket, (string) $error);
            stream_set_timeout($socket, 20);
            fwrite($socket, "GET $path HTTP/1.0\r\nHost: " . self::HOST . ":$port\r\n\r\n");
            $sockets[] = $socket;
        }
        $responses = [];
        foreach ($sockets as $socket) {
            $response = (string) stream_get_contents($socket);
            fclose($socket);
            [$head, $body] = explode("\r\n\r\n", $response, 2) + [1 => ''];
            $responses[] = ['status' => (int) substr($head, 9, 3), 'body' => $body];
        }

        return $responses;
    }
}
