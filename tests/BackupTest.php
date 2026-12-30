<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Seams 1 and 2: `leporello backup`, the nightly job a Site's CI runs, stores the Site's Snapshot and
 * an SFTP mirror of its media in a restic repository and keeps 30 daily and 12 monthly snapshots;
 * `leporello restore` brings one back into a Site and checks it. The Site is a webspace on PHP's
 * built-in server behind a real SFTP server, and the backup repository is a local one.
 *
 * `restic` comes from the PATH, as on a CI runner.
 */
#[Group('apache')]
final class BackupTest extends TestCase
{
    use TestFilms;
    use Webspace {
        setUp as private setUpWebspace;
        tearDown as private tearDownWebspace;
    }
    use SftpServer;

    private const string HOME = 'pg_01JFQ9H0ME0000000000000000';
    private const string PUBLISHED = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y1A';
    private const string PROPOSAL = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z';
    /** The fixture's PDF, in `media/`. */
    private const string PDF = 'md_01JFQD00000000000000000000/0c57c5334ee55103.pdf';
    private const string RESTIC_PASSWORD = 'restic-Passwort-der-Backstube';
    private const string NOW = '2027-03-31T02:00:00Z';

    /** The Site's repository, where CI runs the nightly job. */
    private string $repository;

    /** The backup repository and the files CI hands over: its location, its password and the snapshot token. */
    private string $backups;

    private string $snapshotToken;

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->startSftp();
        $this->repository = sys_get_temp_dir() . '/leporello-repository-' . bin2hex(random_bytes(6));
        self::copyTree(__DIR__ . '/fixtures/site', $this->repository);
        // The path stands in for a repository URL with credentials in it, which nothing may print.
        $this->backups = sys_get_temp_dir() . '/leporello-backups-' . bin2hex(random_bytes(6));
        mkdir($this->backups);
        file_put_contents("$this->backups/repository", "$this->backups/geheimes-repo\n");
        file_put_contents("$this->backups/password", self::RESTIC_PASSWORD . "\n");
        $this->restic(['init']);

