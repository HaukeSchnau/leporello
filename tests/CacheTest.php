<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Seam 2 on Apache: the HTML cache and the default-deny web root, both made by Leporello's `.htaccess`. */
#[Group('apache')]
final class CacheTest extends TestCase
{
    use ApacheWebspace;

    private const string HOME = 'pg_01JFQ9H0ME0000000000000000';
    private const string HOME_TITLE = 'Backstube Möwe – Brot & Kuchen';
    private const string TERMINE = 'pg_01JFQ9TERM0000000000000000';
    private const string KONTAKT = 'pg_01JFQ9K0NTAKT0000000000000';

    public function testTheSecondGetOfAPageIsServedFromTheCacheWithoutIndexPhp(): void
    {
        $miss = $this->get('/');
        self::assertSame('index.php', $this->lastServed());

        $hit = $this->get('/');

        self::assertSame('cache/index.html', $this->lastServed());
        self::assertSame(200, $hit['status']);
        self::assertStringContainsString('<h1 data-field="title">Backstube Möwe – Brot &amp; Kuchen</h1>', $hit['body']);
        self::assertSame($miss['body'], $hit['body']);
        foreach (['miss' => $miss, 'hit' => $hit] as $kind => $response) {
            self::assertSame('text/html; charset=utf-8', $response['headers']['content-type'], $kind);
            self::assertSame('no-cache', $response['headers']['cache-control'], $kind);
        }
    }

    public function testANestedPageIsCachedUnderItsPath(): void
    {
        $this->get('/termine/');
        self::assertSame('index.php', $this->lastServed());
        $hit = $this->get('/termine/');

        self::assertSame('cache/termine/index.html', $this->lastServed());
        self::assertStringContainsString('<h1 data-field="title">Termine</h1>', $hit['body']);
    }

    /** @return iterable<string, array{string, string, array<string, string>}> */
    public static function requestsThatAreNotAnonymousGets(): iterable
    {
        yield 'a cookie' => ['GET', '/', ['Cookie' => 'session=abc']];
        yield 'a query string' => ['GET', '/?utm_source=newsletter', []];
        yield 'POST' => ['POST', '/', []];
        yield 'HEAD' => ['HEAD', '/', []];
        yield 'an Authorization header' => ['GET', '/', ['Authorization' => 'Bearer abc']];
    }

    /** @param array<string, string> $headers */
    #[DataProvider('requestsThatAreNotAnonymousGets')]
    public function testARequestThatIsNotAnAnonymousGetReachesPhpAndIsNeverCached(string $method, string $path, array $headers): void
    {
        $cold = $this->request($method, $path, $headers);
        self::assertSame(200, $cold['status']);
        self::assertSame('index.php', $this->lastServed());
        $this->request($method, $path, $headers);
        self::assertSame('index.php', $this->lastServed());
        self::assertFileDoesNotExist("$this->site/cache/index.html");

        $this->get('/');
        self::assertFileExists("$this->site/cache/index.html");
        $warm = $this->request($method, $path, $headers);

        self::assertSame('index.php', $this->lastServed());
        self::assertSame(200, $warm['status']);
    }

    /** @return iterable<string, array{string}> */
    public static function unknownHosts(): iterable
    {
        yield 'another host' => ['evil.test'];
        yield 'a subdomain' => ['www.backstube-moewe.test'];
        yield 'a longer name' => ['backstube-moewe.test.evil.test'];
        yield 'a prefix' => ['backstube-moewe.tes'];
        yield 'the IP address' => ['127.0.0.1'];
        yield 'no host' => [''];
    }

    #[DataProvider('unknownHosts')]
    public function testAnUnknownHostIsRefusedBeforeAndAfterThePageIsCached(string $host): void
    {
        $cold = $this->get('/', ['Host' => $host]);
        self::assertSame(421, $cold['status']);
        self::assertStringNotContainsString('Backstube', $cold['body']);
        self::assertFileDoesNotExist("$this->site/cache/index.html");

        $this->get('/');
        $warm = $this->get('/', ['Host' => $host]);

        self::assertSame(421, $warm['status']);
        self::assertStringNotContainsString('Backstube', $warm['body']);
    }

