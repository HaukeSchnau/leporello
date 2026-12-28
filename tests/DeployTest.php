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
    use SiteParts;

    private const string ADMIN = 'inhaberin@backstube-moewe.test';
    private const string ADMIN_PASSWORD = 'Brötchen-um-sechs-Uhr';

    /** The password of the mailbox `site/config.php` names. */
    private const string MAILBOX_PASSWORD = 'Postfach-der-Backstube-7';

    /** The Site's deploy secret, which keys the token of the deploy endpoints. */
    private const string DEPLOY_SECRET = 'Deploy-Geheimnis-der-Backstube-Moewe-2026';

    private const string HOME = 'pg_01JFQ9H0ME0000000000000000';
    private const string HOME_TITLE = 'Backstube Möwe – Brot & Kuchen';
    private const string KONTAKT = 'pg_01JFQ9K0NTAKT0000000000000';
    private const string EDIT = 'cs_01JFQZ0000000000000000RB01';
    private const string DRAFT = 'cs_01JFQZ0000000000000000RB02';

    /** The client Site's repository, where CI runs `leporello deploy`. `$this->site` is the docroot. */
    private string $repo;

    /** Files the Deploy reads its credentials from, as CI hands them over. */
    private string $secrets;

    /** How many releases this test made, so each one says which it is. */
    private int $edition = 0;

    protected function setUp(): void
    {
        $this->setUpFixtureSite();
        // The package these tests install ships no content format step until shipMigrations() adds some.
        $this->toFormat1();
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
        self::addParts($this->repo);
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
        self::assertShowsParts($this->get('/backstube/')['body']);
        self::assertSame(self::SCRIPT, $this->get('/assets/' . self::hashed('held', self::SCRIPT, 'js'))['body']);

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

    public function testAReleaseWithThousandsOfFilesArrivesWholeAndIsDeletedWhole(): void
    {
        $folder = "$this->site.repo/site/daten";
        mkdir($folder);
        for ($i = 0; $i < 2000; $i++) {
            file_put_contents(sprintf('%s/%s-%04d.txt', $folder, str_repeat('lang', 20), $i), (string) $i);
        }

        $first = $this->deployRelease();
        self::assertCount(2000, glob("$this->site/releases/$first/site/daten/*.txt") ?: []);
        self::removeTree($folder);
        // Three releases stay. Deleting the first takes a command for each file, and sftp prints each one it
        // gets, so its input and its output both pass the 64 KB a pipe holds.
        for ($i = 0; $i < 3; $i++) {
            $this->deployRelease();
        }

        self::assertDirectoryDoesNotExist("$this->site/releases/$first");
    }

    public function testADeployNeverTouchesContentMediaOrTheChangeLog(): void
    {
        self::assertSame(0, $this->deploy()[0]);
        // The live Site moves on: a Change set goes live on the webspace, and the repository's
        // Content, which a deploy must not upload again, differs from it.
        $this->publishOnTheWebspace();
        file_put_contents("$this->repo/content/home/page.json", str_replace('Backstube', 'Bäckerei', (string) file_get_contents("$this->repo/content/home/page.json")));
        // Each release writes its own name into search/release once it saw the search index up to date.
        $all = fn (): array => [$this->tree("$this->site/content"), $this->tree("$this->site/media"), array_diff_key($this->tree("$this->site/storage"), ['/search/release' => true])];
        $before = $all();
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
            self::assertSame($before, $all());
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

    public function testAFirstDeployWhoseHostDoesNotApplyTheRulesSaysThatTheRulesAreTheProblem(): void
    {
        // A host that never reads `.htaccess`, so only /index.php reaches the release.
        $this->restartApacheWith("DirectoryIndex disabled\n<Directory $this->site>\nAllowOverride None\n</Directory>");

        [$exitCode, $stdout] = $this->deploy();

        self::assertSame(1, $exitCode, $stdout);
        self::assertMatchesRegularExpression('/The health check got 40[34] .* The release does answer at \/index\.php, .*the host\'s rewrite rules are the problem/', self::error($stdout));
    }

    public function testADeployThatAnswersOnlyRequestsWithAQueryStringFailsItsHealthCheck(): void
    {
        // Such as rules that lose a visitor's request on the way through the HTML cache.
        $this->restartApacheWith('<If "%{QUERY_STRING} == \'\' && %{REQUEST_URI} == \'/\'">' . "\nRequire all denied\n</If>");

        [$exitCode, $stdout] = $this->deploy();

        self::assertSame(1, $exitCode, $stdout);
        self::assertStringContainsString('The health check got 403', self::error($stdout));
    }

    public function testAFirstDeployOfASiteThatFailsOnTheHostDoesNotBlameTheRules(): void
    {
        $this->edit('site/layout.php', '<main>', '<main><?php if (!is_dir(dirname(__DIR__) . "/.git")) { throw new \RuntimeException("Nur auf dem Host"); } ?>');

        [$exitCode, $stdout] = $this->deploy();

        self::assertSame(1, $exitCode, $stdout);
        self::assertStringContainsString('The health check got 500', self::error($stdout));
        self::assertStringNotContainsString('rewrite rules', self::error($stdout));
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
        self::assertSame(['POST /_leporello/deploy/doctor 200', 'POST /_leporello/deploy/preflight 200', 'POST /_leporello/deploy/snapshot 200', 'POST /_leporello/deploy/migrate 200'], $this->deploySteps());
    }

    public function testRollbackPointsTheSiteAtTheReleaseBefore(): void
    {
        [$exitCode, $stdout] = $this->deploy();
        self::assertSame(0, $exitCode, $stdout);
        $first = self::deployed($stdout)['release'];
        $this->nextEdition();
        [$exitCode, $stdout] = $this->deploy();
        self::assertSame(0, $exitCode, $stdout);
        $second = self::deployed($stdout)['release'];
        // Visitors have the second release's pages in the cache, which Apache serves without PHP.
        self::assertStringContainsString('Ausgabe 2', $this->get('/')['body']);

        [$exitCode, $stdout, $stderr] = $this->rollback();

        self::assertSame(0, $exitCode, $stdout . $stderr);
        $result = self::decode($stdout);
        self::assertSame([$first, $second, "00000003-$first"], [$result['release'] ?? null, $result['from'] ?? null, $result['pointer'] ?? null]);
        self::assertSame(['migration' => null, 'restored' => null, 'replaced' => null], array_intersect_key($result, ['migration' => 0, 'restored' => 0, 'replaced' => 0]));
        self::assertSame(["00000003-$first"], self::names("$this->site/pointers"));
        self::assertSame([], self::names("$this->site/candidates"));
        $home = $this->get('/?fresh');
        self::assertSame($first, $home['headers']['x-leporello-release'] ?? null);
        self::assertStringContainsString('Ausgabe 1', $home['body']);
        // The health check was the first release's first request again, which cleared the cache.
        self::assertStringContainsString('Ausgabe 1', $this->get('/')['body']);
        // The release it left stays uploaded, so a Deploy of a fix can follow.
        self::assertContains($second, self::names("$this->site/releases"));
    }

    public function testRollbackNeedsAReleaseBeforeTheLiveOne(): void
    {
        [$exitCode, $stdout] = $this->deploy();
        self::assertSame(0, $exitCode, $stdout);
        $live = self::deployed($stdout)['release'];

        [$exitCode, $stdout] = $this->rollback();

        self::assertSame(1, $exitCode, $stdout);
        self::assertStringContainsString("no release before $live", self::error($stdout));
        self::assertSame(["00000001-$live"], self::names("$this->site/pointers"));
    }

    public function testRollbackAcrossAFormatChangeMigratesTheContentDownFirstAndKeepsTheEditsMadeSince(): void
    {
        [$exitCode, $stdout] = $this->deploy();
        self::assertSame(0, $exitCode, $stdout);
        $first = self::deployed($stdout)['release'];
        $this->nextEdition();
        $this->shipMigrations('identity');
        [$exitCode, $stdout] = $this->deploy();
        self::assertSame(0, $exitCode, $stdout);
        $second = self::deployed($stdout)['release'];
        self::assertFileExists("$this->site/storage/snapshots/$second.zip");
        // Since the Deploy, a client published an edit and keeps another as a draft, both at the new format.
        $this->pendingOnTheWebspace(self::EDIT, 'approved', 2, ['page' => self::HOME, 'field' => 'title', 'lang' => 'de', 'before' => self::HOME_TITLE, 'after' => 'Seit dem Deploy geändert']);
        [$exitCode, $stdout] = $this->onRelease($second, ['publish', self::EDIT]);
        self::assertSame(0, $exitCode, $stdout);
        $this->pendingOnTheWebspace(self::DRAFT, 'approved', 2, ['page' => self::KONTAKT, 'field' => 'title', 'lang' => 'de', 'before' => 'Kontakt', 'after' => 'So finden Sie uns']);
        $requests = count($this->deploySteps());

        [$exitCode, $stdout, $stderr] = $this->rollback();

        self::assertSame(0, $exitCode, $stdout . $stderr);
        $result = self::decode($stdout);
        self::assertSame([$first, $second], [$result['release'] ?? null, $result['from'] ?? null]);
        self::assertSame(['restored' => null, 'replaced' => null], array_intersect_key($result, ['restored' => 0, 'replaced' => 0]));
        self::assertIsArray($result['migration']);
        self::assertSame(1, $result['migration']['format']);
        self::assertIsArray($result['migration']['steps']);
        self::assertIsArray($result['migration']['steps'][0]);
        self::assertSame([2, 1], [$result['migration']['steps'][0]['from'], $result['migration']['steps'][0]['to']]);

        // The second release migrated the Content down while it was live, since the endpoint migrates
        // only on the live release, and the first release's preflight passed before the pointer moved.
        self::assertSame(['POST /_leporello/deploy/preflight 409', 'POST /_leporello/deploy/migrate 200', 'POST /_leporello/deploy/preflight 200'], array_slice($this->deploySteps(), $requests));
        self::assertSame(1, self::decode((string) file_get_contents("$this->site/content/.changes/format.json"))['format']);
        $home = self::decode((string) file_get_contents("$this->site/content/home/page.json"));
        self::assertSame(1, $home['format']);
        self::assertSame('Seit dem Deploy geändert', self::at($home, 'fields', 'title'));
        $draft = self::decode((string) file_get_contents("$this->site/content/.changes/pending/" . self::DRAFT . '.json'));
        self::assertSame([1, 'So finden Sie uns'], [$draft['format'], self::at($draft, 'changes', 0, 'after')]);

        self::assertSame(['00000003-' . $first], self::names("$this->site/pointers"));
        $page = $this->get('/?fresh');
        self::assertSame($first, $page['headers']['x-leporello-release'] ?? null);
        self::assertStringContainsString('Seit dem Deploy geändert', $page['body']);
        // The first release publishes again, which it could not while the Content was at format 2.
        self::assertSame(0, $this->onRelease($first, ['publish', self::DRAFT])[0]);
    }

    public function testRollbackPastAMigrationThatCannotBeReversedRestoresTheSnapshotFromBeforeTheDeploy(): void
    {
        [$exitCode, $stdout] = $this->deploy();
        self::assertSame(0, $exitCode, $stdout);
        $first = self::deployed($stdout)['release'];
        $before = $this->tree("$this->site/content");
        $this->nextEdition();
        $this->shipMigrations('one-way');
        [$exitCode, $stdout] = $this->deploy();
        self::assertSame(0, $exitCode, $stdout);
        $second = self::deployed($stdout)['release'];
        $this->pendingOnTheWebspace(self::EDIT, 'approved', 2, ['page' => self::HOME, 'field' => 'title', 'lang' => 'de', 'before' => self::HOME_TITLE, 'after' => 'Seit dem Deploy geändert']);
        self::assertSame(0, $this->onRelease($second, ['publish', self::EDIT])[0]);

        [$exitCode, $stdout, $stderr] = $this->rollback();

        self::assertSame(0, $exitCode, $stdout . $stderr);
        $result = self::decode($stdout);
        self::assertSame([$first, $second], [$result['release'] ?? null, $result['from'] ?? null]);
        self::assertIsArray($result['migration']);
        self::assertStringContainsString('cannot be reversed', (string) json_encode($result['migration']['error'] ?? null));
        self::assertSame("storage/snapshots/$second.zip", $result['restored']);
        self::assertSame("storage/snapshots/$second.replaced.zip", $result['replaced']);

        // The Content is what it was before the Deploy, the Change log included.
        $after = $this->tree("$this->site/content");
        foreach ($before as $path => $hash) {
            if (preg_match('~(\A/[^.]|/\.changes/(format\.json|log/|pending/))~', $path) === 1) {
                self::assertSame($hash, $after[$path] ?? null, $path);
            }
        }
        self::assertSame([], array_values(array_filter(array_keys(array_diff_key($after, $before)), static fn (string $path): bool => preg_match('~(/page\.json|/log/.+|/pending/.+)\z~', $path) === 1)));
        // What the restore replaced is kept beside the snapshot, the edit since the Deploy with it.
        $zip = new \ZipArchive();
        self::assertTrue($zip->open("$this->site/storage/snapshots/$second.replaced.zip"));
        self::assertStringContainsString('Seit dem Deploy geändert', (string) $zip->getFromName('content/home/page.json'));
        $zip->close();

        self::assertSame(['00000003-' . $first], self::names("$this->site/pointers"));
        $page = $this->get('/?fresh');
        self::assertSame($first, $page['headers']['x-leporello-release'] ?? null);
        self::assertStringNotContainsString('Seit dem Deploy geändert', $page['body']);
        self::assertStringContainsString('Ausgabe 1', $page['body']);
    }

    public function testAfterARedactionARollbackThatNeedsTheSnapshotRefusesAndTheLiveReleaseKeepsServing(): void
    {
        $this->deployRelease();
        $this->nextEdition();
        $this->shipMigrations('one-way');
        $second = $this->deployRelease();
        $this->publishOnRelease($second, 2, self::EDIT, self::HOME_TITLE, 'Seit dem Deploy geändert');
        $content = $this->contentTree();

        [$exitCode, $stdout] = $this->onRelease($second, ['redact', self::HOME, 'title', 'Löschantrag']);
        self::assertSame(0, $exitCode, $stdout);
        self::assertSame(["storage/snapshots/$second.zip"], self::decode($stdout)['deleted'], $stdout);
        self::assertStringContainsString('refuses to go back past a step that cannot be reversed', (string) json_encode(self::decode($stdout)['warnings']));

        [$exitCode, $stdout] = $this->rollback();

        self::assertSame(1, $exitCode, $stdout);
        self::assertStringContainsString("Release $second keeps serving", self::error($stdout));
        $this->assertServes($second, 'Seit dem Deploy geändert');
        self::assertSame($content['/home/page.json'] ?? null, $this->contentTree()['/home/page.json'] ?? null);
    }

    public function testARollbackWhoseStepDownFailsStopsAndKeepsTheEditsMadeSinceTheDeploy(): void
    {
        $first = $this->deployRelease();
        $this->nextEdition();
        $this->shipMigrations('fails-down');
        $second = $this->deployRelease();
        $this->publishOnRelease($second, 3, self::EDIT, self::HOME_TITLE, 'Seit dem Deploy geändert');
        // The disk is full for a while: the step from 3 to 2 goes through, and the one from 2 to 1 fails.
        touch("$this->site/storage/full");

        [$exitCode, $stdout] = $this->rollback();

        self::assertSame(1, $exitCode, $stdout);
        self::assertStringContainsString('no space left on the webspace', self::error($stdout));
        self::assertStringContainsString("Release $second keeps serving", self::error($stdout));
        self::assertSame(["00000002-$second"], self::names("$this->site/pointers"));
        self::assertSame([], self::names("$this->site/candidates"));
        self::assertSame(["$second.zip"], self::names("$this->site/storage/snapshots"), 'No snapshot was restored.');
        $this->assertServes($second, 'Seit dem Deploy geändert');
        self::assertSame(3, self::decode((string) file_get_contents("$this->site/content/.changes/format.json"))['format']);

        unlink("$this->site/storage/full");
        [$exitCode, $stdout] = $this->rollback();

        self::assertSame(0, $exitCode, $stdout);
        self::assertNull(self::decode($stdout)['restored']);
        $this->assertServes($first, 'Seit dem Deploy geändert');
    }

    public function testARestoreThatFailsHalfwayPutsTheContentBack(): void
    {
        $first = $this->deployRelease();
        $this->nextEdition();
        $this->shipMigrations('one-way');
        $second = $this->deployRelease();
        $this->publishOnRelease($second, 2, self::EDIT, self::HOME_TITLE, 'Seit dem Deploy geändert');
        $content = $this->contentTree();
        // The host refuses to write one Page of several.
        chmod("$this->site/content/kontakt", 0555);

        [$exitCode, $stdout] = $this->rollback();
        chmod("$this->site/content/kontakt", 0755);

        self::assertSame(1, $exitCode, $stdout);
        self::assertStringContainsString("Release $second keeps serving", self::error($stdout));
        self::assertSame($content, $this->contentTree());
        $this->assertServes($second, 'Seit dem Deploy geändert');

        // Whatever is published until the next try is what that one keeps.
        $this->publishOnRelease($second, 2, self::DRAFT, 'Seit dem Deploy geändert', 'Zwischen den Versuchen geändert');
        [$exitCode, $stdout] = $this->rollback();

        self::assertSame(0, $exitCode, $stdout);
        self::assertSame($first, self::decode($stdout)['release']);
        $zip = new \ZipArchive();
        self::assertTrue($zip->open("$this->site/storage/snapshots/$second.replaced.zip"));
        self::assertStringContainsString('Zwischen den Versuchen geändert', (string) $zip->getFromName('content/home/page.json'));
        $zip->close();
    }

    public function testRollbackRestoresTheSnapshotOfTheReleaseItLeavesNotOneOfAnEarlierFailedDeploy(): void
    {
        $first = $this->deployRelease();
        $this->nextEdition();
        $this->breakOnTheHost();
        $this->shipMigrations('one-way');
        self::assertSame(1, $this->deploy()[0]);
        self::assertCount(2, self::names("$this->site/storage/snapshots"), 'The failed Deploy left its snapshot and what the rollback replaced.');
        // The Site goes on at format 1 until a Deploy of the fix.
        $this->publishOnRelease($first, 1, self::EDIT, self::HOME_TITLE, 'Zwischen den Deploys geändert');
        $this->nextEdition();
        $this->repairOnTheHost();
        $third = $this->deployRelease();

        [$exitCode, $stdout] = $this->rollback();

        self::assertSame(0, $exitCode, $stdout);
        self::assertSame("storage/snapshots/$third.zip", self::decode($stdout)['restored']);
        $this->assertServes($first, 'Zwischen den Deploys geändert');
    }

    public function testRollbackSkipsReleasesThatFailedAndTheyPushNoHealthyOneOut(): void
    {
        $first = $this->deployRelease();
        $this->breakOnTheHost();
        for ($i = 0; $i < 3; $i++) {
            $this->nextEdition();
            self::assertSame(1, $this->deploy()[0]);
        }
        $this->nextEdition();
        $this->repairOnTheHost();
        $fixed = $this->deployRelease();
        $releases = self::names("$this->site/releases");
        self::assertCount(3, $releases);
        self::assertSame([$first, $fixed], [$releases[0], $releases[2]]);

        [$exitCode, $stdout] = $this->rollback();

        self::assertSame(0, $exitCode, $stdout);
        self::assertSame($first, self::decode($stdout)['release']);
        $this->assertServes($first, 'Ausgabe 1');
    }

    public function testAReleaseARollbackLeftIsNoTargetOfTheNextOne(): void
    {
        $first = $this->deployRelease();
        $this->nextEdition();
        $this->deployRelease();
        self::assertSame(0, $this->rollback()[0]);
        $this->nextEdition();
        $this->deployRelease();

        [$exitCode, $stdout] = $this->rollback();

        self::assertSame(0, $exitCode, $stdout);
        self::assertSame($first, self::decode($stdout)['release']);
        $this->assertServes($first, 'Ausgabe 1');
    }

    public function testAFailedDeployGoesBackToTheLastHealthyReleaseWhenABrokenOneIsLive(): void
    {
        $first = $this->deployRelease();
        $this->nextEdition();
        $this->breakOnTheHost();
        $this->shipMigrations('fails-down');
        // The rollback of this Deploy fails too, so its broken release stays live.
        touch("$this->site/storage/full");
        [$exitCode, $stdout] = $this->deploy();
        self::assertSame(1, $exitCode, $stdout);
        self::assertMatchesRegularExpression('/Release \S+ is still live, but its health check got 500\./', self::error($stdout));
        unlink("$this->site/storage/full");
        $this->nextEdition();

        [$exitCode, $stdout] = $this->deploy();

        self::assertSame(1, $exitCode, $stdout);
        self::assertStringContainsString("back on release $first", self::error($stdout));
        $this->assertServes($first, 'Ausgabe 1');
    }

    public function testAWebspaceWithoutARecordOfHealthyReleasesIsAskedWhichOneWorked(): void
    {
        $first = $this->deployRelease();
        $this->nextEdition();
        $second = $this->deployRelease();
        $this->nextEdition();
        $third = $this->deployRelease();
        $this->forgetWhichReleasesWereHealthy();

        [$exitCode, $stdout] = $this->rollback();

        self::assertSame(1, $exitCode, $stdout);
        self::assertStringContainsString("$first, $second", self::error($stdout));
        self::assertStringContainsString('--to <release>', self::error($stdout));
        self::assertSame(["00000003-$third"], self::names("$this->site/pointers"));
        $this->assertServes($third, 'Ausgabe 3');

        [$exitCode, $stdout] = $this->rollback('gibt-es-nicht');
        self::assertSame(1, $exitCode, $stdout);
        self::assertStringContainsString('gibt-es-nicht is no release before', self::error($stdout));

        [$exitCode, $stdout] = $this->rollback($first);

        self::assertSame(0, $exitCode, $stdout);
        self::assertSame($first, self::decode($stdout)['release']);
        $this->assertServes($first, 'Ausgabe 1');
    }

    public function testTheNextDeployRecordsAWorkingLiveReleaseSoARollbackFindsIt(): void
    {
        $first = $this->deployRelease();
        $this->breakOnTheHost();
        $this->nextEdition();
        self::assertSame(1, $this->deploy()[0]);
        $this->forgetWhichReleasesWereHealthy();
        $this->nextEdition();
        $this->repairOnTheHost();
        $this->deployRelease();

        [$exitCode, $stdout] = $this->rollback();

        self::assertSame(0, $exitCode, $stdout);
        self::assertSame($first, self::decode($stdout)['release']);
        $this->assertServes($first, 'Ausgabe 1');
    }

    public function testOnceARollbackTookTheContentDownTheLiveReleaseLeavesItThere(): void
    {
        [$exitCode, $stdout] = $this->deploy();
        self::assertSame(0, $exitCode, $stdout);
        $first = self::deployed($stdout)['release'];
        $this->nextEdition();
        $this->shipMigrations('identity');
        [$exitCode, $stdout] = $this->deploy();
        self::assertSame(0, $exitCode, $stdout);
        $second = self::deployed($stdout)['release'];

        // A rollback cut short after the live release took the Content down, before the pointer moved.
        $now = time();
        $token = "$now." . hash_hmac('sha256', "$second\n$now", self::DEPLOY_SECRET);
        $down = $this->request('POST', '/_leporello/deploy/migrate', ['X-Leporello-Deploy' => $token, 'Content-Type' => 'application/json'], '{"to": 1}');
        self::assertSame(200, $down['status'], $down['body']);

        // The second release still answers, but no request of it migrates the Content back up.
        $page = $this->get('/?fresh');
        self::assertSame([503, $second], [$page['status'], $page['headers']['x-leporello-release'] ?? null]);
        self::assertSame(1, self::decode((string) file_get_contents("$this->site/content/.changes/format.json"))['format']);

        // Running the rollback again finishes it.
        [$exitCode, $stdout, $stderr] = $this->rollback();

        self::assertSame(0, $exitCode, $stdout . $stderr);
        self::assertSame([$first, null], [self::decode($stdout)['release'] ?? null, self::decode($stdout)['migration'] ?? null]);
        $page = $this->get('/?fresh');
        self::assertSame([200, $first], [$page['status'], $page['headers']['x-leporello-release'] ?? null]);
    }

    public function testAFailedHealthCheckAfterAMigrationRollsTheContentBackToo(): void
    {
        [$exitCode, $stdout] = $this->deploy();
        self::assertSame(0, $exitCode, $stdout);
        $first = self::deployed($stdout)['release'];
        $this->nextEdition();
        $this->edit('site/layout.php', '<main>', '<main><?php if (!is_dir(dirname(__DIR__) . "/.git")) { throw new \RuntimeException("Nur auf dem Host"); } ?>');
        $this->shipMigrations('identity');

        [$exitCode, $stdout] = $this->deploy();

        self::assertSame(1, $exitCode, $stdout);
        self::assertStringContainsString('health check', self::error($stdout));
        self::assertStringContainsString("back on release $first", self::error($stdout));
        $result = self::decode($stdout);
        self::assertIsArray($result['rollback'] ?? null, $stdout);
        self::assertIsArray($result['rollback']['migration']);
        self::assertSame(1, $result['rollback']['migration']['format']);
        self::assertSame(1, self::decode((string) file_get_contents("$this->site/content/.changes/format.json"))['format']);
        $pointers = self::names("$this->site/pointers");
        self::assertSame("00000003-$first", end($pointers));
        $home = $this->get('/?fresh');
        self::assertSame($first, $home['headers']['x-leporello-release'] ?? null);
        self::assertStringContainsString('Ausgabe 1', $home['body']);
    }

    public function testAMigrationThatFailsOnTheLiveContentRollsTheDeployBack(): void
    {
        [$exitCode, $stdout] = $this->deploy();
        self::assertSame(0, $exitCode, $stdout);
        $first = self::deployed($stdout)['release'];
        $this->nextEdition();
        $this->shipMigrations('fails-live');

        [$exitCode, $stdout] = $this->deploy();

        self::assertSame(1, $exitCode, $stdout);
        self::assertStringContainsString('no space left on the webspace', self::error($stdout));
        self::assertStringContainsString("back on release $first", self::error($stdout));
        self::assertSame(1, self::decode((string) file_get_contents("$this->site/content/.changes/format.json"))['format']);
        $pointers = self::names("$this->site/pointers");
        self::assertSame("00000003-$first", end($pointers));
        $home = $this->get('/?fresh');
        self::assertSame($first, $home['headers']['x-leporello-release'] ?? null);
        self::assertStringContainsString('Ausgabe 1', $home['body']);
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

    public function testAnArchiveAndItsCommandInstallTheSiteOnAServerWithoutSftp(): void
    {
        $archive = $this->archive(first: true);
        self::assertSame(0600, fileperms($archive['archive']) & 0777);
        $this->assertNoSecretIn($archive['command']);

        [$exitCode, $stdout, $stderr] = $this->onTheServer($archive['command']);

        self::assertSame(0, $exitCode, $stdout . $stderr . $this->serverLog());
        $result = self::decode($stdout);
        $id = $archive['release'];
        self::assertSame([$id, "00000001-$id", true, self::ADMIN], [$result['release'], $result['pointer'], $result['installed'], $result['firstAdmin']]);
        $this->assertServes($id, 'Ausgabe 1');
        self::assertSame(404, $this->get('/content/home/page.json')['status']);
        self::assertSame($this->tree("$this->repo/content"), $this->tree("$this->site/content"));
        self::assertSame($this->tree("$this->repo/media"), $this->tree("$this->site/media"));
        self::assertDirectoryDoesNotExist("$this->site/releases/$id/content");
        self::assertContains(self::at($result, 'doctor', 'lock'), ['flock', 'mkdir']);
        // Its secret opened the deploy endpoints for this run alone.
        self::assertFileDoesNotExist("$this->site/storage/deploy.json");

        // The first admin chooses the password through the link, which a second run replaces while nobody has one.
        $old = self::at($result, 'firstAdminLink', 'url');
        [$exitCode, $stdout] = $this->onTheServer($archive['command']);
        self::assertSame(0, $exitCode, $stdout);
        $again = self::decode($stdout);
        self::assertSame(["00000001-$id", false], [$again['pointer'], $again['installed']]);
        $new = self::at($again, 'firstAdminLink', 'url');
        $until = self::at($again, 'firstAdminLink', 'expiresAt');
        self::assertIsString($until);
        self::assertEqualsWithDelta(72 * 3600, strtotime($until) - time(), 60, 'A console keeps what it printed, so its link is shorter than an invitation.');
        self::assertIsString($new);
        self::assertStringStartsWith('https://backstube-moewe.test/panel/#/willkommen/', $new);
        self::assertSame(404, $this->choosePassword($old));
        self::assertSame(200, $this->choosePassword($new));
        $login = $this->request('POST', '/panel/api/login', ['Content-Type' => 'application/json'], json_encode(['email' => self::ADMIN, 'password' => self::ADMIN_PASSWORD], JSON_THROW_ON_ERROR));
        self::assertSame(200, $login['status'], $login['body']);
        self::assertNull(self::decode($this->onTheServer($archive['command'])[1])['firstAdminLink']);
    }

    public function testAnArchiveUpdatesTheSiteAsADeployOverSftpDoes(): void
    {
        $first = $this->deployRelease();
        $this->publishOnTheWebspace();
        $home = (string) file_get_contents("$this->site/content/home/page.json");
        $this->nextEdition();
        $this->shipMigrations('identity');
        // Written for a first Deploy by mistake: the Content of the webspace stays.
        $archive = $this->archive(first: true);
        $id = $archive['release'];

        [$exitCode, $stdout, $stderr] = $this->onTheServer($archive['command']);

        self::assertSame(0, $exitCode, $stdout . $stderr);
        $result = self::decode($stdout);
        self::assertSame(["00000002-$id", false, null, null], [$result['pointer'], $result['installed'], $result['firstAdmin'], $result['firstAdminLink']]);
        self::assertSame(['POST /_leporello/deploy/preflight 200', 'POST /_leporello/deploy/snapshot 200', 'POST /_leporello/deploy/migrate 200'], array_slice($this->deploySteps(), -3));
        $zip = new \ZipArchive();
        self::assertTrue($zip->open("$this->site/storage/snapshots/$id.zip"));
        self::assertSame($home, $zip->getFromName('content/home/page.json'));
        $zip->close();
        self::assertStringContainsString('Live geändert', (string) file_get_contents("$this->site/content/home/page.json"));
        self::assertDirectoryDoesNotExist("$this->site/releases/$id/content");
        $this->assertServes($id, 'Ausgabe 2');

        [$exitCode, $stdout, $stderr] = $this->onTheServer($archive['rollback']);

        self::assertSame(0, $exitCode, $stdout . $stderr);
        self::assertSame([$first, $id, 1], [self::decode($stdout)['release'], self::decode($stdout)['from'], self::at(self::decode($stdout), 'migration', 'format')]);
        $this->assertServes($first, 'Ausgabe 1');
        self::assertFileDoesNotExist("$this->site/storage/deploy.json");
    }

    public function testAnArchiveThatArrivedInPartChangesNothing(): void
    {
        $first = $this->deployRelease();
        $this->nextEdition();
        $archive = $this->archive();
        $bytes = (string) file_get_contents($archive['archive']);
        file_put_contents($archive['archive'], substr($bytes, 0, intdiv(strlen($bytes), 2)));

        [$exitCode, $stdout, $stderr] = $this->onTheServer($archive['command']);

        self::assertNotSame(0, $exitCode, $stdout . $stderr);
        self::assertDirectoryDoesNotExist("$this->site/releases/{$archive['release']}");
        self::assertSame(["00000001-$first"], self::names("$this->site/pointers"));

        file_put_contents($archive['archive'], $bytes);
        [$exitCode, $stdout, $stderr] = $this->onTheServer($archive['command']);
        self::assertSame(0, $exitCode, $stdout . $stderr);
        self::assertSame([$first, $archive['release']], self::names("$this->site/releases"));
        $this->assertServes($archive['release'], 'Ausgabe 2');
    }

    public function testTheCommandFinishesAnInstallThatWasCutShortBehindTheSwitch(): void
    {
        $archive = $this->archive(first: true);
        self::assertSame(0, $this->onTheServer($archive['command'])[0]);
        $id = $archive['release'];
        // As a run left it that ended once the pointer was written.
        foreach (['index.php', '.htaccess', "releases/$id/.healthy", 'storage/doctor/report.json', ...array_map(static fn (string $name): string => "storage/accounts/$name", self::names("$this->site/storage/accounts"))] as $file) {
            is_file("$this->site/$file") && unlink("$this->site/$file");
        }

        [$exitCode, $stdout, $stderr] = $this->onTheServer($archive['command']);

        self::assertSame(0, $exitCode, $stdout . $stderr);
        $result = self::decode($stdout);
        self::assertSame(["00000001-$id", true], [$result['pointer'], $result['installed']]);
        self::assertIsString(self::at($result, 'firstAdminLink', 'url'));
        self::assertFileExists("$this->site/releases/$id/.healthy");
        self::assertFileExists("$this->site/storage/doctor/report.json");
        $this->assertServes($id, 'Ausgabe 1');
    }

    public function testAnArchiveWhoseReleaseFailsOnTheServerGoesBackToTheOneBefore(): void
    {
        $first = $this->deployRelease();
        $this->breakOnTheHost();
        $this->nextEdition();

        [$exitCode, $stdout] = $this->onTheServer($this->archive()['command']);

        self::assertSame(1, $exitCode, $stdout);
        self::assertStringContainsString("back on release $first", self::error($stdout));
        $this->assertServes($first, 'Ausgabe 1');
    }

    public function testAHealthyReleaseStaysLiveWhenItsCommandRunsAgainWhileTheSiteFails(): void
    {
        $this->deployRelease();
        $this->nextEdition();
        $archive = $this->archive();
        self::assertSame(0, $this->onTheServer($archive['command'])[0]);
        // A failure the release before would have too.
        chmod("$this->site/content/home/page.json", 0);

        [$exitCode, $stdout] = $this->onTheServer($archive['command']);

        chmod("$this->site/content/home/page.json", 0644);
        self::assertSame(1, $exitCode, $stdout);
        self::assertStringContainsString('so it stays live', self::error($stdout));
        self::assertSame(["00000002-{$archive['release']}"], self::names("$this->site/pointers"));
    }

    public function testAnOldArchiveNeverReplacesANewerRelease(): void
    {
        $old = $this->archive(first: true);
        $this->nextEdition();
        $new = $this->archive(first: true, file: 'neu.tar.gz');
        self::assertSame(0, $this->onTheServer($new['command'])[0]);

        [$exitCode, $stdout] = $this->onTheServer($old['command']);

        self::assertSame(1, $exitCode, $stdout);
        self::assertStringContainsString("Release {$new['release']} is live and newer", self::error($stdout));
        $this->assertServes($new['release'], 'Ausgabe 2');
    }

    public function testAnArchiveWithoutTheContentSaysWhatAnEmptyDocrootNeeds(): void
    {
        [$exitCode, $stdout] = $this->onTheServer($this->archive()['command']);

        self::assertSame(1, $exitCode, $stdout);
        self::assertStringContainsString('--first', self::error($stdout));
        self::assertSame(['releases'], array_values(array_diff(self::names($this->site), ['storage'])));
        self::assertSame(404, $this->get('/')['status']);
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
     * `vendor/bin/leporello rollback <target>` in the repository, with the credentials of a Deploy.
     *
     * @param ?string $to the release to go back to, or null to let Leporello find it
     * @return array{int, string, string}
     */
    private function rollback(?string $to = null): array
    {
        return self::finish($this->startDeploy([], 'rollback', $to === null ? [] : ['--to', $to]));
    }

    /** @return array{release: string, archive: string, command: string, rollback: string} what `deploy --archive` wrote for this webspace, as if uploaded to the server */
    private function archive(bool $first = false, string $file = 'website.tar.gz'): array
    {
        $process = proc_open([PHP_BINARY, "$this->repo/vendor/bin/leporello", 'deploy', '--archive', "$this->secrets/$file", $this->site, ...($first ? ['--first'] : [])], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->repo, ['LEPORELLO_ADMIN_EMAIL' => self::ADMIN] + getenv());
        self::assertIsResource($process);
        [$exitCode, $stdout, $stderr] = self::finish(['process' => $process, 'pipes' => $pipes]);
        self::assertSame(0, $exitCode, $stdout . $stderr);
        $answer = self::decode($stdout);
        self::assertSame(hash_file('sha256', "$this->secrets/$file"), $answer['sha256']);
        self::assertIsString($answer['release']);
        self::assertIsString($answer['archive']);
        self::assertIsString($answer['command']);
        self::assertIsString($answer['rollback']);

        return ['release' => $answer['release'], 'archive' => $answer['archive'], 'command' => $answer['command'], 'rollback' => $answer['rollback']];
    }

    /**
     * Runs a printed command in the folder the archive was uploaded to, as somebody pastes it into a console.
     *
     * @return array{int, string, string}
     */
    private function onTheServer(string $command): array
    {
        $mailbox = str_contains($command, ' rollback') ? [] : ['LEPORELLO_SMTP_PASSWORD_FILE' => "$this->secrets/smtp-password"];
        $process = proc_open(['sh', '-c', $command], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->secrets, $mailbox + ['LEPORELLO_TEST_SITE_ADDRESS' => $this->address, 'PATH' => dirname(PHP_BINARY) . ':' . getenv('PATH')] + getenv());
        self::assertIsResource($process);

        return self::finish(['process' => $process, 'pipes' => $pipes]);
    }

    /** @return int the status of choosing the admin's password through $link */
    private function choosePassword(mixed $link): int
    {
        self::assertIsString($link);

        return $this->request('POST', '/panel/api/password', ['Content-Type' => 'application/json'], json_encode(['token' => basename($link), 'password' => self::ADMIN_PASSWORD], JSON_THROW_ON_ERROR))['status'];
    }

    /** @return string the release of a Deploy that must succeed */
    private function deployRelease(): string
    {
        [$exitCode, $stdout, $stderr] = $this->deploy();
        self::assertSame(0, $exitCode, $stdout . $stderr);

        return self::deployed($stdout)['release'];
    }

    /** From the next Deploy on, the Site renders in CI but not on the host, where a release has no `.git`. A preflight renders nothing, so it passes. */
    private function breakOnTheHost(): void
    {
        $this->edit('site/layout.php', '<main>', '<main><?php if (!is_dir(dirname(__DIR__) . "/.git")) { throw new \RuntimeException("Nur auf dem Host"); } ?>');
    }

    private function repairOnTheHost(): void
    {
        $this->edit('site/layout.php', 'if (!is_dir(dirname(__DIR__) . "/.git"))', 'if (false)');
    }

    /** Leaves the webspace as a Leporello before the record of healthy releases left it. */
    private function forgetWhichReleasesWereHealthy(): void
    {
        foreach (glob("$this->site/releases/*/.healthy") ?: [] as $record) {
            unlink($record);
        }
    }

    /** A client changes the home Page's title on the live release $release, whose content format is $format. */
    private function publishOnRelease(string $release, int $format, string $id, string $before, string $after): void
    {
        $this->pendingOnTheWebspace($id, 'approved', $format, ['page' => self::HOME, 'field' => 'title', 'lang' => 'de', 'before' => $before, 'after' => $after]);
        [$exitCode, $stdout, $stderr] = $this->onRelease($release, ['publish', $id]);
        self::assertSame(0, $exitCode, $stdout . $stderr);
    }

    /** A visitor's home Page comes from $release and shows $text. */
    private function assertServes(string $release, string $text): void
    {
        $home = $this->get('/?fresh');
        self::assertSame([200, $release], [$home['status'], $home['headers']['x-leporello-release'] ?? null], $home['body']);
        self::assertStringContainsString($text, $home['body']);
    }

    /** @return array<string, string> the hash of each Page on the webspace */
    private function contentTree(): array
    {
        return array_filter($this->tree("$this->site/content"), static fn (string $path): bool => str_ends_with($path, '/page.json'), ARRAY_FILTER_USE_KEY);
    }

    /**
     * Runs a release's own `leporello` on the webspace, from its docroot, as a host with a shell would.
     *
     * @param list<string> $arguments
     * @return array{int, string, string}
     */
    private function onRelease(string $release, array $arguments): array
    {
        $process = proc_open([PHP_BINARY, "$this->site/releases/$release/vendor/bin/leporello", ...$arguments], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->site, getenv());
        self::assertIsResource($process);

        return self::finish(['process' => $process, 'pipes' => $pipes]);
    }

    /**
     * A pending Change set on the webspace, as the panel would save it.
     *
     * @param array{page: string, field: string, lang: string, before: mixed, after: mixed} $change
     */
    private function pendingOnTheWebspace(string $id, string $status, int $format, array $change): void
    {
        is_dir("$this->site/content/.changes/pending") || mkdir("$this->site/content/.changes/pending");
        file_put_contents("$this->site/content/.changes/pending/$id.json", json_encode(['id' => $id, 'status' => $status, 'format' => $format, 'author' => 'user:anna', 'changes' => [$change]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /** @return list<string> each request to the deploy endpoints so far, as `POST /_leporello/deploy/<step> <status>` */
    private function deploySteps(): array
    {
        $steps = [];
        foreach ($this->accessLog() as $line) {
            if (str_contains($line, ' /_leporello/deploy/')) {
                $steps[] = implode(' ', array_slice(explode(' ', $line), 0, 3));
            }
        }

        return $steps;
    }

    private static function at(mixed $value, string|int ...$keys): mixed
    {
        foreach ($keys as $key) {
            self::assertIsArray($value);
            $value = $value[$key] ?? null;
        }

        return $value;
    }

    /**
     * `vendor/bin/leporello <command> <target>` in the repository, with the credentials as CI hands
     * them over: in files whose paths the environment names.
     *
     * @param array<string, string|null> $env
     * @param list<string> $options after the target
     * @return array{process: resource, pipes: array<int, resource>}
     */
    private function startDeploy(array $env = [], string $command = 'deploy', array $options = []): array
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
        $process = proc_open([PHP_BINARY, "$this->repo/vendor/bin/leporello", $command, $this->sftpTarget(), ...$options], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $this->repo, $environment);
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
        [$exitCode, $stdout] = $this->leporello(['publish', $id], ['LEPORELLO_TEST_MIGRATIONS' => __DIR__ . '/fixtures/migrations/none']);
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
        $fastCgi = $this->startHostFpm();
        $this->address = FreeAddress::next();
        file_put_contents($this->serverRun() . '/httpd.conf', $this->httpdConf(dirname($httpd, 2), $this->serverRun(), $fastCgi));
        $this->spawn([$httpd, '-f', $this->serverRun() . '/httpd.conf', '-DFOREGROUND'], $this->serverRun() . '/server.out');
        $this->awaitServer();
    }

    /** Restarts Apache with $directives at the end of its config. It is the last server the set-up started. */
    private function restartApacheWith(string $directives): void
    {
        $apache = array_pop($this->servers);
        self::assertNotNull($apache);
        proc_terminate($apache);
        proc_close($apache);
        file_put_contents($this->serverRun() . '/httpd.conf', "$directives\n", FILE_APPEND);
        $this->spawn([(string) getenv('LEPORELLO_TEST_HTTPD'), '-f', $this->serverRun() . '/httpd.conf', '-DFOREGROUND'], $this->serverRun() . '/server.out');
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