        [$exitCode, $stdout] = $this->leporello(['snapshot-token:create', 'Nachtsicherung']);
        self::assertSame(0, $exitCode, $stdout);
        $secret = self::decode($stdout)['secret'] ?? null;
        self::assertIsString($secret);
        $this->snapshotToken = $secret;
        file_put_contents("$this->backups/snapshot-token", "$secret\n");
    }

    protected function tearDown(): void
    {
        foreach ([$this->repository ?? null, $this->backups ?? null] as $folder) {
            if ($folder !== null && is_dir($folder)) {
                self::removeTree($folder);
            }
        }
        $this->stopSftp();
        $this->tearDownWebspace();
    }

    public function testTheNightlyBackupStoresTheSnapshotAndTheMediaMirrorInRestic(): void
    {
        $photo = $this->importPhoto();
        $this->publishTitle();
        $this->plantProposal();

        [$exitCode, $stdout, $stderr] = $this->backup();

        self::assertSame(0, $exitCode, $stdout . $stderr . $this->sftpLog());
        $answer = self::decode($stdout);
        self::assertSame(['snapshot', 'host', 'time', 'head', 'mirrored', 'damaged', 'kept', 'forgotten'], array_keys($answer));
        self::assertSame([], $answer['damaged']);
        self::assertSame(['backstube-moewe.test', self::NOW, 2, 1, []], [$answer['host'], $answer['time'], $answer['head'], $answer['kept'], $answer['forgotten']]);
        $snapshots = $this->snapshots();
        self::assertCount(1, $snapshots);
        self::assertSame($answer['snapshot'], $snapshots[0]['short_id']);
        self::assertSame(['backstube-moewe.test', ['leporello'], self::NOW], [$snapshots[0]['hostname'], $snapshots[0]['tags'], $snapshots[0]['time']]);

        $stored = $this->restored('latest');
        self::assertSame(['media', 'snapshot.zip'], array_values(array_diff(scandir($stored) ?: [], ['.', '..'])));
        self::assertSame($this->snapshotFiles($this->site), self::zipEntries("$stored/snapshot.zip"), 'The snapshot is the Site\'s Content and media records, byte for byte.');
        $bytes = array_filter($this->mediaFiles($this->site), static fn (string $path): bool => basename($path) !== 'media.json', ARRAY_FILTER_USE_KEY);
        self::assertSame($bytes, $this->mediaFiles($stored), 'The mirror holds every byte file of media/, every version and width, and the records only in the snapshot.');
        self::assertNotSame([], preg_grep('~\\A' . $photo . '/[0-9a-f]{16}-\\d+\\.webp\\z~', array_keys($bytes)), 'The imported photo\'s widths are in the mirror.');
        self::assertSame(count($bytes), $answer['mirrored']);
        $this->assertNoSecretIn($stdout . $stderr);
    }

    public function testTheBackupKeepsThirtyDailyAndTwelveMonthlySnapshotsOfItsSiteAlone(): void
    {
        $daily = array_map(static fn (int $day): string => sprintf('2027-03-%02dT02:00:00Z', $day), range(1, 30));
        $monthly = array_map(static fn (int $month): string => (new \DateTimeImmutable('2026-01-28T02:00:00Z'))->modify('+' . $month . ' month')->format('Y-m-d\TH:i:s\Z'), range(0, 13));
        // Each night's CI job backs up from a folder of its own; another Site shares the backup repository.
        $this->seedSnapshots([
            ...array_map(static fn (string $time): array => ['backstube-moewe.test', $time], [...$daily, ...$monthly]),
            ['andere-site.test', '2025-01-01T02:00:00Z'],
            ['andere-site.test', '2025-01-02T02:00:00Z'],
        ]);

        [$exitCode, $stdout, $stderr] = $this->backup();

        self::assertSame(0, $exitCode, $stdout . $stderr);
        $answer = self::decode($stdout);
        $gone = ['2026-01-28T02:00:00Z', '2026-02-28T02:00:00Z', '2026-03-28T02:00:00Z', '2027-03-01T02:00:00Z'];
        $kept = array_values(array_diff([...$monthly, ...$daily, self::NOW], $gone));
        self::assertCount(41, $kept, 'The 30 newest days, and the newest of each of the 12 newest months: 11 months besides the one that holds today.');
        self::assertSame($kept, $this->snapshotTimes('backstube-moewe.test'));
        self::assertSame(41, $answer['kept']);
        self::assertIsArray($answer['forgotten']);
        self::assertCount(4, $answer['forgotten']);
        self::assertSame(['2025-01-01T02:00:00Z', '2025-01-02T02:00:00Z'], $this->snapshotTimes('andere-site.test'), 'Another Site\'s snapshots stay as they are.');
        self::assertSame(0, $this->restic(['check'])[0], 'The repository is sound after the prune.');
    }

    public function testRestoringIntoAnEmptySiteGivesACleanSiteAndRestoringAgainChangesNothing(): void
    {
        $this->importPhoto();
        $this->publishTitle();
        $this->plantProposal();
        self::assertSame(0, $this->backup()[0]);
        // A Site's repository without Content: its code, and nothing in content/ or media/.
        self::removeTree("$this->repository/content");
        self::removeTree("$this->repository/media");

        [$exitCode, $stdout, $stderr] = $this->inRepository(['restore']);

        self::assertSame(0, $exitCode, $stdout . $stderr);
        $answer = self::decode($stdout);
        self::assertSame(['snapshot', 'time', 'restored', 'copied', 'damaged', 'replaced', 'check'], array_keys($answer));
        self::assertSame(['format' => 2, 'pages' => 5, 'pending' => 1, 'log' => 2, 'media' => 3], $answer['restored']);
        self::assertSame(self::NOW, $answer['time']);
        self::assertIsString($answer['snapshot']);
        self::assertSame("storage/snapshots/restic-{$answer['snapshot']}.replaced.zip", $answer['replaced']);
        self::assertIsArray($answer['check']);
        self::assertSame(['config', 'schema', 'phpstan', 'content', 'drift', 'render', 'clockReads', 'pending', 'stale'], array_keys($answer['check']), 'restore ends with a full check');
        self::assertSame([], array_filter(array_slice($answer['check'], 0, -1)), 'check finds nothing wrong');
        self::assertSame($this->snapshotFiles($this->site), $this->snapshotFiles($this->repository), 'Pages, pending, log, format and media records are the Site\'s.');
        self::assertSame($this->mediaFiles($this->site), $this->mediaFiles($this->repository), 'Every media file is back, bytes and records.');
        self::assertSame(count($this->mediaFiles($this->site)) - 3, $answer['copied']);
        [$exitCode, $check] = $this->inRepository(['check']);
        self::assertSame(0, $exitCode, $check);

        $before = $this->tree($this->repository);
        [$exitCode, $again] = $this->inRepository(['restore']);

        self::assertSame(0, $exitCode, $again);
        self::assertSame(0, self::decode($again)['copied']);
        self::assertSame(array_keys($before), array_keys($this->tree($this->repository)), 'Restoring again adds and removes no file.');
        self::assertSame($before, $this->tree($this->repository), 'Restoring again changes no file.');
        $this->assertNoSecretIn($stdout . $stderr . $again);
    }

    public function testAnEarlierBackupComesBackByItsId(): void
    {
        [$exitCode, $stdout] = $this->backup('2027-03-29T02:00:00Z');
        self::assertSame(0, $exitCode, $stdout);
        $first = self::decode($stdout)['snapshot'];
        self::assertIsString($first);
        $then = $this->snapshotFiles($this->site);
        $this->publishTitle();
        self::assertSame(0, $this->backup()[0]);
        self::assertSame(0, $this->inRepository(['restore'])[0]);
        self::assertNotSame($then, $this->snapshotFiles($this->repository));

        [$exitCode, $stdout, $stderr] = $this->inRepository(['restore', $first]);

        self::assertSame(0, $exitCode, $stdout . $stderr);
        self::assertSame([$first, '2027-03-29T02:00:00Z'], [self::decode($stdout)['snapshot'], self::decode($stdout)['time']]);
        self::assertSame($then, $this->snapshotFiles($this->repository));
        [$exitCode, $stdout] = $this->inRepository(['restore', '0123456789abcdef']);
        self::assertSame(1, $exitCode);
        self::assertStringContainsString('holds no snapshot 0123456789abcdef', $stdout);
    }

    public function testRestoringReplacesDamagedMediaAndLeavesTheRestAlone(): void
    {
        $photo = $this->importPhoto();
        self::assertSame(0, $this->backup()[0]);
        self::assertSame(0, $this->inRepository(['restore'])[0]);
        $media = $this->mediaFiles($this->repository);
        $width = current(preg_grep('~\\A' . $photo . '/[0-9a-f]{16}-\\d+\\.webp\\z~', array_keys($media)) ?: []);
        self::assertIsString($width);
        // A copy cut short, and one of the same size with a byte flipped.
        file_put_contents("$this->repository/media/" . self::PDF, '');
        $bytes = (string) file_get_contents("$this->repository/media/$width");
        $middle = intdiv(strlen($bytes), 2);
        $bytes[$middle] = chr(ord($bytes[$middle]) ^ 1);
        file_put_contents("$this->repository/media/$width", $bytes);
        // Imported here since the backup, which knows nothing of it.
        file_put_contents("$this->repository/media/" . dirname(self::PDF) . '/ffffffffffffffff.pdf', 'neu');

        [$exitCode, $stdout, $stderr] = $this->inRepository(['restore']);

        self::assertSame(0, $exitCode, $stdout . $stderr);
        self::assertSame([2, []], [self::decode($stdout)['copied'], self::decode($stdout)['damaged']]);
        $new = dirname(self::PDF) . '/ffffffffffffffff.pdf';
        self::assertSame(hash('sha256', 'neu'), $this->mediaFiles($this->repository)[$new]);
        // It is no current version, so it is marked as one no visitor gets.
        self::assertSame($media, array_diff_key($this->mediaFiles($this->repository), [$new => true, str_replace('.pdf', '.old', $new) => true]));
        self::assertSame([], array_diff(scandir("$this->repository/storage/tmp") ?: [], ['.', '..']));
    }

    public function testAVersionDamagedOnTheWebspaceKeepsItsGoodCopyInTheBackupAndFailsTheJobOnceTheRestIsStored(): void
    {
        [$exitCode, $stdout] = $this->backup('2027-03-29T02:00:00Z');
        self::assertSame(0, $exitCode, $stdout);
        $good = self::decode($stdout)['snapshot'];
        $before = $this->mediaFiles($this->site);
        file_put_contents("$this->site/media/" . self::PDF, 'halb');
        $photo = $this->importPhoto();

        // Two nights in a row: the second takes the good copy from the first, which carried it on.
        [$exitCode, $stdout] = $this->backup('2027-03-30T02:00:00Z');
        self::assertSame(1, $exitCode, $stdout);
        self::assertSame([['file' => 'media/' . self::PDF, 'goodCopy' => $good]], self::decode($stdout)['damaged']);
        $carried = self::decode($stdout)['snapshot'];
        [$exitCode, $stdout, $stderr] = $this->backup();

        self::assertSame(1, $exitCode, $stdout . $stderr);
        $answer = self::decode($stdout);
        self::assertIsString($answer['error']);
        self::assertStringContainsString('media/' . self::PDF, $answer['error']);
        self::assertSame([['file' => 'media/' . self::PDF, 'goodCopy' => $carried]], $answer['damaged']);
        self::assertSame(3, $answer['kept'], 'The retention ran.');
        $stored = $this->restored('latest');
        self::assertSame($before[self::PDF], $this->mediaFiles($stored)[self::PDF], 'The mirror keeps the good copy.');
        self::assertNotSame([], preg_grep("~\\A$photo/~", array_keys($this->mediaFiles($stored))), 'Everything else is stored.');
        self::assertSame($this->snapshotFiles($this->site), self::zipEntries("$stored/snapshot.zip"));
        self::assertSame(count($this->mediaFiles($stored)), $answer['mirrored']);
        $this->assertNoSecretIn($stdout . $stderr);

        // The repair the error names: the latest of several nights' backups comes home whole.
        file_put_contents("$this->repository/media/" . self::PDF, 'halb');
        [$exitCode, $stdout] = $this->inRepository(['restore']);
        self::assertSame(0, $exitCode, $stdout);
        self::assertSame([$answer['snapshot'], []], [self::decode($stdout)['snapshot'], self::decode($stdout)['damaged']]);
        self::assertSame($before[self::PDF], $this->mediaFiles($this->repository)[self::PDF]);
    }

    public function testAVersionDamagedBeforeItsFirstBackupIsNamedAndNeverStored(): void
    {
        file_put_contents("$this->site/media/" . self::PDF, 'halb');

        [$exitCode, $stdout, $stderr] = $this->backup();

        self::assertSame(1, $exitCode, $stdout . $stderr);
        self::assertSame([['file' => 'media/' . self::PDF, 'goodCopy' => null]], self::decode($stdout)['damaged']);
        $stored = $this->restored('latest');
        self::assertArrayNotHasKey(self::PDF, $this->mediaFiles($stored));
        self::assertSame($this->snapshotFiles($this->site), self::zipEntries("$stored/snapshot.zip"));
    }

    /** Backups from before the nightly job compared hashes may hold damaged bytes. */
    public function testMediaDamagedInTheBackupIsNamedAndNeverReplacesGoodBytes(): void
    {
        $before = $this->mediaFiles($this->repository);
        self::assertSame(0, $this->backup('2027-03-30T02:00:00Z')[0]);
        $damaged = $this->restored('latest');
        file_put_contents("$damaged/media/" . self::PDF, 'halb');
        $this->restic(['backup', '-q', '--host', 'backstube-moewe.test', '--tag', 'leporello', '--time', '2027-03-31 02:00:00', 'snapshot.zip', 'media'], $damaged);

        [$exitCode, $stdout, $stderr] = $this->inRepository(['restore']);

        self::assertSame(1, $exitCode, $stdout . $stderr);
        self::assertSame(['media/' . self::PDF], self::decode($stdout)['damaged'] ?? null, $stdout);
        self::assertSame($before, $this->mediaFiles($this->repository));
    }

    public function testRestoringMediaTakesLittleMemoryWhateverItsSize(): void
    {
        $large = "$this->site/media/" . dirname(self::PDF) . '/film.bin';
        $handle = fopen($large, 'w');
        self::assertIsResource($handle);
        for ($i = 0; $i < 64; $i++) {
            fwrite($handle, str_repeat(chr($i), 1 << 20));
        }
        fclose($handle);
        self::assertSame(0, $this->backup()[0]);

        [$exitCode, $stdout, $stderr] = $this->inRepository(['restore'], php: ['-d', 'memory_limit=48M']);

        self::assertSame(0, $exitCode, $stdout . $stderr);
        self::assertSame(hash_file('sha256', $large), hash_file('sha256', "$this->repository/media/" . dirname(self::PDF) . '/film.bin'));
    }

    public function testAGoodCopyOfAFilmTakesLittleMemory(): void
    {
        self::writeLongFilm("$this->backups/lang.mp4", 60);
        [$exitCode, $stdout] = $this->leporello(['media:import', "$this->backups/lang.mp4"]);
        self::assertSame(0, $exitCode, $stdout);
        $film = (glob("$this->site/media/md_*/*.mp4") ?: [])[0] ?? '';
        $hash = hash_file('sha256', $film);
        self::assertSame(0, $this->backup('2027-03-30T02:00:00Z')[0]);
        file_put_contents($film, 'halb');

        [$exitCode, $stdout, $stderr] = $this->backup(php: ['-d', 'memory_limit=48M']);

        self::assertSame(1, $exitCode, $stdout . $stderr);
        self::assertCount(1, (array) self::decode($stdout)['damaged']);
        self::assertSame($hash, hash_file('sha256', $this->restored('latest') . substr($film, strlen($this->site))));
    }

    public function testARedactionLeavesTheNextNightsBackupWithoutTheOldValuesAndOlderSnapshotsKeepThemUntilTheyExpire(): void
    {
        $photo = $this->importPhoto();
        [$exitCode, $stdout] = $this->leporello(['media:replace', $photo, __DIR__ . '/fixtures/media/foto-neu.jpg']);
        self::assertSame(0, $exitCode, $stdout);
        self::assertSame(0, $this->backup('2027-03-30T02:00:00Z')[0]);
        $oldBytes = array_keys(array_filter($this->mediaFiles($this->restored('latest')), static fn (string $path): bool => str_starts_with($path, $photo), ARRAY_FILTER_USE_KEY));

        [$exitCode, $stdout] = $this->leporello(['redact', $photo, '$file', 'Löschantrag vom 30. März']);
        self::assertSame(0, $exitCode, $stdout);
        $purged = self::decode($stdout)['purged'];
        self::assertIsArray($purged);
        self::assertNotSame([], $purged);
        [$exitCode, $stdout, $stderr] = $this->backup();

        self::assertSame(0, $exitCode, $stdout . $stderr);
        $tonight = $this->restored('latest');
        self::assertSame($this->snapshotFiles($this->site), self::zipEntries("$tonight/snapshot.zip"), 'Tonight\'s snapshot holds the rewritten log with the redaction record.');
        foreach ($purged as $file) {
            self::assertIsString($file);
            self::assertFileDoesNotExist("$tonight/$file");
            self::assertContains(substr($file, strlen('media/')), $oldBytes, 'Last night\'s snapshot still holds the purged bytes until it expires.');
        }
    }

    public function testTheBackupNeedsItsSecretsAsFilesAndPrintsNoneOfThem(): void
    {
        [$exitCode, $stdout] = $this->backup(env: ['RESTIC_PASSWORD_FILE' => '']);
        self::assertSame(1, $exitCode, $stdout);
        self::assertStringContainsString('RESTIC_PASSWORD_FILE', $stdout);

        [$exitCode, $stdout] = $this->backup(env: ['LEPORELLO_SNAPSHOT_TOKEN_FILE' => '']);
        self::assertSame(1, $exitCode, $stdout);
        self::assertStringContainsString('LEPORELLO_SNAPSHOT_TOKEN_FILE', $stdout);

        file_put_contents("$this->backups/wrong-password", "falsch\n");
        [$exitCode, $stdout, $stderr] = $this->backup(env: ['RESTIC_PASSWORD_FILE' => "$this->backups/wrong-password"]);
        self::assertSame(1, $exitCode, $stdout);
        self::assertStringContainsString('the backup repository', $stdout);
        $this->assertNoSecretIn($stdout . $stderr);
        self::assertSame([], $this->snapshots(), 'Nothing was stored.');

        // restic names a repository it cannot open, with whatever credentials its location holds.
        file_put_contents("$this->backups/missing-repository", "$this->backups/geheimes-repo-fehlt\n");
        [$exitCode, $stdout, $stderr] = $this->backup(env: ['RESTIC_REPOSITORY_FILE' => "$this->backups/missing-repository"]);
        self::assertSame(1, $exitCode, $stdout);
        self::assertStringContainsString('does not exist', $stdout);
        $this->assertNoSecretIn($stdout . $stderr);
    }

    private function assertNoSecretIn(string $output): void
    {
        foreach ([self::RESTIC_PASSWORD, 'geheimes-repo', $this->snapshotToken, self::SFTP_PASSWORD] as $secret) {
            self::assertStringNotContainsString($secret, $output);
        }
    }

    private function importPhoto(): string
    {
        [$exitCode, $stdout] = $this->leporello(['media:import', __DIR__ . '/fixtures/media/foto.jpg']);
        self::assertSame(0, $exitCode, $stdout);
        $id = self::decode($stdout)['media'] ?? null;
        self::assertIsString($id);

        return $id;
    }

    private function publishTitle(): void
    {
        $this->writePending(self::PUBLISHED, 'approved', 'Backstube Möwe – Brot & Kuchen', 'Willkommen am Hafen');
        [$exitCode, $stdout] = $this->leporello(['publish', self::PUBLISHED]);
        self::assertSame(0, $exitCode, $stdout);
    }

    private function plantProposal(): void
    {
        $this->writePending(self::PROPOSAL, 'proposed', 'Willkommen am Hafen', 'Moin');
    }

    private function writePending(string $id, string $status, string $before, string $after): void
    {
        is_dir("$this->site/content/.changes/pending") || mkdir("$this->site/content/.changes/pending", 0777, true);
        file_put_contents("$this->site/content/.changes/pending/$id.json", (string) json_encode([
            'id' => $id,
            'status' => $status,
            'format' => 2,
            'author' => 'mcp:tk_01JFQ9N0B0DY00000000000000',
            'createdAt' => '2026-12-20T10:00:00Z',
            'changes' => [['page' => self::HOME, 'field' => 'title', 'before' => $before, 'after' => $after]],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    }

    /**
     * The nightly job, with the secrets CI hands over as files.
     *
     * @param array<string, string> $env
     * @param list<string> $php options for the PHP binary
     * @return array{int, string, string}
     */
    private function backup(string $now = self::NOW, array $env = [], array $php = []): array
    {
        return $this->inRepository(['backup', $this->sftpTarget()], $env + [
            'LEPORELLO_SFTP_KEY_FILE' => "$this->sftpRun/client_key",
            'LEPORELLO_SFTP_KNOWN_HOSTS_FILE' => "$this->sftpRun/known_hosts",
            'LEPORELLO_SNAPSHOT_TOKEN_FILE' => "$this->backups/snapshot-token",
            'LEPORELLO_TEST_SITE_ADDRESS' => $this->address,
            'LEPORELLO_TEST_NOW' => $now,
        ], $php);
    }

    /**
     * `leporello` in the Site's repository, with the backup repository's files.
     *
     * @param list<string> $arguments
     * @param array<string, string> $env
     * @param list<string> $php options for the PHP binary
     * @return array{int, string, string}
     */
    private function inRepository(array $arguments, array $env = [], array $php = []): array
    {
        $environment = $env + $this->resticEnv() + ['LEPORELLO_TEST_PHPSTAN' => 'skip'] + getenv();
        $process = proc_open([PHP_BINARY, ...$php, dirname(__DIR__) . '/bin/leporello', ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->repository, $environment);
        self::assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);

        return [proc_close($process), $stdout, $stderr];
    }

    /** @return array<string, string> */
    private function resticEnv(): array
    {
        return ['RESTIC_REPOSITORY_FILE' => "$this->backups/repository", 'RESTIC_PASSWORD_FILE' => "$this->backups/password", 'TZ' => 'UTC'];
    }

    /**
     * restic itself, as the test's look into the backup repository.
     *
     * @param list<string> $arguments
     * @return array{int, string, string}
     */
    private function restic(array $arguments, ?string $cwd = null): array
    {
        $process = proc_open(['restic', '--no-cache', ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, $this->resticEnv() + getenv());
        self::assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        $exitCode = proc_close($process);
        self::assertSame(0, $exitCode, 'restic ' . implode(' ', $arguments) . ":\n$stdout$stderr");

        return [$exitCode, $stdout, $stderr];
    }

    /**
     * Earlier nights' snapshots, each backed up from a folder of its own at once, as restic allows.
     *
     * @param list<array{string, string}> $snapshots host and time of each
     */
    private function seedSnapshots(array $snapshots): void
    {
        $running = [];
        foreach ($snapshots as $i => [$host, $time]) {
            $folder = "$this->backups/night-$i";
            mkdir("$folder/media", 0777, true);
            file_put_contents("$folder/snapshot.zip", "night $i\n");
            $at = (new \DateTimeImmutable($time))->format('Y-m-d H:i:s');
            $process = proc_open(['restic', '--no-cache', 'backup', '-q', '--host', $host, '--tag', 'leporello', '--time', $at, 'snapshot.zip', 'media'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $folder, $this->resticEnv() + getenv());
            self::assertIsResource($process);
            $running[] = [$process, $pipes];
        }
        foreach ($running as [$process, $pipes]) {
            $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            self::assertSame(0, proc_close($process), (string) $output);
        }
    }

    /** @return list<array{short_id: string, hostname: string, tags: list<string>, time: string}> each snapshot in the backup repository, its time in UTC */
    private function snapshots(): array
    {
        $decoded = json_decode($this->restic(['snapshots', '--json'])[1], true);
        self::assertIsArray($decoded);
        $snapshots = [];
        foreach ($decoded as $snapshot) {
            self::assertIsArray($snapshot);
            self::assertIsString($snapshot['short_id']);
            self::assertIsString($snapshot['hostname']);
            self::assertIsString($snapshot['time']);
            $tags = $snapshot['tags'] ?? [];
            self::assertIsList($tags);
            self::assertContainsOnlyString($tags);
            $snapshots[] = [
                'short_id' => $snapshot['short_id'],
                'hostname' => $snapshot['hostname'],
                'tags' => $tags,
                'time' => (new \DateTimeImmutable($snapshot['time']))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            ];
        }

        return $snapshots;
    }

    /** @return list<string> the times of $host's snapshots, oldest first */
    private function snapshotTimes(string $host): array
    {
        $times = array_column(array_filter($this->snapshots(), static fn (array $snapshot): bool => $snapshot['hostname'] === $host), 'time');
        sort($times);

        return $times;
    }

    /** restic's own restore of $snapshot into a fresh folder, to see what the backup holds. */
    private function restored(string $snapshot): string
    {
        $target = "$this->backups/restored-" . bin2hex(random_bytes(4));
        $this->restic(['restore', $snapshot, '--target', $target]);

        return $target;
    }

    /** @return array<string, string> the bytes of each Snapshot entry the Site at $root has: Pages, pending, log, format and media records */
    private function snapshotFiles(string $root): array
    {
        $files = [];
        foreach ($this->tree("$root/content") as $path => $bytes) {
            if (preg_match('~(?:^|/)page\.json$|^\.changes/(?:format\.json|pending/|log/)~', $path) === 1) {
                $files["content/$path"] = $bytes;
            }
        }
        foreach ($this->tree("$root/media") as $path => $bytes) {
            if (basename($path) === 'media.json') {
                $files["media/$path"] = $bytes;
            }
        }
        ksort($files, SORT_STRING);

        return $files;
    }

    /** @return array<string, string> */
    private static function zipEntries(string $file): array
    {
        $zip = new \ZipArchive();
        self::assertTrue($zip->open($file, \ZipArchive::RDONLY));
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entries[(string) $zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
        }
        $zip->close();
        ksort($entries, SORT_STRING);

        return $entries;
    }

    /** @return array<string, string> SHA-256 of each file under media/, by path */
    private function mediaFiles(string $root): array
    {
        return array_map(static fn (string $bytes): string => hash('sha256', $bytes), is_dir("$root/media") ? $this->tree("$root/media") : []);
    }

    /** @return array<string, string> every file's bytes under $folder, by path, sorted */
    private function tree(string $folder, string $prefix = ''): array
    {
        $files = [];
        foreach (array_diff(scandir($folder) ?: [], ['.', '..']) as $entry) {
            $files += is_dir("$folder/$entry") ? $this->tree("$folder/$entry", "$prefix$entry/") : ["$prefix$entry" => (string) file_get_contents("$folder/$entry")];
        }
        ksort($files, SORT_STRING);

        return $files;
    }
}
