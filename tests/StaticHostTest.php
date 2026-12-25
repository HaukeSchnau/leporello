<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Seam 2, the phase 2 proof: the Export works on a plain static host. `public/` is served by a file
 * server that runs no PHP, Python's `http.server`, which reads no `.htaccess` either, and Apache with
 * mod_rewrite but no PHP, as a static shared host runs it.
 *
 * `LEPORELLO_TEST_PYTHON` names a Python 3 and `LEPORELLO_TEST_HTTPD` an Apache httpd. Without one,
 * its test is skipped; the flake sets both.
 */
final class StaticHostTest extends TestCase
{
    use FixtureSite {
        tearDown as private tearDownFixtureSite;
    }
    use RedirectChanges;
    use TestImages;
    use ExportHistory;
    use OldAddresses;
    use SchoolNews;
    use SearchPages;

    /** @var resource|null */
    private $server;

    private string $address;

    protected function tearDown(): void
    {
        if ($this->server !== null) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        $this->tearDownFixtureSite();
    }

    public function testEveryPageImageAssetAndRedirectWorksOnAFileServerWithoutPhpOrHtaccess(): void
    {
        $python = getenv('LEPORELLO_TEST_PYTHON');
        if ($python === false || !is_executable($python)) {
            self::markTestSkipped('Set LEPORELLO_TEST_PYTHON to a Python 3.');
        }
        $this->writeHistory();
        self::assertSame(0, $this->leporello(['export'])[0]);
        $this->address = self::freeAddress();
        $port = substr($this->address, strrpos($this->address, ':') + 1);
        $this->serve([$python, '-m', 'http.server', $port, '--bind', '127.0.0.1', '--directory', "$this->site/public"]);

        $followed = [];
        foreach (self::PAGES as $url) {
            $page = $this->get($url);
            self::assertSame(200, $page['status'], $url);
            self::assertSame($this->read("public{$url}index.html"), $page['body']);
            foreach (self::links($page['body']) as $link) {
                $followed[$link] = true;
            }
        }
        foreach (self::REDIRECTS as $url => ['location' => $location]) {
            $answer = $this->get($url);
            if ($location === null) {
                self::assertSame(404, $answer['status'], "$url is gone, and the host has no 410 without .htaccess.");
                continue;
            }
            self::assertSame(200, $answer['status'], $url);
            self::assertStringContainsString("<meta http-equiv=\"refresh\" content=\"0; url=$location\">", $answer['body'], $url);
            $followed[$location] = true;
        }

        $media = "/media/$this->photo/" . pathinfo($this->currentVersion($this->photo), PATHINFO_FILENAME) . '-1000.webp';
        self::assertArrayHasKey($media, $followed, 'The course Page shows its photo.');
        $stylesheets = array_filter(array_keys($followed), static fn (string $link): bool => str_starts_with($link, '/assets/') && str_ends_with($link, '.css'));
        self::assertCount(1, $stylesheets, 'Every Page links the CSS bundle.');
        foreach ($stylesheets as $css) {
            preg_match_all('~url\("([^"]+)"\)~', $this->get($css)['body'], $urls);
            self::assertNotSame([], $urls[1], 'The bundle names the font.');
            foreach ($urls[1] as $relative) {
                $followed["/assets/$relative"] = true;
            }
        }
        foreach (array_keys($followed) as $link) {
            $answer = $this->get($link);
            self::assertSame(200, $answer['status'], "$link, which an exported page names, answers.");
            if (str_starts_with($link, '/media/') || str_starts_with($link, '/assets/')) {
                self::assertSame($this->read("public$link"), $answer['body']);
            }
        }
        self::assertSame(200, $this->get('/sitemap.xml')['status']);
    }

    /** The addresses of site/redirects.php the tests below export, and where each leads. */
    private const array OLD = [
        '/alt' => ['pg_01JFQ9K0NTAKT0000000000000#unten', 301, '/impressum/#unten'],
        '/Über%20uns.html' => ['/backstube/', 301, '/backstube/'],
        '/laden' => ['https://laden.example/a%20b?x=$1', 301, 'https://laden.example/a%20b?x=$1'],
        '/bild.jpg' => ['md_01JFQB00000000000000000000', 302, '/media/md_01JFQB00000000000000000000/06d0819da0373ed5.jpg'],
        '/index.html' => ['/', 301, '/'],
        '/?p=1003' => ['pg_01JFQ9K0NTAKT0000000000000', 301, '/impressum/'],
        '/?foo.bar=1' => ['pg_01JFQ9K0NTAKT0000000000000', 301, '/impressum/'],
        '/?print' => ['/backstube/', 301, '/backstube/'],
        '/?datei=a/b:(c),%C3%BC' => ['/backstube/', 301, '/backstube/'],
        '/?p=77' => ['pg_01JFQ9ENTWVRF0000000000000', 404, null],
        '/backstube?id=7&x=a%20b' => ['https://laden.example/?y=1', 301, 'https://laden.example/?y=1'],
    ];

