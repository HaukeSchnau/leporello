<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Seams 1 and 2: `leporello backup` without an address, the nightly job of a Site whose server lets nobody in
 * but over HTTPS, and the way back onto an empty webspace. The Site runs on PHP's built-in server, the backup
 * repository is a local one, and tests/fixtures/hosts/bad-line.php spoils the line between them.
 *
 * `restic` comes from the PATH, as on a CI runner.
 */
#[Group('apache')]
final class BackupHttpsTest extends TestCase
{
    use FirstAdmin;
    use PanelClient;
    use PausedPublish;
    use SecondFactorLogin;
    use SiteConfig;
    use TestFilms;
    use Webspace {
        setUp as private setUpWebspace;
        tearDown as private tearDownWebspace;
    }

    private const string HOME = 'pg_01JFQ9H0ME0000000000000000';
    private const string PDF = 'media/md_01JFQD00000000000000000000/0c57c5334ee55103.pdf';

    /** The Site's repository, where the nightly job runs. */
    private string $repository;

    /** The backup repository, and the files the job and the restore get their secrets from. */
    private string $backups;

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->configure(['trustedProxies' => ['127.0.0.1']]);
        $this->repository = "$this->site.repository";
        self::copyTree(__DIR__ . '/fixtures/site', $this->repository);
        $this->backups = "$this->site.backups";
        mkdir($this->backups);
        file_put_contents("$this->backups/repository", "$this->backups/repo\n");
        file_put_contents("$this->backups/password", "restic-Passwort\n");
        $this->restic(['init']);
        [$exitCode, $stdout] = $this->leporello(['backup:key', "$this->backups/key"]);
        self::assertSame(0, $exitCode, $stdout);
        [$exitCode, $stdout] = $this->leporello(['backup-token:create', 'nachts', self::stringAt(self::decode($stdout), 'publicKey')]);
        self::assertSame(0, $exitCode, $stdout);
        file_put_contents("$this->backups/token", self::stringAt(self::decode($stdout), 'secret') . "\n");
    }

    protected function tearDown(): void
    {
        foreach ([$this->repository ?? null, $this->backups ?? null] as $folder) {
            if ($folder !== null && is_dir($folder)) {
                self::removeTree($folder);
            }
        }
        $this->tearDownWebspace();
    }

    public function testAfterARestoreOntoAnEmptyWebspacePeopleLogInAsBeforeAndNothingIsMissing(): void
    {
        $this->createFirstAdmin(self::EMAIL, self::PASSWORD);
        $this->anna = $this->logIn();
        file_put_contents("$this->site/storage/smtp.json", '{"password":"Postfach"}');
        $this->plantSubmission('Gibt es Dinkelbrot?');
        $photo = $this->importPhoto();
        [$exitCode, $stdout] = $this->leporello(['media:replace', $photo, __DIR__ . '/fixtures/media/foto-neu.jpg']);
        self::assertSame(0, $exitCode, $stdout);
        $saved = $this->autosave(0, ['title' => 'Ein Entwurf']);
        self::assertSame(200, $saved['status'], $saved['body']);
        file_put_contents("$this->site/content/.changes/pruned-urls.json", '{"seq":0,"old":{}}');
        $before = $this->kept($this->site);

        $first = $this->backUp();
        self::assertSame([1, 1, [], []], [$first['accounts'], $first['submissions'], $first['damaged'], $first['unknown']]);
        self::assertSame($first['mirrored'], $first['fetched']);
        $second = $this->backUp();
        self::assertSame([0, 0, $first['mirrored']], [$second['fetched'], $second['bytes'], $second['mirrored']], 'What is here already does not travel again.');

        // The server is gone, and so is the job's machine: what is left is the code, restic and the private key.
        self::removeTree("$this->repository/storage");
        self::removeTree("$this->repository/content");
        self::removeTree("$this->repository/media");
        [$exitCode, $stdout, $stderr] = $this->inRepository(['restore'], ['LEPORELLO_BACKUP_KEY_FILE' => "$this->backups/key"]);
        self::assertSame(0, $exitCode, $stdout . $stderr);
        $private = self::decode($stdout)['private'];
        self::assertIsArray($private);
        self::assertSame([1, 1], [$private['accounts'], $private['submissions']]);
        $archive = "$this->repository/" . self::stringAt($private, 'archive');
        self::assertSame(0600, fileperms($archive) & 0777);
        self::assertDirectoryDoesNotExist("$this->repository/storage/accounts", 'Nobody\'s account lands among a developer\'s own.');

        foreach (['content', 'media', 'storage', 'cache'] as $folder) {
            self::removeTree("$this->site/$folder");
        }
        self::copyTree("$this->repository/content", "$this->site/content");
        self::copyTree("$this->repository/media", "$this->site/media");
        self::command(['tar', '-xzpf', $archive, '-C', $this->site]);
        self::assertSame([0700, 0600], [fileperms("$this->site/storage") & 0777, fileperms("$this->site/storage/smtp.json") & 0777]);
        self::assertSame($before, $this->kept($this->site), 'Content with drafts and history, every version of every file, accounts, submissions and settings.');

        $old = $this->request('GET', '/panel/api/session', ['Cookie' => $this->anna['cookie']]);
        self::assertSame(401, $old['status'], 'Sessions are left out on purpose.');
        $this->anna = $this->logIn();
        self::assertStringContainsString('Gibt es Dinkelbrot?', $this->api('GET', 'forms')['body']);
        self::assertSame([], $this->backUp()['damaged'], 'The nightly job goes on with the token it has.');
    }

    public function testWithoutThePrivateKeyTheRestComesBackAndTheWrongKeyChangesNothing(): void
    {
        $this->createFirstAdmin(self::EMAIL, self::PASSWORD);
        $this->backUp();
        $before = $this->kept($this->repository);
        file_put_contents("$this->repository/content/home/page.json", (string) file_get_contents("$this->site/content/home/page.json") . "\n");
        $changed = $this->kept($this->repository);

        [$exitCode, $stdout] = $this->leporello(['backup:key', "$this->backups/other-key"]);
        self::assertSame(0, $exitCode, $stdout);
        [$exitCode, $stdout] = $this->inRepository(['restore'], ['LEPORELLO_BACKUP_KEY_FILE' => "$this->backups/other-key"]);
        self::assertSame(1, $exitCode, $stdout);
        self::assertStringContainsString('do not open with this private key', $stdout);
        self::assertSame($changed, $this->kept($this->repository));

        [$exitCode, $stdout] = $this->inRepository(['restore']);
        self::assertSame(0, $exitCode, $stdout);
        self::assertStringContainsString('LEPORELLO_BACKUP_KEY_FILE', self::stringAt((array) self::decode($stdout)['private'], 'sealed'));
        self::assertSame($before, $this->kept($this->repository));
        self::assertSame([], glob("$this->repository/storage/restored/*"));
    }

    public function testALineThatBreaksOffOrChangesAByteCostsNothingButTime(): void
    {
        $this->importFilm();
        $total = array_sum(array_map(fn (string $path): int => (int) filesize("$this->site/$path"), array_keys($this->media($this->site))));
        foreach (['cut', 'flip'] as $fault) {
            foreach ([[1000, 1, 'start'], [(int) (2.5 * (1 << 20)), 2, 'files']] as [$at, $times, $step]) {
                $asked = substr_count($this->serverLog(), "/_leporello/backup/$step");

                $answer = $this->backUp($this->badLine($fault, $at, $times));

                self::assertSame($times + 1, substr_count($this->serverLog(), "/_leporello/backup/$step") - $asked, "Each $fault made the job ask again.");
                self::assertSame([$answer['mirrored'], $total], [$answer['fetched'], $answer['bytes']], 'No piece that arrived whole came twice.');
                self::assertSame($this->media($this->site), $this->media("$this->repository/storage/backup"));
                self::removeTree("$this->repository/storage/backup");
            }
        }
    }

    public function testAJobThatNeverGetsThroughStoresNothingAndTheNextOneGoesOnWhereItStopped(): void
    {
        $this->importFilm();
        // Too soon for the first piece of the film, whose folder comes last.
        [$exitCode, $stdout] = $this->job($this->badLine('cut', 900_000, 1000));
        self::assertSame(1, $exitCode, $stdout);
        self::assertStringContainsString('Nothing was stored. Missing: 1.', $stdout);
        self::assertStringNotContainsString('backstube-moewe.test', $this->restic(['snapshots', '--json']));
        self::assertFileDoesNotExist("$this->site/storage/state/backup.json");

        $answer = $this->backUp();

        self::assertSame(1, $answer['fetched']);
        self::assertSame($this->media($this->site), $this->media("$this->repository/storage/backup"));
        self::assertFileExists("$this->site/storage/state/backup.json");
    }

    public function testWhatHappensOnTheSiteMeanwhileLeavesABackupThatFitsTogether(): void
    {
        $photo = $this->importPhoto();
        [$exitCode, $stdout] = $this->leporello(['media:replace', $photo, __DIR__ . '/fixtures/media/foto-neu.jpg']);
        self::assertSame(0, $exitCode, $stdout);
        $publish = $this->startPublish('linked', self::HOME, 'title', 'Backstube Möwe – Brot & Kuchen', 'Willkommen am Hafen');
        // The job has its list, and then an old version it names is erased, and someone publishes and logs in.
        $trace = "$this->backups/trace";
        $job = proc_open([PHP_BINARY, dirname(__DIR__) . '/bin/leporello', 'backup'], [1 => ['file', "$this->backups/out", 'w'], 2 => ['file', $trace, 'w']], $pipes, $this->repository, ['LEPORELLO_TEST_PAUSE_AT' => 'backup-listed:6', 'LEPORELLO_TEST_TRACE' => '1'] + $this->env());
        self::assertIsResource($job);
        for ($until = microtime(true) + 60; !str_contains((string) file_get_contents($trace), ' backup-listed '); usleep(20_000)) {
            self::assertTrue(proc_get_status($job)['running'] && microtime(true) < $until, (string) file_get_contents("$this->backups/out"));
        }
        self::assertSame(0, proc_close($publish), 'The list waited for the Publish that was under way.');
        [$exitCode, $stdout] = $this->leporello(['redact', $photo, '$file', 'Löschantrag']);
        self::assertSame(0, $exitCode, $stdout);
        $this->createFirstAdmin(self::EMAIL, self::PASSWORD);
        $this->logIn();
        self::assertSame(0, proc_close($job), (string) file_get_contents("$this->backups/out"));

        $before = $this->kept($this->site);
        [$exitCode, $stdout] = $this->inRepository(['restore'], ['LEPORELLO_BACKUP_KEY_FILE' => "$this->backups/key"]);
        self::assertSame(0, $exitCode, $stdout);
        self::assertSame(array_filter($before, static fn (string $path): bool => !str_starts_with($path, 'storage/'), ARRAY_FILTER_USE_KEY), $this->kept($this->repository), 'The redaction and the Publish are in it, whole.');
        self::assertSame(1, ((array) self::decode($stdout)['private'])['accounts']);
    }

    public function testAFileThatIsDamagedOnTheWebspaceKeepsItsGoodCopyAndOneThatRotsHereIsFetchedAgain(): void
    {
        $photo = $this->importPhoto();
        $this->backUp();
        $good = $this->media("$this->repository/storage/backup");
        file_put_contents("$this->site/" . self::PDF, 'halb');
        $width = current(preg_grep("~\\Amedia/$photo/[0-9a-f]{16}-\\d+\\.webp\\z~", array_keys($good)) ?: []);
        self::assertIsString($width);
        $this->rot("$this->repository/storage/backup/$width");

        foreach (['mirror', null] as $night => $from) {
            [$exitCode, $stdout] = $this->job();
            self::assertSame(1, $exitCode, $stdout);
            $damaged = self::decode($stdout)['damaged'];
            self::assertIsArray($damaged);
            self::assertCount(1, $damaged);
            self::assertIsArray($damaged[0]);
            self::assertSame(self::PDF, $damaged[0]['file']);
            $from === null ? self::assertMatchesRegularExpression('/\A[0-9a-f]{8}\z/', self::stringAt($damaged[0], 'goodCopy')) : self::assertSame($from, $damaged[0]['goodCopy']);
            self::assertSame($good, $this->media("$this->repository/storage/backup"), "Night $night");
            // Without the folder from the night before, the good copy comes from restic.
            unlink("$this->repository/storage/backup/" . self::PDF);
        }
    }

    public function testAFileDamagedInTheBackupIsNamedAndNeverRestored(): void
    {
        $photo = $this->importPhoto();
        $this->backUp();
        $folder = "$this->repository/storage/backup";
        $width = current(preg_grep("~\\Amedia/$photo/[0-9a-f]{16}-\\d+\\.webp\\z~", array_keys($this->media($folder))) ?: []);
        self::assertIsString($width);
        $this->rot("$folder/$width");
        $this->restic(['backup', '-q', '--force', '--host', 'backstube-moewe.test', '--tag', 'leporello', 'snapshot.zip', 'private.sealed', 'files.json', 'media'], $folder);

        [$exitCode, $stdout] = $this->inRepository(['restore']);

        self::assertSame(1, $exitCode, $stdout);
        self::assertSame([$width], self::decode($stdout)['damaged']);
        self::assertFileDoesNotExist("$this->repository/$width");
    }

    public function testABackupSealedByAStrangerWritesNothingOutsideTheStorageItNames(): void
    {
        $this->backUp();
        $folder = "$this->repository/storage/backup";
        $zip = new \ZipArchive();
        $zip->open("$this->backups/evil.zip", \ZipArchive::CREATE);
        $zip->addFromString('../../site/config.php', '<?php evil();');
        $zip->close();
        // Whoever can write to the backup and knows the public key can seal.
        $secret = (string) base64_decode(strtr(substr(trim((string) file_get_contents("$this->backups/key")), strlen('leporello-backup-private-')), '-_', '+/'), true);
        self::assertSame(SODIUM_CRYPTO_BOX_SECRETKEYBYTES, strlen($secret));
        file_put_contents("$folder/private.sealed", sodium_crypto_box_seal((string) file_get_contents("$this->backups/evil.zip"), sodium_crypto_box_publickey_from_secretkey($secret)));
        $this->restic(['backup', '-q', '--host', 'backstube-moewe.test', '--tag', 'leporello', 'snapshot.zip', 'private.sealed', 'files.json', 'media'], $folder);
        $before = $this->kept($this->repository);

        [$exitCode, $stdout] = $this->inRepository(['restore'], ['LEPORELLO_BACKUP_KEY_FILE' => "$this->backups/key"]);

        self::assertSame(1, $exitCode, $stdout);
        self::assertStringContainsString('does not belong', $stdout);
        self::assertSame($before, $this->kept($this->repository));
        self::assertSame([], glob("$this->repository/storage/restored/*"));
    }

    public function testTheJobNamesWhatItNeedsAndPrintsNoSecret(): void
    {
        [$exitCode, $stdout] = $this->inRepository(['backup'], ['LEPORELLO_BACKUP_TOKEN_FILE' => '']);
        self::assertSame(1, $exitCode, $stdout);
        self::assertStringContainsString('LEPORELLO_BACKUP_TOKEN_FILE', $stdout);
        file_put_contents("$this->backups/wrong-token", "lpb_FALSCH\n");
        [$exitCode, $stdout] = $this->inRepository(['backup'], ['LEPORELLO_BACKUP_TOKEN_FILE' => "$this->backups/wrong-token"]);
        self::assertSame(1, $exitCode, $stdout);
        self::assertStringContainsString('unknown or revoked', $stdout);
        self::assertStringNotContainsString('lpb_FALSCH', $stdout);

        [, $stdout, $stderr] = $this->job();
        self::assertStringNotContainsString(trim((string) file_get_contents("$this->backups/token")), $stdout . $stderr);
        self::assertSame(0700, fileperms("$this->repository/storage/backup") & 0777);
    }

    /** @return array<mixed> what a job that went well answers */
    private function backUp(?string $address = null): array
    {
        [$exitCode, $stdout, $stderr] = $this->job($address);
        self::assertSame(0, $exitCode, $stdout . $stderr . $this->serverLog());

        return self::decode($stdout);
    }

    /** @return array{int, string, string} */
    private function job(?string $address = null): array
    {
        return $this->inRepository(['backup'], $address === null ? [] : ['LEPORELLO_TEST_SITE_ADDRESS' => $address]);
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $env
     * @return array{int, string, string}
     */
    private function inRepository(array $arguments, array $env = []): array
    {
        $process = proc_open([PHP_BINARY, dirname(__DIR__) . '/bin/leporello', ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->repository, $env + $this->env());
        self::assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);

        return [proc_close($process), $stdout, $stderr];
    }

    /** @return array<string, string> */
    private function env(): array
    {
        return [
            'LEPORELLO_BACKUP_TOKEN_FILE' => "$this->backups/token",
            'LEPORELLO_TEST_SITE_ADDRESS' => $this->address,
            'LEPORELLO_TEST_PHPSTAN' => 'skip',
            'RESTIC_REPOSITORY_FILE' => "$this->backups/repository",
            'RESTIC_PASSWORD_FILE' => "$this->backups/password",
            'RESTIC_CACHE_DIR' => "$this->backups/cache",
        ] + getenv();
    }

    /** @param list<string> $arguments */
    private function restic(array $arguments, ?string $cwd = null): string
    {
        return self::command(['restic', ...$arguments], $cwd, $this->env());
    }

    /**
     * @param list<string> $command
     * @param ?array<string, string> $env
     */
    private static function command(array $command, ?string $cwd = null, ?array $env = null): string
    {
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => STDERR], $pipes, $cwd, $env);
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        self::assertSame(0, proc_close($process), implode(' ', $command) . ": $output");

        return $output;
    }

    /** Starts a line that spoils $times answers at the byte $at, and says where it listens. */
    private function badLine(string $fault, int $at, int $times): string
    {
        $address = FreeAddress::next();
        $this->spawn([PHP_BINARY, __DIR__ . '/fixtures/hosts/bad-line.php', $address, $this->address, $fault, (string) $at, (string) $times], $this->serverLogFile());
        for ($until = microtime(true) + 10; ($socket = @stream_socket_client("tcp://$address", $code, $error, 1)) === false; usleep(20_000)) {
            self::assertLessThan($until, microtime(true), 'The bad line did not start.');
        }
        is_resource($socket) && fclose($socket);

        return $address;
    }

    private function plantSubmission(string $text): void
    {
        mkdir("$this->site/storage/forms/kontakt", 0777, true);
        file_put_contents("$this->site/storage/forms/kontakt/fs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z.json", json_encode(['id' => 'fs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z', 'path' => '/', 'receivedAt' => gmdate('Y-m-d\TH:i:s\Z'), 'fields' => ['nachricht' => $text], 'notified' => true]));
        file_put_contents("$this->site/storage/forms/kontakt/.retention.json", '{"days":90}');
    }

    /** A film of more than five pieces. */
    private function importFilm(): void
    {
        self::writeLongFilm("$this->backups/film.mp4", 6);
        [$exitCode, $stdout] = $this->leporello(['media:import', "$this->backups/film.mp4"]);
        self::assertSame(0, $exitCode, $stdout);
        $film = (glob("$this->site/media/md_*/*.mp4") ?: [])[0] ?? '';
        self::assertGreaterThan(5.5 * (1 << 20), filesize($film));
    }

    private function importPhoto(): string
    {
        [$exitCode, $stdout] = $this->leporello(['media:import', __DIR__ . '/fixtures/media/foto.jpg']);
        self::assertSame(0, $exitCode, $stdout);

        return self::stringAt(self::decode($stdout), 'media');
    }

    /** Changes one byte of $file and leaves its size and time as they are, as a failing disk does. */
    private function rot(string $file): void
    {
        $time = (int) filemtime($file);
        $bytes = (string) file_get_contents($file);
        $bytes[-1] = chr(ord($bytes[-1]) ^ 1);
        file_put_contents($file, $bytes);
        touch($file, $time);
    }

    /** @return array<string, string> the SHA-256 of each file of `media/` in $root but the records, by path */
    private function media(string $root): array
    {
        return array_filter($this->kept($root), static fn (string $path): bool => str_starts_with($path, 'media/') && basename($path) !== 'media.json', ARRAY_FILTER_USE_KEY);
    }

    /** @return array<string, string> the SHA-256 of each file that must outlive the server, by path: Content, media, and what of `storage/` is no session, counter or cache */
    private function kept(string $root): array
    {
        $files = [];
        foreach (['content', 'media', 'storage/accounts', 'storage/forms', 'storage/backup-tokens', 'storage/smtp.json'] as $kept) {
            $path = "$root/$kept";
            $found = is_dir($path) ? iterator_to_array(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS)), false) : (is_file($path) ? [new \SplFileInfo($path)] : []);
            foreach ($found as $file) {
                self::assertInstanceOf(\SplFileInfo::class, $file);
                $name = substr($file->getPathname(), strlen($root) + 1);
                if (preg_match('~/\.changes/(?:lock|tmp|old-urls)|/\.key\z|/\.limits\.json\z~', $name) !== 1) {
                    $files[$name] = (string) hash_file('sha256', $file->getPathname());
                }
            }
        }
        ksort($files, SORT_STRING);

        return $files;
    }
}
