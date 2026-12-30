<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Seam 2: who gets what from the backup endpoint, which hands out everything a Site has. The test is the
 * proxy that ends TLS, so a request with `X-Forwarded-Proto: https` came over HTTPS.
 */
final class BackupEndpointTest extends TestCase
{
    use FirstAdmin;
    use PanelClient;
    use SecondFactorLogin;
    use SiteConfig;
    use Webspace {
        setUp as private setUpWebspace;
    }

    private const string START = '/_leporello/backup/start';
    private const string FILES = '/_leporello/backup/files';
    private const string PDF = 'media/md_01JFQD00000000000000000000/0c57c5334ee55103.pdf';

    private string $token;

    private string $tokenId;

    private string $privateKey;

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->configure(['trustedProxies' => ['127.0.0.1'], 'hosts' => ['backstube-moewe.test', 'www.backstube-moewe.test']]);
        $this->restartServer(['LEPORELLO_TEST_NOW' => '2027-03-31T02:00:00Z']);
        [$exitCode, $stdout] = $this->leporello(['backup:key', "$this->site/../" . basename($this->site) . '.key']);
        self::assertSame(0, $exitCode, $stdout);
        $this->privateKey = trim((string) file_get_contents("$this->site.key"));
        [$this->tokenId, $this->token] = $this->mint(self::stringAt(self::decode($stdout), 'publicKey'));
    }

    protected function assertPostConditions(): void
    {
        @unlink("$this->site.key");
    }

    public function testWhatIsSecretTravelsSealedAndTheRestIsWholeAndNeverCached(): void
    {
        $this->createFirstAdmin(self::EMAIL, self::PASSWORD);
        @mkdir("$this->site/storage/forms/kontakt", 0777, true);
        file_put_contents("$this->site/storage/forms/kontakt/fs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z.json", json_encode(['receivedAt' => '2027-03-30T10:00:00Z', 'fields' => ['nachricht' => 'Vertraulich: Gluten']]));
        // As on a Site that tells the search engines what changed.
        mkdir("$this->site/storage/indexnow");
        file_put_contents("$this->site/storage/indexnow/seq", '1');

        $answer = $this->ask(self::START);

        self::assertSame(200, $answer['status'], $answer['body']);
        self::assertSame('no-store', $answer['headers']['cache-control']);
        $files = self::files($answer['body']);
        self::assertSame(['snapshot.zip', 'private.sealed', 'listing.json'], array_keys($files));
        foreach (['Vertraulich', self::EMAIL, 'passwordHash', '$argon2id', 'nachricht', 'storage/'] as $secret) {
            self::assertStringNotContainsString($secret, $answer['body']);
        }
        $listing = self::decode($files['listing.json']);
        self::assertSame(['accounts' => 1, 'submissions' => 1], $listing['private']);
        self::assertSame([], $listing['unknown'], 'Each thing in storage/ is in the backup or left out on purpose.');
        self::assertIsArray($listing['media']);
        self::assertSame([filesize("$this->site/" . self::PDF), filemtime("$this->site/" . self::PDF)], $listing['media'][self::PDF]);

        $answer = $this->ask(self::FILES, ['files' => [[self::PDF, 0]]]);
        self::assertSame('no-store', $answer['headers']['cache-control']);
        self::assertSame($this->read(self::PDF), self::files($answer['body'])[self::PDF]);
        $answer = $this->ask(self::FILES, ['files' => [[self::PDF, 100]]]);
        self::assertSame(substr($this->read(self::PDF), 100), self::files($answer['body'])[self::PDF], 'A file goes on where it broke off.');
    }

    public function testSomethingNewInStorageIsNamedUntilSomebodyDecidesAboutIt(): void
    {
        mkdir("$this->site/storage/gutscheine");

        $listing = self::decode(self::files($this->ask(self::START)['body'])['listing.json']);

        self::assertSame(['storage/gutscheine'], $listing['unknown']);
    }

    /** @return iterable<string, array{int, string, string, array<string, string>}> */
    public static function refusals(): iterable
    {
        foreach ([self::START, self::FILES, '/_leporello/backup/stored'] as $path) {
            $step = basename($path);
            yield "$step without a token" => [401, 'POST', $path, ['Authorization' => '']];
            yield "$step with a wrong token" => [401, 'POST', $path, ['Authorization' => 'Bearer lpb_AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA']];
            yield "$step without TLS" => [403, 'POST', $path, ['X-Forwarded-Proto' => 'http']];
            yield "$step on another of the Site's hosts" => [421, 'POST', $path, ['Host' => 'www.backstube-moewe.test']];
            yield "$step with something in the URL" => [400, 'POST', "$path?token=x", []];
            yield "$step as a GET" => [405, 'GET', $path, []];
        }
        yield 'an unknown step' => [404, 'POST', '/_leporello/backup/delete', []];
        yield 'the list of steps' => [404, 'POST', '/_leporello/backup/', []];
        yield 'files without a list' => [400, 'POST', self::FILES, []];
    }

    /** @param array<string, string> $headers */
    #[DataProvider('refusals')]
    public function testARefusalHandsOutNothingAndIsNeverCached(int $status, string $method, string $path, array $headers): void
    {
        $answer = $this->request($method, $path, [...$this->headers(), ...$headers]);

        self::assertSame($status, $answer['status'], $answer['body']);
        self::assertSame('no-store', $answer['headers']['cache-control']);
        self::assertStringNotContainsString('snapshot.zip', $answer['body']);
        self::assertFileDoesNotExist("$this->site/storage/state/backup.json");
    }

    public function testAProxyThatIsNotTrustedCannotClaimTls(): void
    {
        $this->configure(['trustedProxies' => []]);

        self::assertSame(403, $this->ask(self::START)['status']);
    }

    public function testABackupTokenAndASnapshotTokenEachOpenTheirOwnEndpointAlone(): void
    {
        [$exitCode, $stdout] = $this->leporello(['snapshot-token:create', 'pull']);
        self::assertSame(0, $exitCode, $stdout);
        $snapshotToken = self::stringAt(self::decode($stdout), 'secret');

        self::assertSame(401, $this->request('POST', self::START, [...$this->headers(), 'Authorization' => "Bearer $snapshotToken"])['status']);
        self::assertSame(401, $this->request('POST', '/_leporello/snapshot', $this->headers())['status']);
        self::assertSame(200, $this->request('POST', '/_leporello/snapshot', [...$this->headers(), 'Authorization' => "Bearer $snapshotToken"])['status']);
        self::assertSame(401, $this->request('POST', '/mcp', [...$this->headers(), 'Content-Type' => 'application/json'], '{}')['status']);
    }

    public function testARevokedTokenOpensNothingAndAStrangersGuessesLockNobodyOut(): void
    {
        for ($i = 0; $i < 30; $i++) {
            self::assertSame(401, $this->request('POST', self::START, [...$this->headers(), 'Authorization' => 'Bearer lpb_' . str_pad((string) $i, 43, 'A')])['status']);
        }
        self::assertSame(200, $this->ask(self::START)['status']);

        [$exitCode, $stdout] = $this->leporello(['backup-token:revoke', $this->tokenId]);
        self::assertSame(0, $exitCode, $stdout);
        self::assertSame(401, $this->ask(self::START)['status']);
        self::assertStringNotContainsString($this->token, $this->leporello(['backup-token:list'])[1]);
    }

    /** @return iterable<string, array{string}> */
    public static function pathsOutsideTheMediaFiles(): iterable
    {
        yield 'an account by a way out' => ['media/../storage/accounts/us_01JFQ9BEN00000000000000000.json'];
        yield 'a way out of a file\'s folder' => ['media/md_01JFQD00000000000000000000/../../site/config.php'];
        yield 'an absolute path' => ['/etc/passwd'];
        yield 'the SMTP password' => ['storage/smtp.json'];
        yield 'the config' => ['releases/test/site/config.php'];
        yield 'a record, which the snapshot holds' => ['media/md_01JFQD00000000000000000000/media.json'];
        yield 'a hidden file' => ['media/md_01JFQD00000000000000000000/.htaccess'];
        yield 'a NUL byte' => ["media/md_01JFQD00000000000000000000/0c57c5334ee55103.pdf\0.txt"];
        yield 'a link that leads out' => ['media/md_01JFQD00000000000000000000/link.pdf'];
        yield 'a wrapper' => ['php://filter/resource=storage/smtp.json'];
        yield 'a line break' => ["media/md_01JFQD00000000000000000000/0c57c5334ee55103.pdf\n"];
    }

    #[DataProvider('pathsOutsideTheMediaFiles')]
    public function testOnlyFilesOfTheMediaLibraryComeByName(string $path): void
    {
        file_put_contents("$this->site/storage/smtp.json", '{"password":"geheim"}');
        file_put_contents("$this->site/media/md_01JFQD00000000000000000000/.htaccess", 'geheim');
        symlink("$this->site/storage/smtp.json", "$this->site/media/md_01JFQD00000000000000000000/link.pdf");

        $answer = $this->ask(self::FILES, ['files' => [[$path, 0]]]);

        self::assertSame([['file' => $path, 'gone' => true], ['end' => true]], array_map(self::decode(...), explode("\n", trim($answer['body']))));
        self::assertStringNotContainsString('link.pdf', $this->ask(self::START)['body']);
    }

    public function testTheServerNeverGetsThePrivateKeyAndAKeyIsNeverReplaced(): void
    {
        self::assertSame(0600, fileperms("$this->site.key") & 0777);
        [$exitCode, $stdout] = $this->leporello(['backup-token:create', 'nachts', $this->privateKey]);
        self::assertSame(1, $exitCode, $stdout);
        self::assertStringContainsString('private key', $stdout);
        self::assertStringNotContainsString($this->privateKey, $stdout);
        self::assertSame(1, $this->leporello(['backup-token:create', 'nachts', 'kein Schlüssel'])[0]);

        [$exitCode, $stdout] = $this->leporello(['backup:key', "$this->site.key"]);
        self::assertSame(1, $exitCode, $stdout);
        self::assertSame($this->privateKey, trim((string) file_get_contents("$this->site.key")));
    }

    public function testThePanelSaysWhenTheLastBackupCameAndWarnsOnceTheyStop(): void
    {
        $this->createFirstAdmin(self::EMAIL, self::PASSWORD);
        // The token is from today, so nobody is late yet.
        $this->serveAt(gmdate('Y-m-d\TH:i:s\Z'));
        self::assertSame([], $this->backupWarnings());
        $run = $this->api('POST', 'doctor');
        self::assertNull(self::body($run)['backupStoredAt']);
        $this->serveAt(gmdate('Y-m-d\TH:i:s\Z', time() + 4 * 86400));
        self::assertStringContainsString('es kam noch keine an', implode($this->backupWarnings()));

        $this->serveAt('2027-03-31T02:00:00Z');
        self::assertSame(200, $this->ask('/_leporello/backup/stored')['status']);
        $this->serveAt('2027-04-03T01:00:00Z');
        self::assertSame('2027-03-31T02:00:00Z', self::body($this->api('GET', 'doctor'))['backupStoredAt'], 'As of now, though the report is older.');
        self::assertSame([], $this->backupWarnings());
        $this->serveAt('2027-06-30T01:00:00Z');
        self::assertSame(['Die letzte Sicherung ist vom 31.3.2027. Seitdem kam keine mehr an. Sag der Person Bescheid, die eure Website technisch betreut.'], $this->backupWarnings());
    }

    /** Serves the Site at another time, to an admin who logs in then. */
    private function serveAt(string $now): void
    {
        $this->restartServer(['LEPORELLO_TEST_NOW' => $now]);
        $this->anna = $this->logIn();
    }

    /** @return list<string> */
    private function backupWarnings(): array
    {
        $warnings = self::body($this->api('GET', 'warnings'))['warnings'];
        self::assertIsArray($warnings);
        $messages = [];
        foreach ($warnings as $warning) {
            self::assertIsArray($warning);
            if ($warning['code'] === 'backupLate') {
                $messages[] = self::stringAt($warning, 'message');
            }
        }

        return $messages;
    }

    /** @return array{string, string} the token's ID and the token */
    private function mint(string $publicKey): array
    {
        [$exitCode, $stdout] = $this->leporello(['backup-token:create', 'nachts', $publicKey]);
        self::assertSame(0, $exitCode, $stdout);
        $token = self::decode($stdout)['token'];
        self::assertIsArray($token);

        return [self::stringAt($token, 'id'), self::stringAt(self::decode($stdout), 'secret')];
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        return ['Host' => 'backstube-moewe.test', 'X-Forwarded-Proto' => 'https', 'Authorization' => "Bearer $this->token"];
    }

    /**
     * @param array<string, mixed> $body
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function ask(string $path, array $body = []): array
    {
        return $this->request('POST', $path, $this->headers(), (string) json_encode((object) $body));
    }

    /** @return array<string, string> the bytes of each file in an answer, whose every piece must match its hash */
    private static function files(string $answer): array
    {
        $files = [];
        for ($at = 0; ; $at += $length) {
            $end = strpos($answer, "\n", $at);
            self::assertIsInt($end, 'The answer has an end.');
            $head = self::decode(substr($answer, $at, $end - $at));
            if (($head['end'] ?? null) === true) {
                self::assertSame(strlen($answer), $end + 1);

                return $files;
            }
            [$at, $length] = [$end + 1, $head['bytes']];
            self::assertIsInt($length);
            $bytes = substr($answer, $at, $length);
            self::assertSame($head['sha256'], hash('sha256', $bytes));
            $files[self::stringAt($head, 'file')] = ($files[self::stringAt($head, 'file')] ?? '') . $bytes;
        }
    }
}
