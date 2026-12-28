<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Seam 2 on Apache with PHP-FPM: an admin runs the doctor check through the panel's API. Each test
 * starts the host it describes, healthy or with one simulated fault. The outbound HTTPS probe goes
 * to the local stand-in for the OAuth client hosts, since the sandbox has no network.
 */
#[Group('apache')]
final class DoctorTest extends TestCase
{
    use SecondFactorLogin;
    use FirstAdmin;
    use SiteConfig;
    use TestPdfs;
    use ApacheWebspace {
        startServer as private startApache;
        tearDown as private tearDownApache;
    }

    private const string EMAIL = 'anna@backstube-moewe.test';
    private const string PASSWORD = 'Sauerteig seit 1987';
    private const string CHECKS = 'php extensions memory webp upload flock link htaccessDeny cache time apacheZone authorization outboundHttps pdfText';

    /** @var resource|null the local HTTPS server */
    private $https = null;

    public function testOnAHealthyHostEveryCheckPassesAndTheReportIsKept(): void
    {
        $this->serve();

        $doctor = $this->runDoctor();

        self::assertSame(explode(' ', self::CHECKS), array_keys($doctor['checks']));
        foreach ($doctor['checks'] as $name => $check) {
            self::assertTrue($check['ok'], "$name: " . json_encode($check));
            self::assertArrayNotHasKey('message', $check, $name);
        }
        self::assertSame('flock', $doctor['lock']);
        self::assertSame(['ok' => true, 'version' => PHP_VERSION], $doctor['checks']['php']);
        self::assertSame(['ok' => true, 'missing' => [], 'images' => ['gd'], 'intl' => true], $doctor['checks']['extensions']);
        self::assertSame(['ok' => true, 'memoryLimitMb' => 128, 'pixelBudgetMp' => 19.6], $doctor['checks']['memory']);
        self::assertSame(['ok' => true, 'maxBytes' => 128 << 20], $doctor['checks']['upload']);
        self::assertSame(['ok' => true, 'zone' => 'UTC'], $doctor['checks']['apacheZone']);
        self::assertSame(['ok' => true, 'fallback' => []], $doctor['checks']['pdfText'], 'The fixture\'s PDF has its text.');
        self::assertContains('GET /_leporello/doctor/time 200 index.php', $this->accessLog(), 'PHP answered the probe whose deadline has passed.');
        self::assertContains('GET /-doctor/ 200 cache/-doctor/index.html', $this->accessLog(), 'Apache answered the cache probe.');
        self::assertDirectoryDoesNotExist("$this->site/cache/-doctor");
        self::assertSame(404, $this->get('/-doctor/')['status'], 'The probe is gone after the run.');

        $kept = $this->request('GET', '/panel/api/doctor', $this->admin());
        self::assertSame(200, $kept['status'], $kept['body']);
        self::assertSame($doctor['report'], self::decode($kept['body']));
        self::assertSame('no-store', $kept['headers']['cache-control']);
    }

    public function testAHostThatTakesNoLargeBodyIsReportedAndThePanelLearnsTheLimit(): void
    {
        // Apache holds LimitRequestBody only against a CGI, which this host's PHP-FPM is not, so a rule answers as it would.
        $this->serve(directives: "RewriteEngine On\nRewriteCond expr \"%{HTTP:Content-Length} -gt " . (20 << 20) . "\"\nRewriteRule ^ - [R=413,L]");

        $doctor = $this->runDoctor();

        self::assertSame([
            'ok' => false,
            'maxBytes' => 16 << 20,
            'message' => 'Der Webserver nimmt keine Datei an, die größer als 16 MB ist. Leporello nimmt Filme und Tonaufnahmen bis 128 MB, wenn der Hoster es erlaubt.',
        ], $doctor['checks']['upload']);
        $media = $this->request('GET', '/panel/api/media', $this->admin());
        self::assertSame(['image' => 16 << 20, 'pdf' => 16 << 20, 'audio' => 16 << 20, 'video' => 16 << 20], self::decode($media['body'])['maxBytes']);
    }

