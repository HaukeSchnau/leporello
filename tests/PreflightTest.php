<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Seam 2: the deploy endpoints under `/_leporello/deploy/`, called with the Site's deploy token as a
 * Deploy calls them: `X-Leporello-Deploy: <unix time>.<HMAC-SHA256 of "<release ID>\n<unix time>">`,
 * keyed with the secret in `storage/deploy.json`.
 */
final class PreflightTest extends TestCase
{
    use Webspace {
        setUp as private setUpWebspace;
    }

    private const string SECRET = 'deploy-secret-of-the-backstube-moewe-0123456789';

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->releaseWithoutSteps();
        $this->restartServer([]);
        mkdir("$this->site/storage", 0777, true);
        file_put_contents("$this->site/storage/deploy.json", json_encode(['secret' => self::SECRET], JSON_THROW_ON_ERROR));
    }

    public function testPreflightWithAValidTokenRunsItsChecksAndDryRunsEveryPendingMigration(): void
    {
        $this->restartServer(['LEPORELLO_TEST_MIGRATIONS' => __DIR__ . '/fixtures/migrations/rename']);
        $before = $this->contentTree();

        $answer = $this->request('POST', '/_leporello/deploy/preflight', $this->token());

        self::assertSame(200, $answer['status'], $answer['body'] . $this->serverLog());
        self::assertSame('no-store', $answer['headers']['cache-control'] ?? null);
        $report = self::decode($answer['body']);
        self::assertSame(self::RELEASE, $report['release']);
        self::assertTrue($report['ok']);
        $checks = self::listOf($report['checks']);
        self::assertSame(['php', 'extensions', 'writable', 'lock', 'format', 'migrations'], array_keys($checks));
        self::assertSame(['ok' => true, 'version' => PHP_VERSION], $checks['php']);
        self::assertSame(['ok' => true, 'missing' => []], $checks['extensions']);
        self::assertSame(['ok' => true, 'notWritable' => []], $checks['writable']);
        self::assertSame(['ok' => true, 'mode' => 'flock'], $checks['lock']);
        self::assertSame(['ok' => true, 'site' => 1, 'release' => 2], $checks['format']);
        // Every Page of the fixture is at format 1, so the step replaces each of them.
        self::assertSame(['ok' => true, 'steps' => [['from' => 1, 'to' => 2, 'pages' => 5]]], $checks['migrations']);

        // A dry run: the Content, its format and the Change log are as they were, and no scratch copy is left.
        self::assertSame($before, $this->contentTree());
        self::assertSame([], array_values(array_diff(scandir("$this->site/storage/tmp") ?: [], ['.', '..'])));
    }

    public function testAWrongHmacOrAStaleTimestampIsRefused(): void
    {
        $this->restartServer(['LEPORELLO_TEST_MIGRATIONS' => __DIR__ . '/fixtures/migrations/rename']);
        // Each token is made just before its request, 30 s past the 300 s window, so a slow host
        // can't carry a token from the future back into it.
        $refused = [
            'no token' => static fn () => [],
            'a wrong HMAC' => fn () => $this->token(secret: 'another-secret-another-secret-another-secret'),
            'another release' => fn () => $this->token(release: '20261221-120000-abcdef0'),
            'a stale timestamp' => fn () => $this->token(at: time() - 330),
            'a timestamp from the future' => fn () => $this->token(at: time() + 330),
            'a token that is not one' => static fn () => ['X-Leporello-Deploy' => 'Bearer ' . self::SECRET],
        ];

        foreach ($refused as $case => $headers) {
            foreach (['preflight', 'migrate', 'snapshot'] as $action) {
                $answer = $this->request('POST', "/_leporello/deploy/$action", $headers());
                self::assertSame(401, $answer['status'], "$action with $case: {$answer['body']}");
                self::assertStringNotContainsString('"checks"', $answer['body']);
            }
        }
        self::assertSame(405, $this->request('GET', '/_leporello/deploy/preflight', $this->token())['status']);
        self::assertSame(404, $this->request('POST', '/_leporello/deploy/other', $this->token())['status']);

        // Nothing migrated, and no snapshot was taken.
        self::assertSame(1, self::decode($this->read('content/.changes/format.json'))['format']);
        self::assertDirectoryDoesNotExist("$this->site/storage/snapshots");

        // Without a deploy secret on the webspace, no token opens anything.
        unlink("$this->site/storage/deploy.json");
        self::assertSame(401, $this->request('POST', '/_leporello/deploy/preflight', $this->token())['status']);
    }

    public function testAMigrationThatThrowsFailsTheDryRunAndChangesNothing(): void
    {
        $this->restartServer(['LEPORELLO_TEST_MIGRATIONS' => __DIR__ . '/fixtures/migrations/throwing']);
        $before = $this->contentTree();

        $answer = $this->request('POST', '/_leporello/deploy/preflight', $this->token());

        self::assertSame(409, $answer['status'], $answer['body'] . $this->serverLog());
        $report = self::decode($answer['body']);
        self::assertFalse($report['ok']);
        $migrations = self::listOf(self::listOf($report['checks'])['migrations']);
        self::assertFalse($migrations['ok']);
        self::assertStringContainsString('the migration cannot read this Termin', self::string($migrations['error']));
        self::assertSame($before, $this->contentTree());
    }

    public function testAFolderTheSiteCannotWriteFailsPreflight(): void
    {
        chmod("$this->site/media", 0555);
        try {
            $answer = $this->request('POST', '/_leporello/deploy/preflight', $this->token());
        } finally {
            chmod("$this->site/media", 0755);
        }

        self::assertSame(409, $answer['status'], $answer['body']);
        $writable = self::listOf(self::listOf(self::decode($answer['body'])['checks'])['writable']);
        self::assertSame([false, ['media']], [$writable['ok'], $writable['notWritable']]);
    }

    public function testContentAtANewerFormatThanTheReleaseFailsPreflight(): void
    {
        // The Content went to format 2 under a newer release; this one only knows format 1.
        file_put_contents("$this->site/content/.changes/format.json", '{"format": 2}');

        $answer = $this->request('POST', '/_leporello/deploy/preflight', $this->token());

        self::assertSame(409, $answer['status'], $answer['body']);
        $checks = self::listOf(self::decode($answer['body'])['checks']);
        $format = self::listOf($checks['format']);
        self::assertSame([false, 2, 1], [$format['ok'], $format['site'], $format['release']]);
        self::assertStringContainsString('newer', self::string($format['error']));
    }

    public function testTheTokenRunsTheMigrationOnTheLiveRelease(): void
    {
        $this->restartServer(['LEPORELLO_TEST_MIGRATIONS' => __DIR__ . '/fixtures/migrations/identity']);

        $answer = $this->request('POST', '/_leporello/deploy/migrate', $this->token());

        self::assertSame(200, $answer['status'], $answer['body'] . $this->serverLog());
        $migrated = self::decode($answer['body']);
        self::assertSame(2, $migrated['format']);
        $step = self::listOf(self::listOf($migrated['steps'])[0] ?? null);
        self::assertSame([1, 2, 5], [$step['from'], $step['to'], $step['pages']]);
        self::assertSame(2, self::decode($this->read('content/.changes/format.json'))['format']);
        self::assertSame('system:migrate', self::decode($this->read('content/.changes/log/0000/00000001.json'))['author']);

        // Again, it has nothing left to do.
        $again = $this->request('POST', '/_leporello/deploy/migrate', $this->token());
        self::assertSame([200, ['format' => 2, 'steps' => [], 'setAside' => []]], [$again['status'], self::decode($again['body'])]);
    }

    public function testASnapshotWithTheTokenKeepsTheContentAsItWasInStorage(): void
    {
        $answer = $this->request('POST', '/_leporello/deploy/snapshot', $this->token());

        self::assertSame(200, $answer['status'], $answer['body'] . $this->serverLog());
        self::assertSame(['snapshot' => 'storage/snapshots/' . self::RELEASE . '.zip'], self::decode($answer['body']));
        $zip = new \ZipArchive();
        self::assertTrue($zip->open("$this->site/storage/snapshots/" . self::RELEASE . '.zip'));
        self::assertSame($this->read('content/backstube/page.json'), $zip->getFromName('content/backstube/page.json'));
        self::assertSame($this->read('content/.changes/format.json'), $zip->getFromName('content/.changes/format.json'));
        $zip->close();
    }

    public function testASnapshotEndsTheOlderOnesNoRollbackRestoresAnyMore(): void
    {
        $folder = "$this->site/storage/snapshots";
        self::assertSame(200, $this->request('POST', '/_leporello/deploy/snapshot', $this->token())['status']);
        $own = (string) file_get_contents("$folder/" . self::RELEASE . '.zip');
        // Older releases' names sort before this one's. One of them read an older format than the Site's.
        foreach (['20260101-000000-aaaaaaa' => 2, '20260201-000000-bbbbbbb' => 1, '20260301-000000-ccccccc' => 2] as $release => $format) {
            file_put_contents("$folder/$release.zip", $own);
            $zip = new \ZipArchive();
            self::assertTrue($zip->open("$folder/$release.zip"));
            $zip->addFromString('content/.changes/format.json', "{\"format\": $format}\n");
            $zip->close();
        }
        file_put_contents("$folder/20260401-000000-ddddddd.zip", 'broken');
        file_put_contents("$folder/20260301-000000-ccccccc.replaced.zip", $own);
        file_put_contents("$this->site/content/.changes/format.json", "{\n    \"format\": 2\n}\n");
        $this->restartServer(['LEPORELLO_TEST_MIGRATIONS' => __DIR__ . '/fixtures/migrations/identity']);

        $answer = $this->request('POST', '/_leporello/deploy/snapshot', $this->token());

        self::assertSame(200, $answer['status'], $answer['body'] . $this->serverLog());
        self::assertSame(['20260201-000000-bbbbbbb.zip', '20260301-000000-ccccccc.replaced.zip', self::RELEASE . '.zip'], array_values(array_diff(scandir($folder) ?: [], ['.', '..'])), 'Only the one at an older format can still be the newest that fits.');
    }

    public function testTheContentARestoreReplacedIsKeptFor30Days(): void
    {
        $folder = "$this->site/storage/snapshots";
        mkdir($folder);
        mkdir("$this->site/storage/tmp");
        foreach (["$folder/alt.replaced.zip" => 31, "$folder/neu.replaced.zip" => 29, "$folder/alt.zip" => 31, "$this->site/storage/tmp/snapshot-0123456789abcdef.zip" => 2] as $file => $days) {
            file_put_contents($file, 'zip');
            touch($file, time() - $days * 86400);
        }

        self::assertSame(0, $this->leporello(['due'])[0]);

        self::assertSame(['alt.zip', 'neu.replaced.zip'], array_values(array_diff(scandir($folder) ?: [], ['.', '..'])));
        self::assertFileDoesNotExist("$this->site/storage/tmp/snapshot-0123456789abcdef.zip", 'What a dead process left goes after a day.');
    }

    /** @return array<string, string> the X-Leporello-Deploy header a Deploy sends */
    private function token(string $secret = self::SECRET, string $release = self::RELEASE, ?int $at = null): array
    {
        $at ??= time();

        return ['X-Leporello-Deploy' => "$at." . hash_hmac('sha256', "$release\n$at", $secret)];
    }

    /** @return array<string, string> every file below `content/` by its path, as a hash of its bytes */
    private function contentTree(): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$this->site/content", \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            if (!str_contains($file->getPathname(), '/.changes/tmp/') && $file->getFilename() !== 'lock') {
                $files[substr($file->getPathname(), strlen($this->site))] = (string) hash_file('sha256', $file->getPathname());
            }
        }
        ksort($files);

        return $files;
    }

    /** @return array<array-key, mixed> */
    private static function listOf(mixed $value): array
    {
        self::assertIsArray($value);

        return $value;
    }

    private static function string(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }
}