    #[Group('apache')]
    public function testOnApacheWithoutPhpAFeedHasItsTypeAndAnOldOneLeadsToIt(): void
    {
        $httpd = getenv('LEPORELLO_TEST_HTTPD');
        if ($httpd === false || !is_executable($httpd)) {
            self::markTestSkipped('Set LEPORELLO_TEST_HTTPD to an Apache httpd binary.');
        }
        $this->addSchoolNews($this->site);
        $this->publish(self::move($this->pageId('aktuelles'), 'aktuelles', 'neues'));
        self::assertSame(0, $this->leporello(['export'])[0]);
        $this->address = self::freeAddress();
        file_put_contents("$this->site.httpd.conf", $this->httpdConf(dirname($httpd, 2)));
        $this->serve([$httpd, '-f', "$this->site.httpd.conf", '-DFOREGROUND']);

        foreach (['/termine.ics' => 'text/calendar; charset=utf-8', '/neues.xml' => 'application/xml; charset=utf-8', '/neues/oberstufe/seite-2/' => 'text/html; charset=utf-8'] as $url => $type) {
            $answer = $this->get($url);
            self::assertSame([200, $type, 'no-cache'], [$answer['status'], $answer['headers']['content-type'] ?? null, $answer['headers']['cache-control'] ?? null], $url);
        }
        foreach (['/aktuelles.xml' => '/neues.xml', '/aktuelles/oberstufe/seite-2/' => '/neues/oberstufe/seite-2/'] as $old => $new) {
            $answer = $this->get($old);
            self::assertSame([301, "http://$this->address$new"], [$answer['status'], $answer['headers']['location'] ?? null], $old);
        }
        self::assertSame(404, $this->get('/neues/seite-4/')['status']);
    }

    public function testOnApacheWithoutPhpTheRedirectsAnswerWithTheirStatusAndTheErrorPagesComeInTheirLanguage(): void
    {
        $httpd = getenv('LEPORELLO_TEST_HTTPD');
        if ($httpd === false || !is_executable($httpd)) {
            self::markTestSkipped('Set LEPORELLO_TEST_HTTPD to an Apache httpd binary.');
        }
        $this->writeHistory();
        $this->redirectOldAddresses(array_map(static fn (array $old): string => $old[0], self::OLD) + ['/sitemap.xml' => '/backstube/']);
        mkdir("$this->site/content/entwurf");
        file_put_contents("$this->site/content/entwurf/page.json", '{"format": 2, "id": "pg_01JFQ9ENTWVRF0000000000000", "template": "seite", "status": "draft", "fields": {"title": "Entwurf"}}');
        self::assertSame(0, $this->leporello(['export'])[0]);
        $this->address = self::freeAddress();
        file_put_contents("$this->site.httpd.conf", $this->httpdConf(dirname($httpd, 2)));
        $this->serve([$httpd, '-f', "$this->site.httpd.conf", '-DFOREGROUND']);

        foreach (self::PAGES as $url) {
            $page = $this->get($url);
            self::assertSame(200, $page['status'], $url . "\n" . $this->serverLog());
            self::assertSame('text/html; charset=utf-8', $page['headers']['content-type'] ?? null);
            self::assertSame('no-cache', $page['headers']['cache-control'] ?? null);
        }
        foreach (self::OLD as $asked => [, $status, $location]) {
            if ($asked === '/index.html') {
                continue;
            }
            $answer = $this->get(str_replace('Ü', '%C3%9C', $asked));
            self::assertSame([$status, str_starts_with((string) $location, '/') ? "http://$this->address$location" : $location], [$answer['status'], $answer['headers']['location'] ?? null], $asked);
        }
        foreach (['/?x=1&print=', '/?datei=a%2fb%3A%28c%29%2C%c3%bc&x=1'] as $asked) {
            self::assertSame("http://$this->address/backstube/", $this->get($asked)['headers']['location'] ?? null, "$asked is the same address.");
        }
        foreach (['/?fooxbar=1', '/?foo_bar=1', '/?print=1', '/sitemap.xml'] as $asked) {
            self::assertSame(200, $this->get($asked)['status'], $asked);
        }
        self::assertSame(200, $this->get('/?p=10031')['status']);
        self::assertSame(200, $this->get('/media/md_01JFQB00000000000000000000/06d0819da0373ed5.jpg')['status'], 'The file only an old address leads to is there.');
        foreach (self::REDIRECTS as $url => ['status' => $status, 'location' => $location]) {
            foreach ([$url, $url === '/en/' ? '/en' : rtrim($url, '/')] as $asked) {
                $answer = $this->get($asked);
                self::assertSame($status, $answer['status'], $asked);
                if ($location !== null) {
                    self::assertSame("http://$this->address$location", $answer['headers']['location'] ?? null, "$asked goes to $location in one hop.");
                }
            }
        }
        self::assertStringContainsString('Diese Seite gibt es nicht mehr', $this->get('/aktion/')['body']);
        $missing = $this->get('/gab-es-nie/');
        self::assertSame(404, $missing['status']);
        self::assertStringContainsString('Seite nicht gefunden', $missing['body']);
        self::assertStringContainsString('Page not found', $this->get('/en/never-was/')['body']);
        self::assertSame(404, $this->get('/.export.json')['status']);

        $photo = $this->get("/media/$this->photo/" . pathinfo($this->currentVersion($this->photo), PATHINFO_FILENAME) . '-480.webp');
        self::assertSame(200, $photo['status']);
        self::assertSame('image/webp', $photo['headers']['content-type'] ?? null);
        self::assertSame('nosniff', $photo['headers']['x-content-type-options'] ?? null);
        self::assertSame('public, max-age=31536000, immutable', $photo['headers']['cache-control'] ?? null);
        preg_match('~/assets/site\.[0-9a-f]{16}\.css~', $this->get('/')['body'], $css);
        self::assertSame('text/css; charset=utf-8', $this->get($css[0] ?? '/assets/missing.css')['headers']['content-type'] ?? null);

        $manifest = $this->get('/search/de/manifest.json');
        self::assertSame(200, $manifest['status']);
        self::assertSame('application/json', $manifest['headers']['content-type'] ?? null);
        self::assertSame('no-cache', $manifest['headers']['cache-control'] ?? null);
        $version = self::decode($manifest['body'])['version'];
        self::assertIsString($version);
        $bucket = $this->get("/search/de/$version/m/0.gz");
        self::assertSame($this->read("public/search/de/$version/m/0.gz"), $bucket['body']);
        self::assertSame('application/gzip', $bucket['headers']['content-type'] ?? null);
        self::assertSame('public, max-age=31536000, immutable', $bucket['headers']['cache-control'] ?? null);
    }

