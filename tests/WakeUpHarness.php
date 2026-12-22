<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Assert;

/**
 * A webspace on FrozenClock's faked clock with scheduled Change sets, for the wake-up tests. Needs
 * FpmWebspace.
 */
trait WakeUpHarness
{
    use FrozenClock;

    private const string HOME = 'pg_01JFQ9H0ME0000000000000000';
    private const string HOME_TITLE = 'Backstube Möwe – Brot & Kuchen';
    private const string CHRISTMAS = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z';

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
