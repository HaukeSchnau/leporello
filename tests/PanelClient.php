<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Assert;

/**
 * Seam 2 as the panel speaks it: Anna logs in, autosaves her editing Change set and publishes it,
 * and a colleague publishes from the CLI. Uses Webspace and FirstAdmin.
 */
trait PanelClient
{
    use EditingTab;

    private const string EMAIL = 'anna@backstube-moewe.test';
    private const string PASSWORD = 'Sauerteig seit 1987';
    private const string KURS = 'pg_01JFQ9BR0T0000000000000000';
    private const string KURS_FILE = 'content/termine/brotbackkurs/page.json';

    /** @var array{cookie: string, csrf: string} */
    private array $anna;

    /** @return array{cookie: string, csrf: string} */
    private function logIn(): array
    {
        $login = $this->finishLogin($this->request('POST', '/panel/api/login', ['Content-Type' => 'application/json'], (string) json_encode(['email' => self::EMAIL, 'password' => self::PASSWORD])), self::EMAIL);
        Assert::assertSame(200, $login['status'], $login['body']);
        if (preg_match('/\Aleporello_session=([^;]*)/', $login['headers']['set-cookie'], $match) !== 1) {
            Assert::fail('The login sets no session cookie.');
        }
        $csrf = self::decode($login['body'])['csrf'];
        Assert::assertIsString($csrf);

        return ['cookie' => 'leporello_session=' . $match[1], 'csrf' => $csrf];
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function api(string $method, string $path, mixed $body = null): array
    {
        $headers = ['Cookie' => $this->anna['cookie'], ...($method === 'GET' ? [] : ['X-Leporello-Csrf' => $this->anna['csrf'], 'Content-Type' => 'application/json'])];

        $body = $this->namingItsSet($this->anna['cookie'], $path, $body);

        return $this->seeing($this->anna['cookie'], $path, $this->request($method, "/panel/api/$path", $headers, $body === null ? '' : (string) json_encode($body, JSON_UNESCAPED_UNICODE)));
    }

    /**
     * @param array<string, mixed> $after Field => value after
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function autosave(int $rev, array $after, mixed $inFlight = null): array
    {
        $changes = static fn (array $after) => array_map(static fn (string $field, mixed $value) => ['field' => $field, 'after' => $value], array_keys($after), $after);

        return $this->api('PUT', 'pages/' . self::KURS . '/change-set', ['rev' => $rev, 'changes' => $changes($after)] + (is_array($inFlight) ? ['inFlight' => $changes($inFlight)] : []));
    }

    /**
     * Anna's edits, saved and published from the panel.
     *
     * @param array<string, mixed> $after
     * @return string the published Change set's ID
     */
    private function publishAsAnna(array $after): string
    {
        $saved = $this->autosave(0, $after);
        Assert::assertSame(200, $saved['status'], $saved['body']);
        $published = $this->api('POST', 'pages/' . self::KURS . '/change-set/publish', ['rev' => 1]);
        Assert::assertSame(200, $published['status'], $published['body']);
        $id = self::decode($published['body'])['id'];
        Assert::assertIsString($id);

        return $id;
    }

    /**
     * A colleague's Change set on the Brotbackkurs, published from the CLI.
     *
     * @param array<string, array{mixed, mixed}> $changes Field => [before, after]
     */
    private function publishAsColleague(array $changes, string $id = 'cs_01JFQC011EGE00000000000000'): void
    {
        file_put_contents("$this->site/content/.changes/pending/$id.json", (string) json_encode([
            'id' => $id,
            'status' => 'approved',
            'format' => 1,
            'author' => 'user:ben',
            'changes' => array_map(static fn (string $field, array $values) => ['page' => self::KURS, 'field' => $field, 'before' => $values[0], 'after' => $values[1]], array_keys($changes), $changes),
        ]));
        [$exitCode, $stdout] = $this->leporello(['publish', $id]);
        Assert::assertSame(0, $exitCode, $stdout);
    }

    /** The live value of a top-level Field of the Brotbackkurs. */
    private function live(string $field): mixed
    {
        $fields = self::decode($this->read(self::KURS_FILE))['fields'];
        Assert::assertIsArray($fields);

        return $fields[$field];
    }

    /** @return ?array<mixed> */
    private function logEntry(int $seq): ?array
    {
        $file = sprintf('%s/content/.changes/log/%04d/%08d.json', $this->site, intdiv($seq, 1000), $seq);

        return is_file($file) ? self::decode((string) file_get_contents($file)) : null;
    }

    /** @return list<string> the pending files, by name */
    private function pendingFiles(): array
    {
        return array_map(basename(...), glob("$this->site/content/.changes/pending/*.json") ?: []);
    }

    /**
     * @param array{status: int, headers: array<string, string>, body: string} $response
     * @return array<mixed>
     */
    private static function body(array $response): array
    {
        return self::decode($response['body']);
    }
}
