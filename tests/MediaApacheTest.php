<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Seam 2 on Apache: the media library is served as static files of allowlisted types, and never runs PHP. */
#[Group('apache')]
final class MediaApacheTest extends TestCase
{
    use ApacheWebspace;
    use OldAddresses;
    use TestImages;

    private const string FIXTURES = __DIR__ . '/fixtures/media';

    public function testAnImageIsServedByApacheWithNosniff(): void
    {
        [$id, $name] = $this->import('foto.jpg');

        $response = $this->get("/media/$id/$name");

        self::assertSame(200, $response['status'], $this->serverLog());
        self::assertSame("media/$id/$name", $this->lastServed(), 'Apache serves the file itself, not PHP.');
        self::assertSame($this->read("media/$id/$name"), $response['body']);
        self::assertSame('image/jpeg', $response['headers']['content-type']);
        self::assertSame('nosniff', $response['headers']['x-content-type-options']);
        self::assertArrayNotHasKey('content-disposition', $response['headers']);
    }

    public function testEachWrittenWidthIsServedByApacheAndAnyOtherWidthIsNotFound(): void
    {
        $upload = "$this->site.upload.jpg";
        file_put_contents($upload, self::photo(1200, 800));
        [$exitCode, $stdout] = $this->leporello(['media:import', $upload]);
        unlink($upload);
        self::assertSame(0, $exitCode, $stdout);
        $id = self::decode($stdout)['media'];
        self::assertIsString($id);
        $record = self::decode($this->read("media/$id/media.json"));
        self::assertIsArray($record['file']);
        $master = $record['file']['name'];
        self::assertIsString($master);
        $stem = substr($master, 0, 16);

        foreach (["$stem-960.jpg" => 'image/jpeg', "$stem-1200.webp" => 'image/webp'] as $name => $type) {
            $response = $this->get("/media/$id/$name");
            self::assertSame(200, $response['status'], $this->serverLog());
            self::assertSame("media/$id/$name", $this->lastServed(), 'Apache serves the file itself, not PHP.');
            self::assertSame($type, $response['headers']['content-type']);
            self::assertSame($this->read("media/$id/$name"), $response['body']);
        }
        foreach (["$stem-500.jpg", "$stem-1600.jpg", "$stem-0480.jpg", "$stem-480.jpeg", "$stem-480.JPG"] as $name) {
            self::assertSame(404, $this->get("/media/$id/$name")['status'], $name);
        }
    }

    public function testAPdfIsServedAsAnAttachment(): void
    {
        [$id, $name] = $this->import('flyer.pdf');

        $response = $this->get("/media/$id/$name");

        self::assertSame(200, $response['status'], $this->serverLog());
        self::assertSame('application/pdf', $response['headers']['content-type']);
        self::assertSame('attachment', $response['headers']['content-disposition']);
        self::assertSame('nosniff', $response['headers']['x-content-type-options']);
    }