    /** @return list<string> the root-relative URLs a page makes the browser fetch or follow, srcset candidates included */
    private static function links(string $html): array
    {
        preg_match_all('~\b(?:href|src)="(/(?!/)[^"]*)"~', $html, $attributes);
        preg_match_all('~\bsrcset="([^"]*)"~', $html, $srcsets);
        $links = $attributes[1];
        foreach ($srcsets[1] as $srcset) {
            foreach (explode(',', $srcset) as $candidate) {
                $links[] = explode(' ', trim($candidate))[0];
            }
        }

        return array_values(array_unique($links));
    }

    private function httpdConf(string $root): string
    {
        return <<<CONF
            ServerRoot $root
            ServerName localhost
            Listen $this->address
            LoadModule mpm_event_module modules/mod_mpm_event.so
            LoadModule unixd_module modules/mod_unixd.so
            LoadModule authz_core_module modules/mod_authz_core.so
            LoadModule dir_module modules/mod_dir.so
            LoadModule mime_module modules/mod_mime.so
            LoadModule headers_module modules/mod_headers.so
            LoadModule log_config_module modules/mod_log_config.so
            LoadModule rewrite_module modules/mod_rewrite.so
            PidFile $this->site.httpd.pid
            ErrorLog $this->site.server.log
            LogLevel warn
            TypesConfig /dev/null
            DirectoryIndex index.html
            DocumentRoot $this->site/public
            <Directory />
                AllowOverride None
                Require all denied
            </Directory>
            <Directory $this->site/public>
                AllowOverride All
                Require all granted
            </Directory>

            CONF;
    }

    /** @param list<string> $command */
    private function serve(array $command): void
    {
        $log = "$this->site.server.log";
        $server = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes);
        self::assertIsResource($server);
        $this->server = $server;
        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline) {
            $socket = @stream_socket_client("tcp://$this->address", $errorCode, $error, 1);
            if ($socket !== false) {
                fclose($socket);

                return;
            }
            self::assertTrue(proc_get_status($server)['running'], "The file server exited:\n" . $this->serverLog());
            usleep(20_000);
        }
        self::fail("The file server did not start:\n" . $this->serverLog());
    }

    private function serverLog(): string
    {
        return (string) @file_get_contents("$this->site.server.log");
    }

    /** @return array{status: int, headers: array<string, string>, body: string} header names in lower case */
    private function get(string $path): array
    {
        $socket = stream_socket_client("tcp://$this->address", $errorCode, $error, 5);
        self::assertIsResource($socket, "Could not connect to the file server: $error");
        stream_set_timeout($socket, 60);
        // HTTP/1.0, so the answer is never chunked and the server closes the connection after it.
        fwrite($socket, "GET $path HTTP/1.0\r\nHost: $this->address\r\n\r\n");
        $response = (string) stream_get_contents($socket);
        fclose($socket);
        [$head, $body] = explode("\r\n\r\n", $response, 2) + [1 => ''];
        $lines = explode("\r\n", $head);
        $headers = [];
        foreach (array_slice($lines, 1) as $line) {
            [$name, $value] = explode(':', $line, 2) + [1 => ''];
            $headers[strtolower(trim($name))] = trim($value);
        }

        return ['status' => (int) substr($lines[0], 9, 3), 'headers' => $headers, 'body' => $body];
    }

    private static function freeAddress(): string
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($probe);
        $address = (string) stream_socket_get_name($probe, false);
        fclose($probe);

        return $address;
    }
}
