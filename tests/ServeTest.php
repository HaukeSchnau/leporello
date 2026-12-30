<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/** Seam 1 and 2: `leporello serve` shows the Site in a repository to the person who builds it. */
final class ServeTest extends TestCase
{
    use FixtureSite {
        tearDown as private tearDownFixtureSite;
    }
    use SiteParts;

    /** @var resource|null */
    private $server;
    private string $url;
    private string $panel;

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        // The fixture's removal would follow them into the Site.
        array_map(unlink(...), array_filter(["$this->site/.leporello/releases/local", "$this->site/.leporello/content", "$this->site/.leporello/media"], is_link(...)));
        $this->tearDownFixtureSite();
    }

    public function testAnEditToTheRepositoryShowsAtOnceAndAMistakeIsNamed(): void
    {
        $this->serve();
        [$status, $home] = $this->get('/');
        self::assertSame(200, $status, $home);
        self::assertStringContainsString('Backstube Möwe', $home);
        self::assertStringEndsWith("*\n", $this->read('.leporello/.gitignore'), 'Git sees nothing of it.');

        $layout = "$this->site/site/layout.php";
        file_put_contents($layout, str_replace('</footer>', '<p>Neues Layout</p></footer>', (string) file_get_contents($layout)));
        self::assertStringContainsString('Neues Layout', $this->get('/')[1]);

        $page = "$this->site/content/home/page.json";
        file_put_contents($page, str_replace('Backstube Möwe', 'Backstube Lachmöwe', (string) file_get_contents($page)));
        self::assertStringContainsString('Backstube Lachmöwe', $this->get('/')[1]);

        file_put_contents("$this->site/site/theme.css", "\n.kopf { color: #123456; }\n", FILE_APPEND);
        [$status, $body] = $this->get('/');
        self::assertSame(500, $status);
        self::assertStringContainsString('color uses the colour #123456', $body);
    }

    public function testItsLinkOpensThePanelAsAnAdminAndNoOtherDoes(): void
    {
        $this->serve();
        self::assertSame(404, $this->get('/_leporello/serve/login/' . str_repeat('0', 32))[0]);
        [$status, , $headers] = $this->get((string) parse_url($this->panel, PHP_URL_PATH));
        self::assertSame(302, $status);
        if (preg_match('/^Set-Cookie: (leporello_session=[^;]+)/mi', $headers, $cookie) !== 1) {
            self::fail($headers);
        }

        [$status, $session] = $this->get('/panel/api/session', ["Cookie: $cookie[1]"]);

        self::assertSame(200, $status);
        self::assertSame('full', self::decode($session)['stage']);
        foreach (['/', '/search/de/manifest.json', (string) parse_url($this->panel, PHP_URL_PATH)] as $path) {
            self::assertSame(421, $this->get($path, ['Host: evil.test'])[0], $path);
        }
    }

    public function testItServesNoFileThatIsDeleted(): void
    {
        $this->serve();
        $photo = '/media/md_01JFQB00000000000000000000/06d0819da0373ed5.jpg';
        self::assertSame(200, $this->get($photo)[0]);

        unlink("$this->site/media/md_01JFQB00000000000000000000/media.json");

        self::assertSame(404, $this->get($photo)[0], 'Its bytes stay for the trash.');
    }

    public function testItTakesABodyAsLargeAsTheLargestFilm(): void
    {
        $this->serve();
        $address = (string) parse_url($this->url, PHP_URL_HOST) . ':' . parse_url($this->url, PHP_URL_PORT);
        $socket = stream_socket_client("tcp://$address", $errorCode, $error, 5);
        self::assertIsResource($socket, (string) $error);
        stream_set_timeout($socket, 60);
        fwrite($socket, "PUT /panel/api/media HTTP/1.0\r\nHost: $address\r\nContent-Length: " . (128 << 20) . "\r\n\r\n");
        $chunk = str_repeat("\0", 1 << 20);
        for ($i = 0; $i < 128; $i++) {
            fwrite($socket, $chunk);
        }

        self::assertStringContainsString(' 401 ', (string) fgets($socket), 'Leporello answers, which asks for a login first.');
    }

    public function testItServesAnyPartOfAFilmAsApacheDoes(): void
    {
        [$exitCode, $stdout] = $this->leporello(['media:import', __DIR__ . '/fixtures/media/film.mp4']);
        self::assertSame(0, $exitCode, $stdout);
        $id = self::decode($stdout)['media'];
        self::assertIsString($id);
        $file = self::decode($this->read("media/$id/media.json"))['file'];
        self::assertIsArray($file);
        self::assertIsString($file['name']);
        $path = "/media/$id/{$file['name']}";
        $bytes = $this->read(ltrim($path, '/'));
        $size = strlen($bytes);
        $this->serve();

        [$status, $body, $headers] = $this->get($path);
        self::assertSame([200, $bytes], [$status, $body]);
        self::assertStringContainsString("\nContent-Type: video/mp4\n", $headers);
        self::assertStringContainsString("\nAccept-Ranges: bytes\n", $headers);
        foreach (['bytes=0-1' => [0, 1], 'bytes=1000-' => [1000, $size - 1], 'bytes=-500' => [$size - 500, $size - 1], "bytes=9-$size" => [9, $size - 1]] as $range => [$from, $to]) {
            [$status, $body, $headers] = $this->get($path, ["Range: $range"]);
            self::assertSame([206, substr($bytes, $from, $to - $from + 1)], [$status, $body], $range);
            self::assertStringContainsString("\nContent-Range: bytes $from-$to/$size", $headers);
        }
        self::assertSame(416, $this->get($path, ["Range: bytes=$size-"])[0]);
    }

    public function testAPartAnIconAndAScriptShowOnThePageInTheKitAndInThePanelsPreview(): void
    {
        self::addParts($this->site);
        $this->serve();
        $cookie = preg_match('/^Set-Cookie: (leporello_session=[^;]+)/mi', $this->get((string) parse_url($this->panel, PHP_URL_PATH))[2], $found) === 1 ? $found[1] : self::fail('The link logs nobody in.');

        self::assertShowsParts($this->get('/backstube/')[1]);
        self::assertShowsParts($this->get('/panel/kit/', ["Cookie: $cookie"])[1]);
        [$status, $preview] = $this->get('/panel/api/pages/pg_01JFQ9ABSCHN1TTE0000000000/preview', ["Cookie: $cookie"]);
        self::assertSame(200, $status, $preview);
        self::assertShowsParts((string) preg_replace('~<span data-leporello-field="[^"]*">([^<]*)</span>~', '$1', $preview));

        foreach ([['held', self::SCRIPT, 'js', 'text/javascript; charset=utf-8'], ['telefon', self::ICON, 'svg', 'image/svg+xml']] as [$stem, $bytes, $ending, $type]) {
            [$status, $body, $headers] = $this->get('/assets/' . self::hashed($stem, $bytes, $ending));
            self::assertSame([200, $bytes], [$status, $body]);
            self::assertStringContainsStringIgnoringCase("Content-Type: $type", $headers);
            self::assertStringContainsString('Cache-Control: public, max-age=31536000, immutable', $headers);
        }
    }

    private function serve(): void
    {
        $port = (int) explode(':', FreeAddress::next())[1];
        $log = "$this->site.serve.log";
        $server = proc_open([PHP_BINARY, dirname(__DIR__) . '/bin/leporello', 'serve', (string) $port], [1 => ['file', "$this->site/serve.json", 'w'], 2 => ['file', $log, 'w']], $pipes, $this->site);
        self::assertIsResource($server);
        $this->server = $server;
        $deadline = microtime(true) + 30;
        while (($socket = @fsockopen('localhost', $port)) === false && microtime(true) < $deadline) {
            usleep(20_000);
        }
        self::assertIsResource($socket, (string) file_get_contents($log));
        unlink($log);
        $said = self::decode($this->read('serve.json'));
        self::assertIsString($said['site']);
        self::assertIsString($said['panel']);
        [$this->url, $this->panel] = [rtrim($said['site'], '/'), $said['panel']];
    }

    /**
     * @param list<string> $headers
     * @return array{int, string, string} status, body and headers
     */
    private function get(string $path, array $headers = []): array
    {
        $context = stream_context_create(['http' => ['header' => $headers, 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 60]]);
        $stream = fopen($this->url . $path, 'r', false, $context);
        self::assertIsResource($stream);
        $body = (string) stream_get_contents($stream);
        $answer = stream_get_meta_data($stream)['wrapper_data'] ?? null;
        self::assertIsArray($answer);
        $answer = array_values(array_filter($answer, is_string(...)));
        fclose($stream);

        return [(int) substr($answer[0], 9, 3), $body, implode("\n", $answer)];
    }
}