    public function testABrokenFlockSwitchesTheSiteToTheMkdirLockAndSaysSo(): void
    {
        $noFlock = getenv('LEPORELLO_TEST_NOFLOCK');
        if ($noFlock === false || !is_file($noFlock)) {
            self::markTestSkipped('Set LEPORELLO_TEST_NOFLOCK to the library built from tests/fixtures/hosts/noflock.c.');
        }
        $this->serve(environment: ['LD_PRELOAD' => $noFlock]);

        $doctor = $this->runDoctor();

        self::assertSame('mkdir', $doctor['lock']);
        self::assertSame([
            'ok' => false,
            'fallback' => 'mkdir',
            'message' => 'flock sperrt auf diesem Host nicht über Anfragen hinweg. Leporello sperrt die Website deshalb mit mkdir.',
        ], $doctor['checks']['flock']);
        self::assertTrue($doctor['checks']['link']['ok']);

        // The CLI's next Publish takes the mkdir lock: one that dies holding it leaves its folder behind.
        $this->writePendingTitle('cs_01JFZ0000000000000000000A1', 'Frisch gebacken');
        [$exitCode] = $this->leporello(['publish', 'cs_01JFZ0000000000000000000A1'], ['LEPORELLO_TEST_CRASH_AT' => '1']);
        self::assertSame(9, $exitCode);
        self::assertCount(1, glob("$this->site/content/.changes/lock.d/*") ?: [], 'The Publish held the mkdir lock.');
    }

    public function testAHostThatIgnoresTimeIsReported(): void
    {
        $faketime = getenv('LEPORELLO_TEST_FAKETIME');
        if ($faketime === false || !is_file($faketime)) {
            self::markTestSkipped('Set LEPORELLO_TEST_FAKETIME to libfaketime\'s libfaketimeMT.so.1.');
        }
        // This Apache's %{TIME} still reads 1999, while PHP's clock is right: for Apache, the probe's
        // deadline has not passed, so its cache rule keeps serving, as on a host that ignores %{TIME}.
        $this->serve(httpd: ['LD_PRELOAD' => $faketime, 'FAKETIME' => '@1999-12-31 12:00:00', 'FAKETIME_DONT_FAKE_MONOTONIC' => '1']);

        $doctor = $this->runDoctor();

        self::assertSame([
            'ok' => false,
            'message' => 'Der Webserver beachtet %{TIME} nicht und liefert Seiten nach ihrer Frist weiter aus dem Cache. Geplante Änderungen gehen erst beim nächsten Aufruf über PHP live, etwa durch einen Cron-Aufruf von /_leporello/tick.',
        ], $doctor['checks']['time']);
        self::assertContains('GET /_leporello/doctor/time 200 cache/.time-probe', $this->accessLog());
        self::assertTrue($doctor['checks']['flock']['ok']);
        self::assertSame('flock', $doctor['lock']);
    }

    public function testWhereTheServersAddressRefusesTheProbesTheyGoToTheSitesHostName(): void
    {
        // PHP gets an address nothing listens on, and the host name leads to the server.
        $this->configure(['hosts' => [self::HOST, 'localhost']]);
        $this->serve(directives: 'ProxyFCGISetEnvIf "true" SERVER_ADDR "127.0.0.9"');

        $doctor = $this->runDoctor(['Host' => str_replace('127.0.0.1', 'localhost', $this->address)]);

        foreach ($doctor['checks'] as $name => $check) {
            self::assertTrue($check['ok'], "$name: " . json_encode($check));
        }
    }

    public function testAServerThatCannotReachItselfLeavesWhatNeedsASecondRequestUnknown(): void
    {
        // Neither the address nor the name, which resolves nowhere, leads to the server.
        $this->serve(directives: 'ProxyFCGISetEnvIf "true" SERVER_ADDR "127.0.0.9"');

        $doctor = $this->runDoctor();

        foreach (['flock', 'htaccessDeny', 'cache', 'time', 'apacheZone', 'authorization'] as $name) {
            self::assertSame(['ok' => null, 'message' => 'Der Server hat sich unter seiner eigenen Adresse nicht erreicht, deshalb ist das unbekannt.'], $doctor['checks'][$name], $name);
        }
    }

    public function testAHostThatNeverServesTheHtmlCacheIsReported(): void
    {
        // Something in front of the Site gives every request a cookie, so the cache's conditions never match.
        $this->serve(directives: 'RequestHeader setifempty Cookie "lb=1" early');

        $doctor = $this->runDoctor();

        self::assertSame([
            'ok' => false,
            'message' => 'Der Webserver liefert keine Seiten aus dem HTML-Cache. Jeder Aufruf läuft über PHP, deshalb laden die Seiten langsamer.',
        ], $doctor['checks']['cache']);
        self::assertTrue($doctor['checks']['time']['ok']);
    }

    public function testAHostThatDropsApachesClockIsReportedAndIsNotTakenForOneWithoutHtaccess(): void
    {
        $this->serve(directives: 'ProxyFCGISetEnvIf "true" "!HTTP_leporello_time"');

        $doctor = $this->runDoctor();

        self::assertSame([
            'ok' => false,
            'zone' => 'UTC',
            'message' => 'Der Webserver gibt seine Uhrzeit nicht an PHP weiter. Leporello nimmt deshalb an, dass er in der Zeitzone UTC läuft. Stimmt das nicht, gehen geplante Änderungen zu früh oder zu spät live.',
        ], $doctor['checks']['apacheZone']);
        self::assertTrue($doctor['checks']['time']['ok'], 'The deadline itself works.');
        self::assertTrue($doctor['checks']['cache']['ok']);
    }