    public function testADocumentsAddressEndsInItsTitleAndTheOneFromBeforeStillWorks(): void
    {
        [$id, $stem] = ['md_01JFQD00000000000000000000', '0c57c5334ee55103'];
        $name = "$stem.pdf";
        $record = "$this->site/media/$id/media.json";
        file_put_contents($record, str_replace('"Preisliste"', '"Anmeldung: Förderverein / 2027 (neu).pdf"', (string) file_get_contents($record)));

        file_put_contents($this->release() . '/site/templates/termin.php', "<a href=\"<?= \$page->anmeldung ?>\">Anmeldung</a>\n", FILE_APPEND);
        $page = "$this->site/content/termine/brotbackkurs/page.json";
        file_put_contents($page, (string) preg_replace('/"anmeldung": "[^"]*"/', "\"anmeldung\": \"$id\"", (string) file_get_contents($page)));

        self::assertSame(1, preg_match('~href="(/media/[^"]+)"~', $this->get('/termine/brotbackkurs/')['body'], $match));
        $url = $match[1] ?? '';
        self::assertSame("/media/$id/$stem/Anmeldung-Förderverein-2027-neu.pdf", rawurldecode($url));
        foreach ([$url, "/media/$id/$stem/Anderer-Titel.pdf", "/media/$id/$name"] as $address) {
            $response = $this->get($address);
            self::assertSame([200, 'application/pdf', 'attachment', 'nosniff'], [$response['status'], $response['headers']['content-type'] ?? null, $response['headers']['content-disposition'] ?? null, $response['headers']['x-content-type-options'] ?? null], $address);
            self::assertSame($this->read("media/$id/$name"), $response['body']);
            self::assertSame("media/$id/$name", $this->lastServed(), 'Apache serves the file itself, not PHP.');
        }

        $file = "$this->site.neu.pdf";
        file_put_contents($file, $this->read("media/$id/$name") . "\n");
        [$exit, $stdout] = $this->leporello(['media:replace', $id, $file]);
        unlink($file);
        self::assertSame(0, $exit, $stdout);
        $new = $this->get($url);
        self::assertSame(302, $new['status'], 'An address someone sent around leads to the version of today.');
        $to = $new['headers']['location'] ?? self::fail('It names no address.');
        self::assertStringEndsWith('/Anmeldung-F%C3%B6rderverein-2027-neu.pdf', $to);
        self::assertSame(200, $this->get((string) strstr($to, '/media/'))['status']);
        foreach (["/media/$id/$stem/", "/media/$id/$stem/x.php", '/media/md_01JFQ9MED1A000000000000000/0123456789abcdef/x.pdf'] as $none) {
            self::assertSame(404, $this->get($none)['status'], $none);
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function playedFiles(): iterable
    {
        yield 'an MP3' => ['gespraech.mp3', 'audio/mpeg'];
        yield 'an M4A' => ['ton.m4a', 'audio/mp4'];
        yield 'a WAV' => ['gespraech.wav', 'audio/wav'];
        yield 'an MP4' => ['film.mp4', 'video/mp4'];
        yield 'a GIF' => ['bewegt.gif', 'image/gif'];
    }

    #[DataProvider('playedFiles')]
    public function testAPlayerGetsTheTypeAndAnyPartOfTheFileItAsksFor(string $fixture, string $type): void
    {
        [$id, $name] = $this->import($fixture);
        $bytes = $this->read("media/$id/$name");

        $whole = $this->get("/media/$id/$name");
        $part = $this->get("/media/$id/$name", ['Range' => 'bytes=1000-1099']);

        self::assertSame([200, $type, 'nosniff', 'bytes'], [$whole['status'], $whole['headers']['content-type'] ?? null, $whole['headers']['x-content-type-options'] ?? null, $whole['headers']['accept-ranges'] ?? null], $this->serverLog());
        self::assertSame($bytes, $whole['body']);
        self::assertArrayNotHasKey('content-disposition', $whole['headers'], 'It plays where it is, also by its own address.');
        self::assertSame([206, $type, 'bytes 1000-1099/' . strlen($bytes), substr($bytes, 1000, 100)], [$part['status'], $part['headers']['content-type'] ?? null, $part['headers']['content-range'] ?? null, $part['body']]);
        self::assertSame("media/$id/$name", $this->lastServed(), 'Apache serves the file itself, not PHP.');
    }

    public function testAnOldAddressLeadsToAFilm(): void
    {
        [$id, $name] = $this->import('film.mp4');
        $this->redirectOldAddresses(['/wp-content/uploads/hafen.mp4' => $id]);

        $old = $this->get('/wp-content/uploads/hafen.mp4', ['Range' => 'bytes=0-1']);

        self::assertSame(302, $old['status'], $this->serverLog());
        self::assertStringEndsWith("/media/$id/$name", $old['headers']['location'] ?? '');
        self::assertSame(206, $this->get("/media/$id/$name", ['Range' => 'bytes=0-1'])['status']);
    }

    /** @return iterable<string, array{string}> where a PHP file is planted, `<id>` standing for a real media folder */
    public static function plantedPhp(): iterable
    {
        yield 'in a media folder' => ['media/<id>/shell.php'];
        yield 'in a media folder in upper case' => ['media/<id>/shell.PHP'];
        yield 'under a server-style name' => ['media/<id>/0123456789abcdef.php'];
        yield 'with a double extension' => ['media/<id>/0123456789abcdef.php.jpg'];
        yield 'in the media folder itself' => ['media/shell.php'];
        yield 'as .phtml' => ['media/<id>/shell.phtml'];
        yield 'as .phar' => ['media/<id>/shell.phar'];
    }

    #[DataProvider('plantedPhp')]
    public function testAPhpFilePlantedInMediaIsNotExecuted(string $file): void
    {
        [$id] = $this->import('foto.jpg');
        $file = str_replace('<id>', $id, $file);
        file_put_contents("$this->site/$file", "<?php echo 'PLANTED-' . 'EXECUTED';\n");

        $response = $this->get("/$file");

        self::assertStringNotContainsString('PLANTED-EXECUTED', $response['body']);
        self::assertSame(404, $response['status']);
    }

    public function testPhpUnderAnAllowedNameIsServedAsBytesAndNeverRun(): void
    {
        [$id] = $this->import('foto.jpg');
        $name = '0123456789abcdef.jpg';
        file_put_contents("$this->site/media/$id/$name", "<?php echo 'PLANTED-' . 'EXECUTED';\n");

        $response = $this->get("/media/$id/$name");

        self::assertStringNotContainsString('PLANTED-EXECUTED', $response['body']);
        self::assertSame('image/jpeg', $response['headers']['content-type'] ?? null);
        self::assertSame('nosniff', $response['headers']['x-content-type-options'] ?? null);
    }

    /** @return iterable<string, array{string}> */
    public static function deniedMediaPaths(): iterable
    {
        yield 'the record' => ['/media/<id>/media.json'];
        yield 'the folder' => ['/media/<id>/'];
        yield 'the folder without its slash' => ['/media/<id>'];
        yield 'the library' => ['/media/'];
        yield 'the file in upper case' => ['/MEDIA/<id>/<name>'];
        yield 'the file with its extension in upper case' => ['/media/<id>/<NAME>'];
        yield 'the file through a parent folder' => ['/media/<id>/../<id>/media.json'];
    }

    #[DataProvider('deniedMediaPaths')]
    public function testOnlyTheFilesThemselvesAreServed(string $path): void
    {
        [$id, $name] = $this->import('foto.jpg');
        $path = str_replace(['<id>', '<name>', '<NAME>'], [$id, $name, strtoupper($name)], $path);

        $response = $this->get($path);

        self::assertSame(404, $response['status'], $path);
        self::assertStringNotContainsString('"format"', $response['body']);
    }

    public function testAFolderAnswersLikeAPathThatDoesNotExist(): void
    {
        [$id] = $this->import('foto.jpg');
        self::assertDirectoryExists("$this->site/content/home");

        foreach (["/media/$id" => '/media/nichtda', '/content/home' => '/content/nichtda', '/storage' => '/nichtda'] as $folder => $missing) {
            $answers = [];
            foreach ([$folder, $missing] as $path) {
                $response = $this->get($path);
                unset($response['headers']['date']);
                $answers[] = $response;
            }
            self::assertSame(404, $answers[0]['status'], $folder);
            self::assertEquals($answers[1], $answers[0], $folder);
        }
    }

    public function testADeletedFileIsNoLongerServed(): void
    {
        [$id, $name] = $this->import('foto.jpg');
        [$exitCode, $stdout] = $this->leporello(['media:delete', $id]);
        self::assertSame(0, $exitCode, $stdout);

        self::assertFileExists("$this->site/media/$id/$name");
        self::assertSame(404, $this->get("/media/$id/$name")['status']);
    }

    /** @return array{string, string} the media ID and the stored file's name */
    private function import(string $fixture): array
    {
        [$exitCode, $stdout] = $this->leporello(['media:import', self::FIXTURES . "/$fixture"]);
        self::assertSame(0, $exitCode, $stdout);
        $id = self::decode($stdout)['media'];
        self::assertIsString($id);
        $record = self::decode($this->read("media/$id/media.json"));
        self::assertIsArray($record['file']);
        self::assertIsString($record['file']['name']);

        return [$id, $record['file']['name']];
    }
}
