<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Seams 1 and 2: `leporello deploy` in a client Site's repository, as its CI runs it after
 * `composer install --no-dev --classmap-authoritative`, uploads over a real SFTP server into an
 * empty docroot that Apache with PHP-FPM serves, with OPcache on and its timestamp checks off.
 *
 * The Site's `vendor/` is a real Composer install of this package from a path repository, so each
 * release carries its own copy of Leporello, as on a host.
 */
#[Group('apache')]
final class DeployTest extends TestCase
{
    use ApacheWebspace {
        tearDown as private tearDownWebspace;
    }
    use SftpServer;

    private const string ADMIN = 'inhaberin@backstube-moewe.test';
    private const string ADMIN_PASSWORD = 'Brötchen-um-sechs-Uhr';

    /** The password of the mailbox `site/config.php` names. */
    private const string MAILBOX_PASSWORD = 'Postfach-der-Backstube-7';

    /** The Site's deploy secret, which keys the token of the deploy endpoints. */
    private const string DEPLOY_SECRET = 'Deploy-Geheimnis-der-Backstube-Moewe-2026';

    /** The client Site's repository, where CI runs `leporello deploy`. `$this->site` is the docroot. */
    private string $repo;

    /** Files the Deploy reads its credentials from, as CI hands them over. */
    private string $secrets;

    /** How many releases this test made, so each one says which it is. */
    private int $edition = 0;

    protected function setUp(): void
    {
        $this->setUpFixtureSite();
        $this->repo = "$this->site.repo";
        rename($this->site, $this->repo);
        mkdir($this->site);
        $this->secrets = "$this->site.secrets";
        mkdir($this->secrets);
        file_put_contents("$this->secrets/admin-password", self::ADMIN_PASSWORD . "\n");
        file_put_contents("$this->secrets/smtp-password", self::MAILBOX_PASSWORD . "\n");
        file_put_contents("$this->secrets/deploy-secret", self::DEPLOY_SECRET . "\n");

        $this->installSite();
        $this->startSftp();
        $this->fpmSettings = ['opcache.enable' => '1', 'opcache.validate_timestamps' => '0'];
        $this->startApache();
    }

    protected function tearDown(): void
    {
        $this->stopSftp();
        foreach ([$this->repo ?? null, $this->secrets ?? null, isset($this->site) ? "$this->site.package" : null, isset($this->site) ? "$this->site.package.deps" : null] as $folder) {
            if ($folder !== null && is_dir($folder)) {
                self::removeTree($folder);
            }
        }
        $this->tearDownWebspace();
    }