    public function testTheAllowedHostMatchesInAnyCaseAndOnAnyPort(): void
    {
        self::assertSame(200, $this->get('/', ['Host' => 'BACKSTUBE-MOEWE.test'])['status']);
        self::assertSame(200, $this->get('/', ['Host' => 'backstube-moewe.test'])['status']);
        self::assertSame('cache/index.html', $this->lastServed());
    }

    /** Files a Site keeps next to its docroot, each holding a marker that must never reach a visitor. */
    private const array SECRETS = [
        'content/home/.git/config',
        'content/.changes/log/0000/00000001.json',
        'content/.changes/pending/cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z.json',
        'content/.accounts/anna.json',
        'content/.tokens/tk_anna.json',
        'accounts/anna.json',
        'config.php',
        'config.json',
        '.env',
        '.git/config',
        '.git/HEAD',
        'backups/2026-12-20.tar.gz',
        'deploy-token.txt',
        'releases/test/site/secret.php',
        'storage/smtp.json',
        'media/md_01JFQ9MED1A000000000000000/media.json',
    ];

    /** @return iterable<string, array{string}> */
    public static function deniedPaths(): iterable
    {
        yield 'a page.json' => ['/content/home/page.json'];
        yield 'content in upper case' => ['/CONTENT/HOME/PAGE.JSON'];
        yield 'content in mixed case' => ['/Content/Home/page.json'];
        yield 'content, percent-encoded' => ['/%63ontent/home/page.json'];
        yield 'content through a parent folder' => ['/cache/../content/home/page.json'];
        yield 'content through index.php' => ['/index.php/../content/home/page.json'];
        yield 'the content folder' => ['/content/'];
        yield 'the content folder without its slash' => ['/content'];
        yield 'a nested .git' => ['/content/home/.git/config'];
        yield 'a nested .git in upper case' => ['/content/home/.GIT/config'];
        yield 'the Change log' => ['/content/.changes/log/0000/00000001.json'];
        yield 'the Change log folder' => ['/content/.changes/log/'];
        yield 'a pending Change set' => ['/content/.changes/pending/cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z.json'];
        yield 'the Site lock' => ['/content/.changes/lock'];
        yield 'the content format' => ['/content/.changes/format.json'];
        yield 'accounts in content' => ['/content/.accounts/anna.json'];
        yield 'accounts' => ['/accounts/anna.json'];
        yield 'accounts in upper case' => ['/ACCOUNTS/anna.json'];
        yield 'tokens' => ['/content/.tokens/tk_anna.json'];
        yield 'a token file' => ['/deploy-token.txt'];
        yield 'config as PHP' => ['/config.php'];
        yield 'config as PHP in upper case' => ['/CONFIG.PHP'];
        yield 'config as JSON' => ['/config.json'];
        yield '.env' => ['/.env'];
        yield '.git' => ['/.git/config'];
        yield '.git in mixed case' => ['/.Git/HEAD'];
        yield 'a backup' => ['/backups/2026-12-20.tar.gz'];
        yield '.htaccess' => ['/.htaccess'];
        yield '.htaccess in upper case' => ['/.HTACCESS'];
        yield 'the release pointer' => ['/pointers/00000001-test'];
        yield 'the release bootstrap' => ['/releases/test/bootstrap.php'];
        yield 'the Schema' => ['/releases/test/site/schema.php'];
        yield 'the Site\'s config' => ['/releases/test/site/config.php'];
        yield 'the SMTP password' => ['/storage/smtp.json'];
        yield 'PHP in a release' => ['/releases/test/site/secret.php'];
        yield 'a template' => ['/releases/test/site/templates/seite.php'];
        yield 'vendor' => ['/releases/test/vendor/autoload.php'];
        yield 'a cache file by name' => ['/cache/index.html'];
        yield 'a cache file as a folder' => ['/cache/index.html/'];
        yield 'a cache file, percent-encoded' => ['/%63ache/index.html'];
        yield 'a cache file behind two slashes' => ['//cache/index.html'];
        yield 'a cache file through a parent folder' => ['/termine/../cache/index.html'];
        yield 'a cache file through index.php' => ['/index.php/../cache/index.html'];
        yield 'a cache file in upper case' => ['/CACHE/index.html'];
        yield 'the cache folder' => ['/cache/'];
        yield 'the cache folder without its slash' => ['/cache'];
        yield 'the stored wake-up' => ['/cache/.wake'];
        yield 'Apache\'s zone' => ['/cache/.zone'];
        yield 'the doctor check\'s probe file' => ['/cache/.time-probe'];
        yield 'a media record' => ['/media/md_01JFQ9MED1A000000000000000/media.json'];
    }