    public function testADroppedAuthorizationHeaderIsReportedWithTheXApiKeyFallback(): void
    {
        // A host that strips the header before mod_rewrite sees it, so `.htaccess` cannot pass it on.
        $this->serve(directives: 'RequestHeader unset Authorization early');

        $doctor = $this->runDoctor();

        self::assertSame([
            'ok' => false,
            'fallback' => 'X-Api-Key',
            'message' => 'Apache gibt den Authorization-Header nicht an PHP weiter. Assistenten senden ihr Token deshalb im Header X-Api-Key.',
        ], $doctor['checks']['authorization']);
        self::assertTrue($doctor['checks']['time']['ok']);
    }

    public function testA96MbMemoryLimitIsReportedAsUnder128MbWithItsPixelBudget(): void
    {
        $this->serve(php: ['memory_limit' => '96M']);

        $doctor = $this->runDoctor();

        self::assertSame([
            'ok' => false,
            'memoryLimitMb' => 96,
            'pixelBudgetMp' => 12.4,
            'message' => 'memory_limit ist 96 MB, weniger als 128 MB. Bilder dürfen deshalb höchstens 12,4 Megapixel haben.',
        ], $doctor['checks']['memory']);
        self::assertTrue($doctor['checks']['webp']['ok']);
    }

    public function testAPdfWhoseTextRanPhpOutOfMemoryAtImportIsListed(): void
    {
        $file = "$this->site.pdf";
        self::writeHugePdf($file, 80);
        [$exitCode, $stdout, $stderr] = $this->leporello(['media:import', $file], php: ['-d', 'memory_limit=64M']);
        unlink($file);
        self::assertSame(0, $exitCode, $stdout . $stderr);
        $id = self::decode($stdout)['media'];
        self::assertIsString($id);
        $this->serve();

        $doctor = $this->runDoctor();

        self::assertSame([
            'ok' => false,
            'fallback' => [['id' => $id, 'title' => basename($this->site)]],
            'message' => "Aus einer PDF-Datei ließ sich kein Text lesen, deshalb findet die Suche sie nur über Titel und Bildunterschrift: " . basename($this->site) . " ($id).",
        ], $doctor['checks']['pdfText']);
    }

    public function testOnlyASignedInAdminWithTheCsrfTokenRunsItAndTheProbesAnswerOnlyDuringARun(): void
    {
        $this->serve();

        self::assertSame(401, $this->request('POST', '/panel/api/doctor')['status']);
        self::assertSame(401, $this->get('/panel/api/doctor')['status']);
        $admin = $this->admin();
        self::assertSame(403, $this->request('POST', '/panel/api/doctor', ['Cookie' => $admin['Cookie']])['status']);
        self::assertSame(404, $this->request('GET', '/panel/api/doctor', $admin)['status'], 'No report yet.');
        foreach (['flock', 'time', 'authorization'] as $probe) {
            foreach ([[], ['X-Leporello-Probe' => str_repeat('0', 32)]] as $headers) {
                self::assertSame(404, $this->get("/_leporello/doctor/$probe", $headers)['status'], $probe);
            }
        }
        self::assertSame([], glob("$this->site/content/.changes/lock.d") ?: []);
    }

    public function testTheFirstRunNeedsOnlyThePasswordSoADeployCanRunItAndLaterRunsNeedTheSecondFactor(): void
    {
        $this->serve();
        $login = $this->request('POST', '/panel/api/login', ['Content-Type' => 'application/json'], json_encode(['email' => self::EMAIL, 'password' => self::PASSWORD], JSON_THROW_ON_ERROR));
        self::assertSame('enrol', self::decode($login['body'])['stage'] ?? null, $login['body']);
        $csrf = self::decode($login['body'])['csrf'] ?? null;
        self::assertIsString($csrf);
        $enrolling = ['Cookie' => explode(';', $login['headers']['set-cookie'])[0], 'X-Leporello-Csrf' => $csrf];

        $first = $this->request('POST', '/panel/api/doctor', $enrolling);
        self::assertSame(200, $first['status'], $first['body'] . $this->serverLog());
        self::assertSame(403, $this->request('POST', '/panel/api/doctor', $enrolling)['status'], 'Once a report exists, running the doctor is an admin privilege like any other.');
        self::assertSame(403, $this->request('GET', '/panel/api/doctor', $enrolling)['status']);

        self::assertSame(200, $this->request('POST', '/panel/api/doctor', $this->admin())['status']);
    }

    /** Each test starts the host it describes with serve(). */
    private function startServer(): void {}