    public function testTheFirstDeployInstallsTheSiteAndItsFirstAdmin(): void
    {
        [$exitCode, $stdout, $stderr] = $this->deploy();

        self::assertSame(0, $exitCode, $stdout . $stderr . $this->sftpLog());
        $result = self::deployed($stdout);
        self::assertTrue($result['installed']);
        $release = $result['release'];
        self::assertMatchesRegularExpression('/\A\d{8}-\d{6}-[0-9a-f]{7}\z/', $release);
        self::assertSame("00000001-$release", $result['pointer']);
        self::assertSame(['00000001-' . $release], self::names("$this->site/pointers"));
        self::assertSame([$release], self::names("$this->site/releases"));
        self::assertSame(200, $result['health']['status']);

        // The health check was the first PHP request, which wrote `.htaccess`, so the web root denies.
        self::assertFileExists("$this->site/.htaccess");
        $denied = $this->get('/content/home/page.json');
        self::assertSame(404, $denied['status']);
        self::assertStringNotContainsString('pg_', $denied['body']);
        $home = $this->get('/?fresh');
        self::assertSame(200, $home['status']);
        self::assertSame($release, $home['headers']['x-leporello-release'] ?? null);
        self::assertStringContainsString('Ausgabe 1', $home['body']);

        // Content and media came from the repository, once.
        self::assertSame($this->tree("$this->repo/content"), $this->tree("$this->site/content"));
        self::assertSame($this->tree("$this->repo/media"), $this->tree("$this->site/media"));

        // The first admin can log in, and the setup secret is used up.
        $login = $this->request('POST', '/panel/api/login', ['Content-Type' => 'application/json'], json_encode(['email' => self::ADMIN, 'password' => self::ADMIN_PASSWORD], JSON_THROW_ON_ERROR));
        self::assertSame(200, $login['status'], $login['body']);
        self::assertFileDoesNotExist("$this->site/storage/setup.json");
        self::assertSame(self::ADMIN, $result['firstAdmin']);

        // The mailbox's password came from its file into storage/, where only the Site's user reads it.
        self::assertSame('storage/smtp.json', $result['smtpPassword']);
        self::assertSame(0600, fileperms("$this->site/storage/smtp.json") & 0777);
        self::assertSame(['password' => self::MAILBOX_PASSWORD], json_decode((string) file_get_contents("$this->site/storage/smtp.json"), true));

        // The deploy secret came along too, for the deploy endpoints of the next release.
        self::assertSame(0600, fileperms("$this->site/storage/deploy.json") & 0777);
        self::assertSame(['secret' => self::DEPLOY_SECRET], json_decode((string) file_get_contents("$this->site/storage/deploy.json"), true));

        // The install ran the doctor check as that admin, so the Site knows its lock.
        self::assertFileExists("$this->site/storage/doctor/report.json");
        self::assertContains($result['doctor']['lock'] ?? null, ['flock', 'mkdir']);

        // No credential was printed or logged anywhere.
        $this->assertNoSecretIn($stdout . $stderr . $this->serverLog() . $this->sftpLog());
    }

    public function testADeployNeverTouchesContentMediaOrTheChangeLog(): void
    {
        self::assertSame(0, $this->deploy()[0]);
        // The live Site moves on: a Change set goes live on the webspace, and the repository's
        // Content, which a deploy must not upload again, differs from it.
        $this->publishOnTheWebspace();
        file_put_contents("$this->repo/content/home/page.json", str_replace('Backstube', 'Bäckerei', (string) file_get_contents("$this->repo/content/home/page.json")));
        $before = [$this->tree("$this->site/content"), $this->tree("$this->site/media"), $this->tree("$this->site/storage")];
        $first = preg_match('~href="(/assets/[^"]+\.css)"~', $this->get('/?fresh')['body'], $link) === 1 ? $link[1] : self::fail('The page links no stylesheet.');

        for ($i = 0; $i < 4; $i++) {
            $this->nextEdition();
            [$exitCode, $stdout, $stderr] = $this->deploy();
            self::assertSame(0, $exitCode, $stdout . $stderr);
            self::assertFalse(self::deployed($stdout)['installed']);
            // Each Deploy checked its release before the switch. Without a format step, it took no snapshot and migrated nothing.
            $result = self::decode($stdout);
            self::assertIsArray($result['preflight']);
            self::assertTrue($result['preflight']['ok']);
            self::assertSame([null, null], [$result['snapshot'], $result['migration']]);
            self::assertSame($before, [$this->tree("$this->site/content"), $this->tree("$this->site/media"), $this->tree("$this->site/storage")]);
            // A page the first release rendered still gets its stylesheet while that release is kept.
            self::assertSame($i < 2 ? 200 : 404, $this->get($first)['status'], "after deploy $i");
        }

        // The last 3 releases stay, and one pointer names the newest.
        $releases = self::names("$this->site/releases");
        self::assertCount(3, $releases);
        $live = self::deployed($stdout)['release'];
        self::assertSame(['00000005-' . $live], self::names("$this->site/pointers"));
        self::assertSame($live, end($releases));
        self::assertStringContainsString('Ausgabe 5', $this->get('/?fresh')['body']);
    }