    #[DataProvider('deniedPaths')]
    public function testThePathIsDenied(string $path): void
    {
        foreach (self::SECRETS as $file) {
            $this->plant($file, match (true) {
                str_ends_with($file, '.php') => "<?php echo 'SECRET-' . 'EXECUTED';\n// SECRET-SOURCE\n",
                // A log entry the renderer reads, since the log's head moved.
                str_contains($file, '/log/') => json_encode(['seq' => 1, 'id' => 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z', 'format' => 2, 'author' => 'user:anna', 'appliedAt' => '2026-12-20T12:00:00Z', 'note' => 'SECRET-SOURCE', 'changes' => []], JSON_THROW_ON_ERROR),
                default => "SECRET-SOURCE\n",
            });
        }
        $this->get('/');

        $response = $this->get($path);

        self::assertContains($response['status'], [403, 404], $response['body']);
        self::assertStringNotContainsString('SECRET', $response['body']);
    }

    public function testNoRequestHeaderOpensTheCacheFolder(): void
    {
        $this->get('/');
        $headers = [];
        foreach (['Lep-Cache', 'LEP_CACHE', 'Redirect-Lep-Cache', 'REDIRECT_LEP_CACHE', 'Redirect-Redirect-Lep-Cache', 'Redirect-Status', 'Leporello-Cache-Gone', 'HTTP_leporello_cache_gone'] as $name) {
            $headers[$name] = '1';
        }

        foreach (['/cache/index.html', '/cache/.wake', '/cache/'] as $path) {
            $response = $this->get($path, $headers);
            self::assertSame(404, $response['status'], $path);
            self::assertSame('index.php', $this->lastServed(), $path);
        }
        $draft = "$this->site/content/kontakt/page.json";
        file_put_contents($draft, str_replace('"status": "listed"', '"status": "draft"', (string) file_get_contents($draft)));
        self::assertSame([404, 404], [$this->get('/kontakt/', $headers)['status'], $this->get('/cache/kontakt/index.html', $headers)['status']]);
    }

    public function testAnErrorPageIsHtmlWithNoCache(): void
    {
        $response = $this->get('/gibt-es-nicht/');

        self::assertSame(404, $response['status']);
        self::assertSame('no-cache', $response['headers']['cache-control']);
        self::assertFileDoesNotExist("$this->site/cache/gibt-es-nicht/index.html");
    }

    public function testAfterAPublishTheNextGetShowsTheChange(): void
    {
        $this->get('/');
        $this->get('/');
        self::assertSame('cache/index.html', $this->lastServed());

        $this->publish('cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z', [self::title(self::HOME, self::HOME_TITLE, 'Frisch aus dem Ofen')]);
        $response = $this->get('/');

        self::assertStringContainsString('<h1 data-field="title">Frisch aus dem Ofen</h1>', $response['body']);
    }

    public function testAfterDueTheNextGetShowsTheChange(): void
    {
        $this->get('/');
        $id = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z';
        $this->plant("content/.changes/pending/$id.json", json_encode([
            'id' => $id,
            'status' => 'approved',
            'format' => 2,
            'author' => 'user:anna',
            'publishAt' => '2027-12-24T08:00:00Z',
            'changes' => [self::title(self::HOME, self::HOME_TITLE, 'Frohe Weihnachten')],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        [$exitCode, $stdout] = $this->leporello(['due'], ['LEPORELLO_TEST_NOW' => '2027-12-24T08:00:00Z']);
        self::assertSame(0, $exitCode, $stdout);
        $response = $this->get('/');

        self::assertStringContainsString('<h1 data-field="title">Frohe Weihnachten</h1>', $response['body']);
    }

    public function testAfterAdoptTheNextGetShowsTheHandEdit(): void
    {
        $this->publish('cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z', [self::title(self::HOME, self::HOME_TITLE, 'Frisch aus dem Ofen')]);
        $this->get('/');
        $this->get('/');
        self::assertSame('cache/index.html', $this->lastServed());
        $this->plant('content/home/page.json', str_replace('Frisch aus dem Ofen', 'Von Hand gebacken', $this->read('content/home/page.json')));

        [$exitCode, $stdout] = $this->leporello(['adopt']);
        self::assertSame(0, $exitCode, $stdout);
        $response = $this->get('/');

        self::assertStringContainsString('<h1 data-field="title">Von Hand gebacken</h1>', $response['body']);
    }

    public function testAPublishThatMovesOrDeletesPagesTakesTheirOldPathsOutOfTheCache(): void
    {
        foreach (['/termine/', '/termine/brotbackkurs/', '/kontakt/'] as $path) {
            $this->get($path);
            $this->get($path);
            self::assertSame('cache' . $path . 'index.html', $this->lastServed());
        }

        [$exitCode, $stdout] = $this->publish('cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z', [
            ['page' => self::TERMINE, 'field' => '$path', 'before' => 'termine', 'after' => 'veranstaltungen'],
            ['page' => self::KONTAKT, 'field' => '$path', 'before' => 'kontakt', 'after' => null],
            ['page' => self::KONTAKT, 'field' => '$page', 'before' => json_decode($this->read('content/kontakt/page.json')), 'after' => null],
        ]);
        self::assertSame(0, $exitCode, $stdout);

        // PHP answers each old path, with a redirect or Gone, so none of them is served from the cache.
        self::assertSame(301, $this->get('/termine/')['status']);
        self::assertSame('index.php', $this->lastServed());
        self::assertSame(301, $this->get('/termine/brotbackkurs/')['status']);
        self::assertSame('index.php', $this->lastServed(), 'A moved Page takes the Pages below it along.');
        self::assertStringContainsString('<h1 data-field="title">Brotbackkurs</h1>', $this->get('/veranstaltungen/brotbackkurs/')['body']);
        self::assertSame(410, $this->get('/kontakt/')['status']);
        self::assertSame('index.php', $this->lastServed());
        self::assertStringContainsString('<h1 data-field="title">Termine</h1>', $this->get('/veranstaltungen/')['body']);
        self::assertSame('index.php', $this->lastServed());
        $this->get('/veranstaltungen/');
        self::assertSame('cache/veranstaltungen/index.html', $this->lastServed(), 'A moved Page is cached at its new path.');
    }

    public function testAPublishThatMovesAPageUpdatesTheCachedLinksToIt(): void
    {
        $this->plant('content/aktuelles/page.json', (string) file_get_contents(__DIR__ . '/fixtures/artikel.page.json'));
        $this->get('/aktuelles/');
        self::assertStringContainsString('<a href="/termine/brotbackkurs/#anmeldung">', $this->get('/aktuelles/')['body']);
        self::assertSame('cache/aktuelles/index.html', $this->lastServed());

        [$exitCode, $stdout] = $this->publish('cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z', [
            ['page' => 'pg_01JFQ9BR0T0000000000000000', 'field' => '$path', 'before' => 'termine/brotbackkurs', 'after' => 'termine/brotkurs'],
        ]);
        self::assertSame(0, $exitCode, $stdout);

        self::assertStringContainsString('<a href="/termine/brotkurs/#anmeldung">', $this->get('/aktuelles/')['body']);
    }

    public function testAnEnglishPageIsCachedUnderItsEnglishUrlAndFollowsItsTranslations(): void
    {
        $events = ['page' => self::TERMINE, 'field' => '$slug', 'lang' => 'en', 'before' => null, 'after' => ['value' => 'events', 'source' => self::source('termine')]];
        $title = ['page' => self::TERMINE, 'field' => 'title', 'lang' => 'en', 'before' => null, 'after' => ['value' => 'Events', 'source' => self::source('Termine')]];
        [$exitCode, $stdout] = $this->publish('cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z', [$events, $title]);
        self::assertSame(0, $exitCode, $stdout);
        $this->get('/en/events/');
        $this->get('/termine/');
        $this->get('/en/events/');
        self::assertSame('cache/en/events/index.html', $this->lastServed());

        $retitled = ['value' => 'Dates', 'source' => self::source('Termine')];
        [$exitCode, $stdout] = $this->publish('cs_01JFQ8M3XK7T9V2B5N4R6W8Y1A', [['after' => $retitled, 'before' => $title['after']] + $title]);
        self::assertSame(0, $exitCode, $stdout);
        self::assertStringContainsString('<h1 data-field="title">Dates</h1>', $this->get('/en/events/')['body']);
        self::assertSame('index.php', $this->lastServed(), 'Publish takes the English page out of the cache too.');

        [$exitCode, $stdout] = $this->publish('cs_01JFQ8M3XK7T9V2B5N4R6W8Y2B', [
            ['before' => $events['after'], 'after' => null] + $events,
            ['before' => $retitled, 'after' => null] + $title,
        ]);
        self::assertSame(0, $exitCode, $stdout);
        self::assertSame(302, $this->get('/en/events/')['status']);
        self::assertSame('index.php', $this->lastServed(), 'A Page without English has no English page in the cache.');
        $redirect = $this->get('/en/termine/');
        self::assertSame(302, $redirect['status']);
        self::assertSame('/termine/', $redirect['headers']['location']);
        self::assertStringNotContainsString('hreflang', $this->get('/termine/')['body']);
    }

    public function testAPageThatGainsAnEnglishTranslationUpdatesTheCachedEnglishLinksToIt(): void
    {
        $kurs = 'pg_01JFQ9BR0T0000000000000000';
        $this->plant('content/aktuelles/page.json', (string) file_get_contents(__DIR__ . '/fixtures/artikel.page.json'));
        $text = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [
            ['type' => 'text', 'marks' => [['type' => 'link', 'attrs' => ['href' => $kurs]]], 'text' => 'Bread class'],
        ]]]];
        [$exitCode, $stdout] = $this->publish('cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z', [
            ['page' => 'pg_01JFQ9NEWS0000000000000000', 'field' => 'text', 'lang' => 'en', 'before' => null, 'after' => ['value' => $text, 'source' => self::source('')]],
        ]);
        self::assertSame(0, $exitCode, $stdout);
        $this->get('/en/aktuelles/');
        self::assertStringContainsString('<a href="/termine/brotbackkurs/">', $this->get('/en/aktuelles/')['body']);
        self::assertSame('cache/en/aktuelles/index.html', $this->lastServed());

        [$exitCode, $stdout] = $this->publish('cs_01JFQ8M3XK7T9V2B5N4R6W8Y1A', [
            ['page' => $kurs, 'field' => 'title', 'lang' => 'en', 'before' => null, 'after' => ['value' => 'Bread baking class', 'source' => self::source('Brotbackkurs')]],
        ]);
        self::assertSame(0, $exitCode, $stdout);

        self::assertStringContainsString('<a href="/en/termine/brotbackkurs/">', $this->get('/en/aktuelles/')['body']);
    }

    public function testAPublishThatChangesAPageInTheMenuTakesEveryPageOutOfTheCache(): void
    {
        $this->get('/termine/');
        $this->get('/termine/');
        self::assertSame('cache/termine/index.html', $this->lastServed());

        [$exitCode, $stdout] = $this->publish('cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z', [self::title(self::KONTAKT, 'Kontakt', 'So finden Sie uns')]);
        self::assertSame(0, $exitCode, $stdout);

        self::assertStringContainsString('<a href="/kontakt/">So finden Sie uns</a>', $this->get('/termine/')['body']);
    }

    public function testAMediaChangeTakesThePagesThatShowItOutOfTheCacheAndOldUrlsStillRedirect(): void
    {
        $image = $this->showTheCourseImage();
        [$exitCode, $stdout] = $this->publish('cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z', [
            ['page' => self::KONTAKT, 'field' => '$path', 'before' => 'kontakt', 'after' => 'anfahrt'],
        ]);
        self::assertSame(0, $exitCode, $stdout);
        $paths = ['/', '/termine/', '/termine/brotbackkurs/', '/anfahrt/'];
        foreach ($paths as $path) {
            $this->get($path);
            $this->get($path);
            self::assertSame('cache' . $path . 'index.html', $this->lastServed());
        }

        [$exitCode, $stdout, $stderr] = $this->leporello(['media:replace', $image, __DIR__ . '/fixtures/media/foto-neu.jpg']);
        self::assertSame(0, $exitCode, $stdout);
        self::assertSame('', $stderr, 'Re-rendering after a media change fails on nothing.');

        foreach ($paths as $path) {
            self::assertSame($path !== '/termine/brotbackkurs/', is_file("$this->site/cache{$path}index.html"), "Only the course shows the photo, not $path.");
        }
        $course = $this->get('/termine/brotbackkurs/');
        self::assertSame('index.php', $this->lastServed());
        $record = self::decode($this->read("media/$image/media.json"));
        self::assertIsArray($record['file']);
        self::assertIsString($record['file']['name']);
        self::assertStringContainsString('<img src="/media/' . $image . '/' . $record['file']['name'] . '">', $course['body']);
        foreach ($paths as $path) {
            self::assertSame(200, $this->get($path)['status'], $path);
            $this->get($path);
            self::assertSame('cache' . $path . 'index.html', $this->lastServed());
        }
        $moved = $this->get('/kontakt/');
        self::assertSame(301, $moved['status']);
        self::assertSame('/anfahrt/', $moved['headers']['location']);
        self::assertSame(302, $this->get('/en/termine/')['status']);
    }

    public function testADueMediaChangeGoesLiveAndTheNextGetRendersThePagesThatShowIt(): void
    {
        $image = $this->showTheCourseImage();
        $this->get('/termine/brotbackkurs/');
        $this->get('/termine/brotbackkurs/');
        self::assertSame('cache/termine/brotbackkurs/index.html', $this->lastServed());
        $id = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y1A';
        $this->plant("content/.changes/pending/$id.json", json_encode([
            'id' => $id,
            'status' => 'approved',
            'format' => 2,
            'author' => 'user:anna',
            'publishAt' => '2027-12-24T08:00:00Z',
            'changes' => [
                ['page' => $image, 'field' => 'alt', 'lang' => 'de', 'before' => null, 'after' => 'Ein Dinkelbrot'],
            ],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        [$exitCode, $stdout, $stderr] = $this->leporello(['due'], ['LEPORELLO_TEST_NOW' => '2027-12-24T08:00:00Z']);

        self::assertSame(0, $exitCode, $stdout);
        self::assertSame('', $stderr);
        $due = self::decode($stdout);
        self::assertSame([['result' => 'live', 'id' => $id, 'seq' => 3]], $due['applied']);
        self::assertNull($due['nextWakeUp']);
        $record = self::decode($this->read("media/$image/media.json"));
        self::assertIsArray($record['fields']);
        self::assertSame('Ein Dinkelbrot', $record['fields']['alt']);
        self::assertSame(200, $this->get('/termine/brotbackkurs/')['status']);
        self::assertSame('index.php', $this->lastServed(), 'The Page that shows the file renders again.');
        $this->get('/termine/brotbackkurs/');
        self::assertSame('cache/termine/brotbackkurs/index.html', $this->lastServed());
    }

    public function testVisitorsWhoWaitForTheSamePageShareOneRender(): void
    {
        $template = $this->release() . '/site/templates/seite.php';
        $renders = "$this->site.renders";
        file_put_contents($template, sprintf('<?php file_put_contents(%s, "x", FILE_APPEND); usleep(500_000) ?>', var_export($renders, true)), FILE_APPEND);

        $visits = [];
        for ($i = 0; $i < 4; $i++) {
            $socket = stream_socket_client("tcp://$this->address", $errorCode, $error, 5);
            self::assertIsResource($socket, (string) $error);
            stream_set_timeout($socket, 60);
            fwrite($socket, "GET /kontakt/ HTTP/1.0\r\nHost: " . self::HOST . "\r\n\r\n");
            $visits[] = $socket;
        }
        foreach ($visits as $socket) {
            self::assertStringContainsString('<h1 data-field="title">Kontakt</h1>', (string) stream_get_contents($socket));
        }

        self::assertSame('x', file_get_contents($renders));
        unlink($renders);
    }

    public function testAPublishRendersNoPageHoweverManyShowTheChange(): void
    {
        // The menu shows every Page's title, and each render leaves a line.
        $layout = $this->release() . '/site/layout.php';
        $renders = "$this->site.renders";
        file_put_contents($layout, sprintf("<?php file_put_contents(%s, \"x\\n\", FILE_APPEND); foreach (\$menu as \$item) { foreach (\$item->page()->children() as \$child) { echo \$child->title(); } } ?>\n%s", var_export($renders, true), file_get_contents($layout)));
        $paths = ['/', '/kontakt/', '/termine/', '/termine/brotbackkurs/'];
        array_map($this->get(...), $paths);
        self::assertCount(4, (array) file($renders));

        [$exitCode, $stdout] = $this->publish('cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z', [self::title('pg_01JFQ9BR0T0000000000000000', 'Brotbackkurs', 'Sauerteigkurs')]);

        self::assertSame(0, $exitCode, $stdout);
        self::assertCount(4, (array) file($renders), 'A host stops a request after 30 seconds, and a Site can have a thousand Pages.');
        foreach ($paths as $path) {
            self::assertStringContainsString('Sauerteigkurs', $this->get($path)['body'], $path);
        }
        unlink($renders);
    }

    public function testAKillAfterAFileChangedLeavesNoCachedPageFromBefore(): void
    {
        $image = $this->showTheCourseImage();
        $alt = static fn (?string $from, string $to): array => [['page' => $image, 'field' => 'alt', 'before' => $from, 'after' => $to]];
        [, $stdout, $trace] = $this->publish('cs_01JFQ8M3XK7T9V2B5N4R6W8Y4D', $alt(null, 'Ein Dinkelbrot'), ['LEPORELLO_TEST_TRACE' => '1']);
        self::assertSame(1, preg_match('/crash point (\d+) finished/', $trace, $finished), $stdout . $trace);
        $this->get('/termine/brotbackkurs/');
        $this->get('/termine/brotbackkurs/');
        self::assertSame('cache/termine/brotbackkurs/index.html', $this->lastServed());

        [$exitCode] = $this->publish('cs_01JFQ8M3XK7T9V2B5N4R6W8Y5E', $alt('Ein Dinkelbrot', 'Ein Roggenbrot'), ['LEPORELLO_TEST_CRASH_AT' => $finished[1] ?? '']);

        self::assertSame(9, $exitCode);
        self::assertSame(200, $this->get('/termine/brotbackkurs/')['status']);
        self::assertSame('index.php', $this->lastServed(), 'Apache no longer has the page from before.');
    }

    public function testAKillWhileAPublishClearsTheCacheConvergesOnTheNextRequest(): void
    {
        $this->get('/');
        $this->get('/termine/');
        $home = static fn (string $from, string $to): array => [self::title(self::HOME, $from, $to), self::title(self::TERMINE, "Termine $from", "Termine $to")];
        [, $stdout, $trace] = $this->publish('cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z', [self::title(self::HOME, self::HOME_TITLE, 'eins'), self::title(self::TERMINE, 'Termine', 'Termine eins')], ['LEPORELLO_TEST_TRACE' => '1']);
        // The cache's seq is the first file written once the set is finished: the kill comes when the Pages are gone and it still says the old seq.
        self::assertSame(1, preg_match('/ finished \d+\ncrash point (\d+) temp-written/', $trace, $seq), $stdout . $trace);
        $this->get('/');
        $this->get('/termine/');

        [$exitCode] = $this->publish('cs_01JFQ8M3XK7T9V2B5N4R6W8Y1A', $home('eins', 'zwei'), ['LEPORELLO_TEST_CRASH_AT' => $seq[1] ?? '']);

        self::assertSame(9, $exitCode);
        self::assertSame("1\n", $this->read('cache/.seq'));
        self::assertFileDoesNotExist("$this->site/cache/index.html");
        foreach (['/' => 'zwei', '/termine/' => 'Termine zwei'] as $path => $title) {
            for ($visit = 0; $visit < 2; $visit++) {
                self::assertStringContainsString("<h1 data-field=\"title\">$title</h1>", $this->get($path)['body']);
            }
            self::assertStringStartsWith('cache/', $this->lastServed());
        }
        self::assertSame("2\n", $this->read('cache/.seq'));
    }

    public function testAVisitorGetsThePageWhileItsCachedFileIsDeleted(): void
    {
        $this->get('/');
        $visitors = new Hammer($this->address, 'backstube-moewe.test', ['/']);
        $visitors->runWhileTheyGo("$this->site/cache/index.html");

        $report = $visitors->report([]);
        self::assertGreaterThan(100, $report['pages']);
        self::assertSame([], $report['failed'], $this->serverLog());
    }

    public function testAVisitBetweenAKillAndItsRecoveryLeavesNoStaleMenuBehind(): void
    {
        $this->get('/');
        self::assertStringContainsString('<a href="/kontakt/">Kontakt</a>', $this->read('cache/index.html'));
        self::assertSame(0, $this->leporello(['media:uses'])[0]);
        $id = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z';

        [$exitCode] = $this->publish($id, [self::title('pg_01JFQ9K0NTAKT0000000000000', 'Kontakt', 'So finden Sie uns')], ['LEPORELLO_TEST_CRASH_AT' => '3']);

        self::assertSame(9, $exitCode);
        self::assertFileExists("$this->site/content/.changes/log/0000/00000001.json", 'Live, but on no Page yet.');
        self::assertStringContainsString('"Kontakt"', $this->read('content/kontakt/page.json'));

        $termine = $this->get('/termine/');
        self::assertSame('index.php', $this->lastServed());
        $menu = '<a href="/kontakt/">So finden Sie uns</a>';
        self::assertStringContainsString($menu, $termine['body'], 'The visit finishes the Publish before it renders.');
        self::assertStringContainsString($menu, $this->get('/')['body']);
        self::assertFileDoesNotExist("$this->site/content/.changes/pending/$id.json");
    }

    /**
     * Writes a pending Change set and publishes it with the CLI in the docroot.
     *
     * @param list<array<string, mixed>> $changes
     * @param array<string, string> $env
     * @return array{int, string, string}
     */
    private function publish(string $id, array $changes, array $env = []): array
    {
        $this->plant("content/.changes/pending/$id.json", json_encode([
            'id' => $id,
            'status' => 'editing',
            'format' => 2,
            'author' => 'user:anna',
            'changes' => $changes,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        return $this->leporello(['publish', $id], $env);
    }

    /**
     * Imports a photo and makes it the course's image, which its Template now shows.
     *
     * @return string the photo's media ID
     */
    private function showTheCourseImage(): string
    {
        $template = $this->release() . '/site/templates/termin.php';
        file_put_contents($template, "<img src=\"<?= \$page->bild ?>\">\n", FILE_APPEND);
        [$exitCode, $stdout] = $this->leporello(['media:import', __DIR__ . '/fixtures/media/foto.jpg']);
        self::assertSame(0, $exitCode, $stdout);
        $image = self::decode($stdout)['media'];
        self::assertIsString($image);
        [$exitCode, $stdout] = $this->publish('cs_01JFQ8M3XK7T9V2B5N4R6W8Y2B', [
            ['page' => 'pg_01JFQ9BR0T0000000000000000', 'field' => 'bild', 'lang' => 'de', 'before' => 'md_01JFQB00000000000000000000', 'after' => $image],
        ]);
        self::assertSame(0, $exitCode, $stdout);

        return $image;
    }

    /** @return array<string, mixed> */
    private static function title(string $page, string $before, string $after): array
    {
        return ['page' => $page, 'field' => 'title', 'lang' => 'de', 'before' => $before, 'after' => $after];
    }

    /** The source hash of a string, as the spec defines it. */
    private static function source(string $value): string
    {
        return substr(hash('sha256', json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)), 0, 16);
    }

    private function plant(string $file, string $bytes): void
    {
        $path = "$this->site/$file";
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $bytes);
    }
}