    /**
     * Starts Apache and PHP-FPM as a host with one fault, or none.
     *
     * @param array<string, string> $environment for Apache, PHP-FPM and its workers
     * @param array<string, string> $php PHP settings of the host
     * @param array<string, string> $httpd for Apache only
     * @param string $directives in Apache's server config
     */
    private function serve(array $environment = [], array $php = [], array $httpd = [], string $directives = ''): void
    {
        // Apache in UTC, whatever zone the test machine has, so the zone it learns is UTC.
        $this->serverEnvironment = $environment + $this->startHttps() + ['TZ' => 'UTC'];
        $this->fpmSettings = $php + ['memory_limit' => '128M'];
        $this->httpdEnvironment = $httpd;
        $this->httpdDirectives = $directives;
        $this->startApache();
        $this->createFirstAdmin(self::EMAIL, self::PASSWORD);
    }

    /**
     * Runs the doctor check as the admin.
     *
     * @param array<string, string> $headers added to the request
     * @return array{report: array<mixed>, lock: mixed, checks: array<string, array<mixed>>} the report, its lock and its checks by name
     */
    private function runDoctor(array $headers = []): array
    {
        $response = $this->request('POST', '/panel/api/doctor', $headers + $this->admin());
        self::assertSame(200, $response['status'], $response['body'] . $this->serverLog());
        self::assertSame('no-store', $response['headers']['cache-control']);
        $report = self::decode($response['body']);
        self::assertSame($report, self::decode($this->read('storage/doctor/report.json')) + ['backupStoredAt' => null], 'The report is kept for the install flow. When the last backup came is no part of it, since that is as of now.');
        self::assertIsArray($report['checks'] ?? null);
        $checks = [];
        foreach ($report['checks'] as $name => $check) {
            self::assertIsString($name);
            self::assertIsArray($check);
            $checks[$name] = $check;
        }

        return ['report' => $report, 'lock' => $report['lock'] ?? null, 'checks' => $checks];
    }

    /** @return array{Cookie: string, X-Leporello-Csrf: string} an admin session's headers */
    private function admin(): array
    {
        $login = $this->finishLogin($this->request('POST', '/panel/api/login', ['Content-Type' => 'application/json'], json_encode(['email' => self::EMAIL, 'password' => self::PASSWORD], JSON_THROW_ON_ERROR)), self::EMAIL);
        self::assertSame(200, $login['status'], $login['body']);
        $csrf = self::decode($login['body'])['csrf'] ?? null;
        self::assertIsString($csrf);

        return ['Cookie' => explode(';', $login['headers']['set-cookie'])[0], 'X-Leporello-Csrf' => $csrf];
    }

    private function writePendingTitle(string $id, string $title): void
    {
        $home = self::decode($this->read('content/home/page.json'));
        self::assertIsArray($home['fields'] ?? null);
        foreach (['pending', 'log', 'tmp'] as $folder) {
            @mkdir("$this->site/content/.changes/$folder");
        }
        file_put_contents("$this->site/content/.changes/pending/$id.json", json_encode([
            'id' => $id,
            'status' => 'editing',
            'format' => 2,
            'author' => 'user:anna',
            'changes' => [['page' => $home['id'], 'field' => 'title', 'before' => $home['fields']['title'], 'after' => $title]],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
    }

    /**
     * Starts the stand-in for the OAuth client hosts (`tests/fixtures/hosts/client-metadata-server.php`).
     *
     * @return array<string, string> the environment that sends the host's outbound HTTPS to it
     */
    private function startHttps(): array
    {
        $folder = "$this->site.https";
        mkdir($folder);
        $https = proc_open([PHP_BINARY, __DIR__ . '/fixtures/hosts/client-metadata-server.php', $folder], [0 => ['file', '/dev/null', 'r'], 1 => ['file', "$folder/out", 'a'], 2 => ['file', "$folder/out", 'a']], $pipes);
        self::assertIsResource($https);
        $this->https = $https;
        $deadline = microtime(true) + 10;
        while (!is_file("$folder/cert.pem")) {
            self::assertLessThan($deadline, microtime(true), 'The HTTPS server did not start: ' . @file_get_contents("$folder/out"));
            usleep(20_000);
        }

        return ['LEPORELLO_TEST_OUTBOUND_ADDRESS' => (string) file_get_contents("$folder/address"), 'LEPORELLO_TEST_OUTBOUND_CA' => "$folder/cert.pem"];
    }

    protected function tearDown(): void
    {
        if ($this->https !== null) {
            proc_terminate($this->https);
            proc_close($this->https);
        }
        if (isset($this->site) && is_dir("$this->site.https")) {
            self::removeTree("$this->site.https");
        }
        $this->tearDownApache();
    }
}