    public function testHammeringTheSiteThroughSwitchesGivesNoMixedOrFailedResponse(): void
    {
        [$exitCode, $stdout] = $this->deploy();
        self::assertSame(0, $exitCode, $stdout);
        $releases = [self::deployed($stdout)['release'] => 1];
        // Fill the cache, so visitors also get pages Apache serves without PHP, as on a live Site.
        foreach (['/', '/backstube/', '/kontakt/'] as $path) {
            self::assertSame(200, $this->get($path)['status']);
        }

        $hammer = new Hammer($this->address, 'backstube-moewe.test', ['/', '/backstube/', '/kontakt/', '/?q', '/backstube/?q']);
        for ($i = 0; $i < 6; $i++) {
            $this->nextEdition();
            $deploy = $this->startDeploy();
            $hammer->runWhile(static fn (): bool => proc_get_status($deploy['process'])['running']);
            [$exitCode, $stdout] = self::finish($deploy);
            self::assertSame(0, $exitCode, $stdout);
            $releases[self::deployed($stdout)['release']] = $this->edition;
        }
        $hammer->runFor(1.0);

        $report = $hammer->report($releases);
        self::assertSame([], $report['failed'], json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        self::assertSame([], $report['mixed'], json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        self::assertGreaterThan(500, $report['pages']);
        // Visitors got pages from PHP across at least 4 releases, so the switches happened under load.
        self::assertGreaterThanOrEqual(4, count($report['servedBy']), json_encode($report, JSON_THROW_ON_ERROR));

        // OPcache is on and never checks timestamps: a file changed in place keeps its old code. A
        // new release reaches visitors anyway, because its files have new paths.
        $live = array_key_last($releases);
        $layout = "$this->site/releases/$live/site/layout.php";
        file_put_contents($layout, str_replace('Ausgabe 7', 'Ausgabe 99', (string) file_get_contents($layout)));
        self::assertStringContainsString('Ausgabe 7', $this->get('/?after')['body']);
    }

    public function testAPasswordFromTheEnvironmentLogsInAndIsNeverShown(): void
    {
        [$exitCode, $stdout, $stderr] = $this->deploy(['LEPORELLO_SFTP_KEY_FILE' => null, 'LEPORELLO_SFTP_PASSWORD_FILE' => "$this->sftpRun/password"]);

        self::assertSame(0, $exitCode, $stdout . $stderr . $this->sftpLog());
        self::assertStringContainsString('Accepted password for', $this->sftpLog());
        $this->assertNoSecretIn($stdout . $stderr . $this->serverLog() . $this->sftpLog());
    }

    public function testTheMailboxPasswordIsNeededOnlyUntilTheWebspaceStoresIt(): void
    {
        [$exitCode, $stdout] = $this->deploy(['LEPORELLO_SMTP_PASSWORD_FILE' => null]);

        self::assertSame(1, $exitCode, $stdout);
        self::assertStringContainsString('LEPORELLO_SMTP_PASSWORD_FILE', self::error($stdout));
        self::assertSame([], self::names($this->site));

        self::assertSame(0, $this->deploy()[0]);
        $stored = (string) file_get_contents("$this->site/storage/smtp.json");
        $this->nextEdition();
        [$exitCode, $stdout, $stderr] = $this->deploy(['LEPORELLO_SMTP_PASSWORD_FILE' => null]);

        self::assertSame(0, $exitCode, $stdout . $stderr);
        self::assertNull(self::deployed($stdout)['smtpPassword']);
        self::assertSame($stored, (string) file_get_contents("$this->site/storage/smtp.json"));
    }

    public function testTheDeploySecretIsNeededBeforeAnyUpload(): void
    {
        [$exitCode, $stdout] = $this->deploy(['LEPORELLO_DEPLOY_SECRET_FILE' => null]);

        self::assertSame(1, $exitCode, $stdout);
        self::assertStringContainsString('LEPORELLO_DEPLOY_SECRET_FILE', self::error($stdout));
        self::assertSame([], self::names($this->site));
    }

    public function testAnUnknownHostKeyStopsTheDeployBeforeAnyUpload(): void
    {
        $other = explode(' ', trim((string) file_get_contents("$this->sftpRun/other_key.pub")));
        [$host, $port] = explode(':', $this->sftpAddress);
        file_put_contents("$this->sftpRun/known_hosts", "[$host]:$port $other[0] $other[1]\n");

        [$exitCode, $stdout] = $this->deploy();

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('host key', self::error($stdout));
        self::assertSame([], self::names($this->site));
    }

    public function testAFailedHealthCheckPointsBackToTheReleaseBefore(): void
    {
        self::assertSame(0, $this->deploy()[0]);
        $before = self::names("$this->site/releases")[0];
        // A Site that renders fine in CI but not on the host, where the release has no .git, and
        // whose preflight passes, since a preflight renders nothing.
        $this->nextEdition();
        $this->edit('site/layout.php', '<main>', '<main><?php if (!is_dir(dirname(__DIR__) . "/.git")) { throw new \RuntimeException("Nur auf dem Host"); } ?>');

        [$exitCode, $stdout] = $this->deploy();

        self::assertSame(1, $exitCode, $stdout);
        self::assertStringContainsString('health check', self::error($stdout));
        $pointers = self::names("$this->site/pointers");
        self::assertSame("00000003-$before", end($pointers));
        $home = $this->get('/?fresh');
        self::assertSame($before, $home['headers']['x-leporello-release'] ?? null);
        self::assertStringContainsString('Ausgabe 1', $home['body']);
    }

    public function testAReleaseTheHostRefusesStopsAtItsPreflight(): void
    {
        self::assertSame(0, $this->deploy()[0]);
        $before = self::names("$this->site/releases")[0];
        // A Site that renders fine in CI but that the host refuses: the new host is not served yet.
        $this->nextEdition();
        $this->edit('site/config.php', "'hosts' => ['backstube-moewe.test']", "'hosts' => ['neu.backstube-moewe.test']");

        [$exitCode, $stdout] = $this->deploy();

        self::assertSame(1, $exitCode, $stdout);
        self::assertStringContainsString('preflight', self::error($stdout));
        self::assertStringContainsString("Release $before keeps serving", self::error($stdout));
        self::assertSame(["00000001-$before"], self::names("$this->site/pointers"));
        $home = $this->get('/?fresh');
        self::assertSame($before, $home['headers']['x-leporello-release'] ?? null);
        self::assertStringContainsString('Ausgabe 1', $home['body']);
    }

    public function testAVendorInstalledWithDevPackagesIsRefused(): void
    {
        $this->composer(['install', '--classmap-authoritative']);

        [$exitCode, $stdout] = $this->deploy();

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('composer install --no-dev --classmap-authoritative', self::error($stdout));
        self::assertSame([], self::names($this->site));
    }

    public function testACandidateWithAMigrationThatThrowsStopsBeforeTheSwitchAndTheLiveReleaseKeepsServing(): void
    {
        [$exitCode, $stdout] = $this->deploy();
        self::assertSame(0, $exitCode, $stdout);
        $live = self::deployed($stdout)['release'];
        $content = $this->tree("$this->site/content");
        $this->nextEdition();
        $this->shipMigrations('throwing');

        [$exitCode, $stdout, $stderr] = $this->deploy();

        self::assertSame(1, $exitCode, $stdout . $stderr);
        self::assertStringContainsString("Release $live keeps serving", self::error($stdout));
        $report = self::decode($stdout)['preflight'] ?? null;
        self::assertIsArray($report, $stdout);
        $candidate = $report['release'];
        self::assertIsString($candidate);
        self::assertNotSame($live, $candidate);
        self::assertFalse($report['ok']);
        self::assertIsArray($report['checks']);
        self::assertIsArray($report['checks']['migrations']);
        self::assertStringContainsString('the migration cannot read this Termin', (string) json_encode($report['checks']['migrations']['error'] ?? null));

        // No switch: one pointer, to the live release, which still answers. The candidate stays uploaded
        // so the host can run its preflight again, and it is no candidate any more.
        self::assertSame(["00000001-$live"], self::names("$this->site/pointers"));
        self::assertSame([], self::names("$this->site/candidates"));
        self::assertContains($candidate, self::names("$this->site/releases"));
        $home = $this->get('/?fresh');
        self::assertSame($live, $home['headers']['x-leporello-release'] ?? null);
        self::assertStringContainsString('Ausgabe 1', $home['body']);
        self::assertSame($content, $this->tree("$this->site/content"));
        self::assertDirectoryDoesNotExist("$this->site/storage/snapshots");
    }

    public function testADeployWithAFormatStepTakesASnapshotSwitchesThenMigratesThroughTheEndpoint(): void
    {
        self::assertSame(0, $this->deploy()[0]);
        $home = (string) file_get_contents("$this->site/content/home/page.json");
        $this->nextEdition();
        $this->shipMigrations('identity');

        [$exitCode, $stdout, $stderr] = $this->deploy();

        self::assertSame(0, $exitCode, $stdout . $stderr);
        $result = self::decode($stdout);
        $id = $result['release'];
        self::assertIsString($id);
        self::assertSame("00000002-$id", $result['pointer']);
        self::assertSame($id, $this->get('/?fresh')['headers']['x-leporello-release'] ?? null);

        // The snapshot holds the Content as it was before the step.
        self::assertSame("storage/snapshots/$id.zip", $result['snapshot']);
        $zip = new \ZipArchive();
        self::assertTrue($zip->open("$this->site/storage/snapshots/$id.zip"));
        self::assertSame($home, $zip->getFromName('content/home/page.json'));
        self::assertSame(1, self::decode((string) $zip->getFromName('content/.changes/format.json'))['format']);
        $zip->close();

        // The migration ran through the endpoint: it answered the step, so no visitor's request had run it.
        self::assertIsArray($result['migration']);
        self::assertSame(2, $result['migration']['format']);
        self::assertIsArray($result['migration']['steps']);
        self::assertIsArray($result['migration']['steps'][0]);
        self::assertSame([1, 2], [$result['migration']['steps'][0]['from'], $result['migration']['steps'][0]['to']]);
        self::assertSame(2, self::decode((string) file_get_contents("$this->site/content/.changes/format.json"))['format']);
        self::assertStringContainsString('"format": 2', (string) file_get_contents("$this->site/content/home/page.json"));

        // In that order. The endpoint migrates only on the live release, so the switch came before it.
        $steps = [];
        foreach ($this->accessLog() as $line) {
            if (str_contains($line, ' /_leporello/deploy/')) {
                $steps[] = implode(' ', array_slice(explode(' ', $line), 0, 3));
            }
        }
        self::assertSame(['POST /_leporello/deploy/preflight 200', 'POST /_leporello/deploy/snapshot 200', 'POST /_leporello/deploy/migrate 200'], $steps);
    }

    public function testPreflightOnAHostWithSshRunsTheSameChecks(): void
    {
        $this->stopSftp();
        $this->startSftp(shell: true);
        [$exitCode, $stdout] = $this->deploy();
        self::assertSame(0, $exitCode, $stdout);
        $live = self::deployed($stdout)['release'];
        $this->nextEdition();
        $this->shipMigrations('throwing');
        [$exitCode, $stdout] = $this->deploy();
        self::assertSame(1, $exitCode, $stdout);
        $overHttps = self::decode($stdout)['preflight'] ?? null;
        self::assertIsArray($overHttps);
        $candidate = $overHttps['release'];
        self::assertIsString($candidate);

        [$exitCode, $stdout, $stderr] = $this->ssh('cd ' . escapeshellarg($this->site) . ' && ' . escapeshellarg(PHP_BINARY) . " releases/$candidate/vendor/bin/leporello preflight");

        self::assertSame(1, $exitCode, $stdout . $stderr . $this->sftpLog());
        self::assertSame($overHttps, self::decode($stdout));

        [$exitCode, $stdout, $stderr] = $this->ssh('cd ' . escapeshellarg($this->site) . ' && ' . escapeshellarg(PHP_BINARY) . " releases/$live/vendor/bin/leporello preflight");

        self::assertSame(0, $exitCode, $stdout . $stderr);
        $report = self::decode($stdout);
        self::assertSame([$live, true], [$report['release'], $report['ok']]);
        self::assertIsArray($report['checks']);
        self::assertSame(['ok' => true, 'steps' => []], $report['checks']['migrations']);
    }

    public function testATemplateThatThrowsIsRefusedBeforeAnyUpload(): void
    {
        $this->edit('site/layout.php', '<main>', '<main><?php throw new \RuntimeException("Kaputt") ?>');

        [$exitCode, $stdout] = $this->deploy();

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('Kaputt', $stdout);
        self::assertSame([], self::names($this->site));
    }

    /**
     * Makes the repository a client Site: a git repository whose `composer.json` requires this
     * package, installed as CI installs it. Its layout names the release, so a response says which
     * release rendered it.
     */
    private function installSite(): void
    {
        $package = "$this->site.package";
        foreach (['bin', 'src', 'webspace'] as $folder) {
            self::copyTree(dirname(__DIR__) . "/$folder", "$package/$folder");
        }
        $manifest = json_decode((string) file_get_contents(dirname(__DIR__) . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($manifest);
        unset($manifest['require-dev'], $manifest['autoload-dev']);
        file_put_contents("$package/composer.json", json_encode(['version' => '1.0.0'] + $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $repositories = [['packagist.org' => false], ['type' => 'path', 'url' => $package, 'options' => ['symlink' => false]]];
        // The tests run offline, so the package's own dependencies come from this checkout's vendor/, at their locked versions.
        $lock = json_decode((string) file_get_contents(dirname(__DIR__) . '/composer.lock'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($lock);
        foreach (is_array($lock['packages'] ?? null) ? $lock['packages'] : [] as $dependency) {
            self::assertIsArray($dependency);
            self::assertIsString($dependency['name'] ?? null);
            self::assertIsString($dependency['version'] ?? null);
            $copy = "$package.deps/{$dependency['name']}";
            self::copyTree(dirname(__DIR__) . "/vendor/{$dependency['name']}", $copy);
            $own = json_decode((string) file_get_contents("$copy/composer.json"), true, flags: JSON_THROW_ON_ERROR);
            self::assertIsArray($own);
            file_put_contents("$copy/composer.json", json_encode(['version' => $dependency['version']] + $own, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            $repositories[] = ['type' => 'path', 'url' => $copy, 'options' => ['symlink' => false]];
        }
        file_put_contents("$this->repo/composer.json", json_encode([
            'name' => 'backstube-moewe/website',
            'require' => ['leporello/cms' => '^1.0'],
            'repositories' => $repositories,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        file_put_contents("$this->repo/.gitignore", "/vendor/\n/build/\n/storage/\n");
        $this->composer(['install', '--no-dev', '--classmap-authoritative']);

        $this->git(['init', '-q', '-b', 'main']);
        $this->nextEdition();
    }

    /** Changes the Site so its next release says it is the next one: in its layout and in its CSS. */
    private function nextEdition(): void
    {
        $previous = $this->edition++;
        $this->edit('site/layout.php', $previous === 0 ? '<footer>Backstube Möwe</footer>' : "<footer>Backstube Möwe, Ausgabe $previous</footer>", "<footer>Backstube Möwe, Ausgabe $this->edition</footer>");
        $this->edit('site/theme.css', $previous === 0 ? '--radius: 16px;' : '--radius: ' . (16 + $previous) . 'px;', '--radius: ' . (16 + $this->edition) . 'px;');
        // Two releases in one second differ by their commit.
        sleep($previous === 0 ? 0 : 1);
    }

    /** Ships the fixture's content format steps with the package the next release installs, as a new version of it would. */
    private function shipMigrations(string $fixture): void
    {
        self::copyTree(__DIR__ . "/fixtures/migrations/$fixture", "$this->repo/vendor/leporello/cms/migrations");
    }

    private function edit(string $path, string $search, string $replace): void
    {
        $file = "$this->repo/$path";
        $bytes = (string) file_get_contents($file);
        self::assertStringContainsString($search, $bytes, $path);
        file_put_contents($file, str_replace($search, $replace, $bytes));
        $this->git(['add', '-A']);
        $this->git(['-c', 'user.name=CI', '-c', 'user.email=ci@backstube-moewe.test', 'commit', '-q', '-m', "Ausgabe $this->edition"]);
    }

    /**
     * @param array<string, string|null> $env added to the CI environment, or taken out with null
     * @return array{int, string, string}
     */
    private function deploy(array $env = []): array
    {
        return self::finish($this->startDeploy($env));
    }

    /**
     * `vendor/bin/leporello deploy <target>` in the repository, with the credentials as CI hands
     * them over: in files whose paths the environment names.
     *
     * @param array<string, string|null> $env
     * @return array{process: resource, pipes: array<int, resource>}
     */
    private function startDeploy(array $env = []): array
    {
        $environment = array_filter($env + [
            'LEPORELLO_SFTP_KEY_FILE' => "$this->sftpRun/client_key",
            'LEPORELLO_SFTP_KNOWN_HOSTS_FILE' => "$this->sftpRun/known_hosts",
            'LEPORELLO_ADMIN_EMAIL' => self::ADMIN,
            'LEPORELLO_ADMIN_PASSWORD_FILE' => "$this->secrets/admin-password",
            'LEPORELLO_SMTP_PASSWORD_FILE' => "$this->secrets/smtp-password",
            'LEPORELLO_DEPLOY_SECRET_FILE' => "$this->secrets/deploy-secret",
            'LEPORELLO_TEST_SITE_ADDRESS' => $this->address,
        ] + getenv(), static fn (?string $value): bool => $value !== null);
        $process = proc_open([PHP_BINARY, "$this->repo/vendor/bin/leporello", 'deploy', $this->sftpTarget()], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->repo, $environment);
        self::assertIsResource($process);

        return ['process' => $process, 'pipes' => $pipes];
    }

    /**
     * @param array{process: resource, pipes: array<int, resource>} $deploy
     * @return array{int, string, string}
     */
    private static function finish(array $deploy): array
    {
        $stdout = (string) stream_get_contents($deploy['pipes'][1]);
        $stderr = (string) stream_get_contents($deploy['pipes'][2]);

        return [proc_close($deploy['process']), $stdout, $stderr];
    }

    /** Publishes a Change set on the webspace, as an editor in the panel would. */
    private function publishOnTheWebspace(): void
    {
        $id = 'cs_01JFQZ0000000000000000DEP0';
        is_dir("$this->site/content/.changes/pending") || mkdir("$this->site/content/.changes/pending");
        file_put_contents("$this->site/content/.changes/pending/$id.json", json_encode([
            'id' => $id,
            'status' => 'approved',
            'format' => 1,
            'author' => 'user:anna',
            'changes' => [['page' => 'pg_01JFQ9H0ME0000000000000000', 'field' => 'title', 'lang' => 'de', 'before' => 'Backstube Möwe – Brot & Kuchen', 'after' => 'Live geändert']],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        [$exitCode, $stdout] = $this->leporello(['publish', $id]);
        self::assertSame(0, $exitCode, $stdout);
    }

    /** @param list<string> $arguments */
    private function composer(array $arguments): void
    {
        $this->runIn(['composer', ...$arguments, '--no-interaction', '--quiet'], ['COMPOSER_HOME' => "$this->repo.composer"]);
    }

    /** @param list<string> $arguments */
    private function git(array $arguments): void
    {
        $this->runIn(['git', ...$arguments]);
    }

    /**
     * @param list<string> $command
     * @param array<string, string> $env
     */
    private function runIn(array $command, array $env = []): void
    {
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->repo, $env + getenv());
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        self::assertSame(0, proc_close($process), implode(' ', $command) . ":\n$output");
    }

    /** Apache in front of PHP-FPM on the empty docroot, without the first request ApacheWebspace makes. */
    private function startApache(): void
    {
        $httpd = getenv('LEPORELLO_TEST_HTTPD');
        if ($httpd === false || !is_executable($httpd)) {
            self::markTestSkipped('Set LEPORELLO_TEST_HTTPD to an Apache httpd binary.');
        }
        $fastCgi = $this->startFpm();
        $this->address = self::freeAddress();
        file_put_contents($this->serverRun() . '/httpd.conf', $this->httpdConf(dirname($httpd, 2), $this->serverRun(), $fastCgi));
        $this->spawn([$httpd, '-f', $this->serverRun() . '/httpd.conf', '-DFOREGROUND'], $this->serverRun() . '/server.out');
        $this->awaitServer();
    }

    private function assertNoSecretIn(string $text): void
    {
        foreach ([self::ADMIN_PASSWORD, self::MAILBOX_PASSWORD, self::DEPLOY_SECRET, self::SFTP_PASSWORD, trim((string) file_get_contents("$this->sftpRun/client_key"))] as $secret) {
            self::assertStringNotContainsString($secret, $text);
        }
        foreach (explode("\n", (string) file_get_contents("$this->sftpRun/client_key")) as $line) {
            if (strlen($line) > 40 && !str_starts_with($line, '-----')) {
                self::assertStringNotContainsString($line, $text);
            }
        }
    }

    /**
     * The JSON a Deploy printed.
     *
     * @return array{release: string, pointer: string, installed: bool, firstAdmin: ?string, smtpPassword: ?string, health: array{status: int}, doctor: ?array{lock: string, notOk: list<string>}, kept: list<string>, pruned: list<string>}
     */
    private static function deployed(string $stdout): array
    {
        $result = self::decode($stdout);
        self::assertIsString($result['release'] ?? null, $stdout);
        self::assertIsString($result['pointer'] ?? null);
        self::assertIsBool($result['installed'] ?? null);
        self::assertIsArray($result['health'] ?? null);
        self::assertIsInt($result['health']['status'] ?? null);

        /** @var array{release: string, pointer: string, installed: bool, firstAdmin: ?string, smtpPassword: ?string, health: array{status: int}, doctor: ?array{lock: string, notOk: list<string>}, kept: list<string>, pruned: list<string>} $result checked above as far as the tests read it */
        return $result;
    }

    /** What a failed Deploy printed as its error. */
    private static function error(string $stdout): string
    {
        $error = self::decode($stdout)['error'] ?? null;
        self::assertIsString($error, $stdout);

        return $error;
    }

    /** @return list<string> the folder's entries, sorted */
    private static function names(string $folder): array
    {
        $names = array_values(array_diff(scandir($folder) ?: [], ['.', '..']));
        sort($names);

        return $names;
    }

    /** @return array<string, string> every file below $folder by its path, as a hash of its bytes */
    private function tree(string $folder): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            $files[substr($file->getPathname(), strlen($folder))] = (string) hash_file('sha256', $file->getPathname());
        }
        ksort($files);

        return $files;
    }
}
