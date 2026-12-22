<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Seam 2: the snapshot endpoint, which zips a webspace's Content under the Site lock for the nightly
 * backup and for `leporello pull`. Only a snapshot token opens it, and only an admin creates one.
 */
final class SnapshotTest extends TestCase
{
    use SecondFactorLogin;
    use FirstAdmin;
    use Webspace {
        setUp as private setUpWebspace;
    }

    private const string PATH = '/_leporello/snapshot';
    private const string EMAIL = 'anna@backstube-moewe.test';
    private const string PASSWORD = 'Sauerteig seit 1987';
    private const string HOME = 'pg_01JFQ9H0ME0000000000000000';

    private string $accountId;

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->accountId = $this->createFirstAdmin(self::EMAIL, self::PASSWORD);
    }

    public function testTheSnapshotHoldsPagesPendingLogFormatAndMediaRecordsAndNothingElse(): void
    {
        $this->publishTitle('Willkommen am Hafen');
        $this->plantPending('cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z');
        // What a snapshot must never carry: storage, the HTML cache, temp files, the lock and media bytes.
        $this->leporello(['setup:secret']);
        file_put_contents("$this->site/cache/index.html", '<p>cached</p>');
        is_dir("$this->site/content/.changes/tmp") || mkdir("$this->site/content/.changes/tmp");
        file_put_contents("$this->site/content/.changes/tmp/stray.tmp", 'half a write');
        file_put_contents("$this->site/content/notes.txt", 'not a Page');
        // Files beside the Change sets and log entries whose names are no entry, which pull would refuse.
        file_put_contents("$this->site/content/.changes/pending/notiz.json", '{}');
        mkdir("$this->site/content/.changes/log/alt");
        file_put_contents("$this->site/content/.changes/log/alt/kopie.json", '{}');

        $response = $this->snapshot($this->createSnapshotToken());

        self::assertSame(200, $response['status'], $response['body']);
        self::assertSame('application/zip', $response['headers']['content-type']);
        self::assertSame('no-store', $response['headers']['cache-control']);
        $zip = self::entries($response['body']);
        self::assertSame([
            'content/.changes/format.json',
            'content/.changes/log/0000/00000001.json',
            'content/.changes/pending/cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z.json',
            'content/backstube/page.json',
            'content/home/page.json',
            'content/kontakt/page.json',
            'content/termine/brotbackkurs/page.json',
            'content/termine/page.json',
            'media/md_01JFQB00000000000000000000/media.json',
            'media/md_01JFQD00000000000000000000/media.json',
        ], array_keys($zip));
        foreach ($zip as $name => $bytes) {
            self::assertSame($this->read($name), $bytes, "$name is the file on disk, byte for byte");
        }
    }

    public function testASnapshotTakenDuringAPublishHasALogAndPagesThatAgree(): void
    {
        $token = $this->createSnapshotToken();
        $id = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y1A';
        $this->writePending($id, ['status' => 'approved', 'changes' => [['page' => self::HOME, 'field' => 'title', 'before' => 'Backstube Möwe – Brot & Kuchen', 'after' => 'Willkommen am Hafen']]]);
        // The Publish stops for two seconds right after its log entry is committed, before it applies the Page.
        $publish = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/bin/leporello', 'publish', $id],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            $this->site,
            ['LEPORELLO_TEST_PAUSE_AT' => 'linked:2'] + getenv(),
        );
        self::assertIsResource($publish);
        $entry = "$this->site/content/.changes/log/0000/00000001.json";
        $deadline = microtime(true) + 10;
        while (!is_file($entry) && microtime(true) < $deadline) {
            usleep(5_000);
        }
        self::assertFileExists($entry, 'The Publish committed its log entry.');

        $response = $this->snapshot($token);
        self::assertSame(0, proc_close($publish));

        self::assertSame(200, $response['status'], $response['body']);
        $zip = self::entries($response['body']);
        $log = self::decode($zip['content/.changes/log/0000/00000001.json'] ?? '{}');
        self::assertSame($id, $log['id'] ?? null, 'The snapshot holds the committed entry.');
        $home = self::decode($zip['content/home/page.json']);
        self::assertIsArray($home['fields']);
        self::assertSame('Willkommen am Hafen', $home['fields']['title'], 'and the Page that entry wrote: the snapshot waited for the lock.');
        self::assertArrayNotHasKey("content/.changes/pending/$id.json", $zip, 'A Change set is in the log or pending, never both.');
    }

    public function testAnAdminCreatesListsAndRevokesSnapshotTokensFromTheCli(): void
    {
        [$exitCode, $stdout] = $this->leporello(['snapshot-token:create', 'Nächtliches Backup']);
        self::assertSame(0, $exitCode, $stdout);
        $created = self::decode($stdout);
        $secret = $created['secret'] ?? null;
        self::assertIsString($secret);
        self::assertMatchesRegularExpression('/\Alps_[A-Za-z0-9_-]{43}\z/', $secret, '256 random bits, a kind of its own');
        $token = $created['token'] ?? null;
        self::assertIsArray($token);
        self::assertSame(['id', 'name', 'createdAt', 'lastUsedAt', 'revokedAt'], array_keys($token));
        self::assertIsString($token['id']);
        self::assertMatchesRegularExpression('/\Asn_[0-9A-HJKMNP-TV-Z]{26}\z/', $token['id']);
        self::assertSame('Nächtliches Backup', $token['name']);
        $stored = (string) file_get_contents("$this->site/storage/snapshot-tokens/" . hash('sha256', $secret) . '.json');
        self::assertStringNotContainsString($secret, $stored, 'Only the hash names the file; the token is stored nowhere.');

        self::assertSame(200, $this->snapshot($secret)['status']);
        [, $listed] = $this->leporello(['snapshot-token:list']);
        $tokens = self::decode($listed)['tokens'] ?? null;
        self::assertIsArray($tokens);
        self::assertCount(1, $tokens);
        self::assertIsArray($tokens[0]);
        self::assertIsString($tokens[0]['lastUsedAt'], 'Each use is tracked.');
        self::assertStringNotContainsString($secret, $listed);

        [$exitCode, $stdout] = $this->leporello(['snapshot-token:revoke', $token['id']]);
        self::assertSame(0, $exitCode, $stdout);
        self::assertSame(401, $this->snapshot($secret)['status'], 'A revoked token opens nothing.');
    }

    public function testOnlyAnAdminManagesSnapshotTokensThroughThePanelApi(): void
    {
        $anna = $this->logIn(self::EMAIL, self::PASSWORD);
        $created = $this->panel($anna, 'POST', 'snapshot-tokens', ['name' => 'Calder']);
        self::assertSame(201, $created['status'], $created['body']);
        $body = self::decode($created['body']);
        self::assertIsString($body['secret'] ?? null);
        self::assertIsArray($body['token'] ?? null);
        self::assertIsString($body['token']['id'] ?? null);
        self::assertSame(200, $this->snapshot($body['secret'])['status']);

        $listed = $this->panel($anna, 'GET', 'snapshot-tokens');
        self::assertSame(200, $listed['status']);
        self::assertStringNotContainsString($body['secret'], $listed['body']);
        self::assertStringNotContainsString(hash('sha256', $body['secret']), $listed['body']);
        self::assertCount(1, (array) (self::decode($listed['body'])['tokens'] ?? null));

        $ben = $this->logIn(...$this->plantEditor());
        self::assertSame(403, $this->panel($ben, 'POST', 'snapshot-tokens', ['name' => 'Bens Backup'])['status']);
        self::assertSame(403, $this->panel($ben, 'GET', 'snapshot-tokens')['status']);
        self::assertSame(403, $this->panel($ben, 'DELETE', 'snapshot-tokens/' . $body['token']['id'])['status']);
        self::assertSame(403, $this->panel($anna, 'POST', 'snapshot-tokens', ['name' => 'Calder'], ['X-Leporello-Csrf' => ''])['status']);
        self::assertSame(400, $this->panel($anna, 'POST', 'snapshot-tokens', ['name' => ''])['status']);

        self::assertSame(200, $this->panel($anna, 'DELETE', 'snapshot-tokens/' . $body['token']['id'])['status']);
        self::assertSame(401, $this->snapshot($body['secret'])['status']);
        self::assertSame(404, $this->panel($anna, 'DELETE', 'snapshot-tokens/sn_01JFQ9N0B0DY00000000000000')['status']);
    }

    public function testNoOtherCredentialOpensTheSnapshot(): void
    {
        $anna = $this->logIn(self::EMAIL, self::PASSWORD);
        $assistant = $this->panel($anna, 'POST', "accounts/$this->accountId/tokens", ['name' => 'Claude', 'publish' => true, 'password' => self::PASSWORD, 'code' => $this->nextCode(self::EMAIL)]);
        $lep = self::decode($assistant['body'])['secret'] ?? null;
        self::assertIsString($lep);
        $snapshotToken = $this->createSnapshotToken();

        self::assertSame(401, $this->request('POST', self::PATH)['status'], 'no token');
        self::assertSame(401, $this->snapshot($lep)['status'], 'an Assistant token, even one that may publish');
        self::assertSame(401, $this->snapshot('lps_' . str_repeat('A', 43))['status'], 'an unknown token');
        self::assertSame(401, $this->snapshot(substr($snapshotToken, 0, -1))['status'], 'a token cut short');
        self::assertSame(400, $this->request('POST', self::PATH . '?token=' . $snapshotToken)['status'], 'a token in the URL');
        self::assertSame(405, $this->request('GET', self::PATH, ['Authorization' => "Bearer $snapshotToken"])['status']);

        // And the other way round: a snapshot token is no Assistant token.
        $mcp = $this->request('POST', '/mcp', ['Authorization' => "Bearer $snapshotToken", 'Content-Type' => 'application/json'], '{"jsonrpc":"2.0","id":1,"method":"tools/list"}');
        self::assertSame(401, $mcp['status']);

        self::assertSame(200, $this->request('POST', self::PATH, ['X-Api-Key' => $snapshotToken])['status'], 'where a host drops Authorization');
    }

    private function createSnapshotToken(): string
    {
        [$exitCode, $stdout] = $this->leporello(['snapshot-token:create', 'Backup']);
        self::assertSame(0, $exitCode, $stdout);
        $secret = self::decode($stdout)['secret'] ?? null;
        self::assertIsString($secret);

        return $secret;
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function snapshot(string $token): array
    {
        return $this->request('POST', self::PATH, ['Authorization' => "Bearer $token"]);
    }

    private function publishTitle(string $title): void
    {
        $id = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y1A';
        $this->writePending($id, ['status' => 'approved', 'changes' => [['page' => self::HOME, 'field' => 'title', 'before' => 'Backstube Möwe – Brot & Kuchen', 'after' => $title]]]);
        [$exitCode, $stdout] = $this->leporello(['publish', $id]);
        self::assertSame(0, $exitCode, $stdout);
    }

    private function plantPending(string $id): void
    {
        $this->writePending($id, ['status' => 'proposed', 'changes' => [['page' => self::HOME, 'field' => 'title', 'before' => 'Willkommen am Hafen', 'after' => 'Moin']]]);
    }

    /** @param array<string, mixed> $set */
    private function writePending(string $id, array $set): void
    {
        is_dir("$this->site/content/.changes/pending") || mkdir("$this->site/content/.changes/pending", 0777, true);
        file_put_contents("$this->site/content/.changes/pending/$id.json", (string) json_encode(
            ['id' => $id, 'status' => $set['status'], 'format' => 1, 'author' => 'mcp:tk_01JFQ9N0B0DY00000000000000', 'createdAt' => '2026-12-20T10:00:00Z', 'changes' => $set['changes']],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        ) . "\n");
    }

    /** @return array<string, string> each entry's bytes by name, sorted by name */
    private static function entries(string $zipBytes): array
    {
        $file = tempnam(sys_get_temp_dir(), 'snapshot');
        self::assertIsString($file);
        file_put_contents($file, $zipBytes);
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($file, \ZipArchive::RDONLY) === true, 'The body is a zip.');
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            $entries[$name] = (string) $zip->getFromIndex($i);
        }
        $zip->close();
        unlink($file);
        ksort($entries, SORT_STRING);

        return $entries;
    }

    /** @return array{string, string} the email and password of an editor's account, as user management (#40) will write it */
    private function plantEditor(): array
    {
        $id = 'us_01JFQ9BEN00000000000000000';
        file_put_contents("$this->site/storage/accounts/$id.json", (string) json_encode([
            'id' => $id,
            'email' => 'ben@backstube-moewe.test',
            'role' => 'editor',
            'passwordHash' => password_hash('Roggen und Dinkel 42', PASSWORD_BCRYPT, ['cost' => 4]),
            'createdAt' => '2026-12-20T09:00:00Z',
        ]));

        return ['ben@backstube-moewe.test', 'Roggen und Dinkel 42'];
    }

    /** @return array{cookie: string, csrf: string} */
    private function logIn(string $email, string $password): array
    {
        $login = $this->finishLogin($this->request('POST', '/panel/api/login', ['Content-Type' => 'application/json'], (string) json_encode(['email' => $email, 'password' => $password])), $email);
        self::assertSame(200, $login['status'], $login['body']);
        self::assertSame(1, preg_match('/\Aleporello_session=([^;]*)/', $login['headers']['set-cookie'], $match));
        $csrf = self::decode($login['body'])['csrf'] ?? null;
        self::assertIsString($csrf);

        return ['cookie' => 'leporello_session=' . ($match[1] ?? ''), 'csrf' => $csrf];
    }

    /**
     * @param array{cookie: string, csrf: string} $as
     * @param array<string, string> $headers
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function panel(array $as, string $method, string $path, mixed $body = null, array $headers = []): array
    {
        $headers = ['Cookie' => $as['cookie'], ...($method === 'GET' ? [] : ['X-Leporello-Csrf' => $as['csrf'], 'Content-Type' => 'application/json']), ...$headers];

        return $this->request($method, "/panel/api/$path", $headers, $body === null ? '' : (string) json_encode($body, JSON_UNESCAPED_UNICODE));
    }
}
