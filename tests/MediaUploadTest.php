<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Seam 2: the panel's upload endpoint, `PUT /panel/api/media`. The browser has shrunk the photo
 * already; the server checks it, resizes it and adds it to the library as a live Change set.
 */
final class MediaUploadTest extends TestCase
{
    use SecondFactorLogin;
    use FirstAdmin;
    use TestFilms;
    use TestImages;
    use TestPdfs;
    use Webspace {
        setUp as private setUpWebspace;
    }

    private const string EMAIL = 'anna@backstube-moewe.test';
    private const string PASSWORD = 'Sauerteig seit 1987';

    private string $accountId;

    /** @var array{cookie: string, csrf: string} */
    private array $anna;

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->accountId = $this->createFirstAdmin(self::EMAIL, self::PASSWORD);
        $login = $this->finishLogin($this->request('POST', '/panel/api/login', ['Content-Type' => 'application/json'], (string) json_encode(['email' => self::EMAIL, 'password' => self::PASSWORD])), self::EMAIL);
        $this->anna = ['cookie' => self::cookieOf($login), 'csrf' => self::stringAt(self::decode($login['body']), 'csrf')];
    }

    public function testAnUploadedPhotoBecomesALibraryFileNamedAfterItsFile(): void
    {
        $response = $this->upload('Brotkorb am Hafen.jpg', self::photo(1600, 1200));

        self::assertSame(201, $response['status'], $response['body']);
        $media = self::decode($response['body'])['media'];
        self::assertIsArray($media);
        $id = $media['id'];
        self::assertIsString($id);
        self::assertMatchesRegularExpression('/\Amd_[0-9A-HJKMNP-TV-Z]{26}\z/', $id);
        $record = self::decode($this->read("media/$id/media.json"));
        self::assertIsArray($record['file']);
        $master = $record['file']['name'];
        self::assertIsString($master);
        $stem = substr($master, 0, 16);
        self::assertSame([
            'id' => $id,
            'type' => 'image/jpeg',
            'url' => "/media/$id/$master",
            'thumbnail' => "/media/$id/$stem-480.webp",
            'title' => 'Brotkorb am Hafen',
            'alt' => null,
            'record' => $record,
        ], $media);
        self::assertSame(['name' => $master, 'type' => 'image/jpeg', 'size' => strlen($this->read("media/$id/$master")), 'width' => 1600, 'height' => 1200], $record['file']);
        self::assertFileExists("$this->site/media/$id/$stem-960.jpg");
        foreach ([240, 480, 960, 1600] as $width) {
            self::assertFileExists("$this->site/media/$id/$stem-$width.webp");
        }

        $entry = self::decode($this->read('content/.changes/log/0000/00000001.json'));
        self::assertSame("user:$this->accountId", $entry['author'], 'The upload is a Change set by the person who uploaded.');
        self::assertIsArray($entry['changes']);
        $change = $entry['changes'][0];
        self::assertIsArray($change);
        self::assertSame([$id, '$media', null], [$change['page'], $change['field'], $change['before']]);

        $listed = self::decode($this->api('GET', 'media')['body'])['media'];
        self::assertIsArray($listed);
        $since = array_column($listed, 'since', 'id')[$id] ?? null;
        self::assertIsString($since, 'Since when it is online.');
        self::assertContains($media + ['uses' => [], 'since' => $since], $listed, 'An image Field offers it at once.');
    }

    public function testARecordingAFilmAndAGifAreTakenAsTheyAre(): void
    {
        foreach (['gespraech.mp3' => 'audio/mpeg', 'ton.m4a' => 'audio/mp4', 'film.mp4' => 'video/mp4', 'bewegt.gif' => 'image/gif'] as $file => $type) {
            $response = $this->upload($file, (string) file_get_contents(__DIR__ . "/fixtures/media/$file"));

            self::assertSame(201, $response['status'], $response['body']);
            $media = self::decode($response['body'])['media'];
            self::assertIsArray($media);
            self::assertSame([$type, pathinfo($file, PATHINFO_FILENAME)], [$media['type'], $media['title']]);
            self::assertSame($type === 'image/gif' ? $media['url'] : null, $media['thumbnail'], 'A GIF is its own thumbnail.');
        }
    }

    public function testAFileSentAgainIsTheOneTheLibraryHas(): void
    {
        foreach (['Hafen.jpg' => self::photo(1600, 1200), 'film.mp4' => (string) file_get_contents(__DIR__ . '/fixtures/media/film.mp4')] as $name => $bytes) {
            $first = $this->upload($name, $bytes);
            self::assertSame(201, $first['status'], $first['body']);

            $again = $this->upload("Kopie von $name", $bytes);

            self::assertSame(200, $again['status'], $again['body']);
            self::assertSame(self::decode($first['body']) + ['known' => true], self::decode($again['body']));
        }
        self::assertSame(['00000001.json', '00000002.json'], array_values(array_diff(scandir("$this->site/content/.changes/log/0000") ?: [], ['.', '..'])));
    }

    public function testAPdfThatAPageLinksWhileItsTextIsReadIsFoundByThatText(): void
    {
        $this->restartServer(['LEPORELLO_TEST_PAUSE_AT' => 'pdfRead:3'], []);
        $pdf = self::textPdf(['Roggenmischbrot 4,20 €']);
        $socket = stream_socket_client("tcp://$this->address");
        self::assertIsResource($socket);
        $port = substr($this->address, strrpos($this->address, ':') + 1);
        fwrite($socket, "PUT /panel/api/media HTTP/1.0\r\nHost: " . self::HOST . ":$port\r\nCookie: {$this->anna['cookie']}\r\nX-Leporello-Csrf: {$this->anna['csrf']}\r\n"
            . "Content-Type: application/octet-stream\r\nX-Leporello-File-Name: preise.pdf\r\nContent-Length: " . strlen($pdf) . "\r\n\r\n$pdf");
        $log = "$this->site/content/.changes/log/0000/00000001.json";
        for ($until = microtime(true) + 10; !is_file($log) && microtime(true) < $until; clearstatcache()) {
            usleep(20_000);
        }
        $changes = self::decode((string) file_get_contents($log))['changes'];
        self::assertIsArray($changes);
        $id = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z';
        $link = ['page' => 'pg_01JFQ9BR0T0000000000000000', 'field' => 'anmeldung', 'before' => 'mailto:kurse@example.org', 'after' => array_column($changes, 'page')[0]];
        file_put_contents("$this->site/content/.changes/pending/$id.json", json_encode(['id' => $id, 'status' => 'approved', 'format' => 2, 'author' => 'user:ben', 'changes' => [$link]]));

        [$exitCode, $stdout] = $this->leporello(['publish', $id]);

        self::assertSame(0, $exitCode, $stdout);
        self::assertSame(0, self::decode($this->leporello(['search', 'Roggenmischbrot'])[1])['total'], 'The text is not read yet.');
        self::assertStringContainsString('"text":true', (string) stream_get_contents($socket));
        self::assertSame(1, self::decode($this->leporello(['search', 'Roggenmischbrot'])[1])['total']);
    }

    public function testAFilmLargerThanPhpsMemoryIsTakenIn(): void
    {
        self::writeLongFilm("$this->site.mp4", 30);
        $this->restartServer([], ['-d', 'memory_limit=24M', '-d', 'post_max_size=64M']);

        $response = $this->upload('hafen.mp4', (string) file_get_contents("$this->site.mp4"));
        unlink("$this->site.mp4");

        self::assertSame(201, $response['status'], $response['body'] . $this->serverLog());
    }

    public function testTheLibrarySaysHowLargeAFileMayBeBeforeOneIsSent(): void
    {
        self::assertSame(['image' => 16 << 20, 'pdf' => 16 << 20, 'audio' => 128 << 20, 'video' => 128 << 20], self::decode($this->api('GET', 'media')['body'])['maxBytes']);

        // What the doctor check wrote on a host that takes no more than 32 MB.
        @mkdir("$this->site/storage/doctor", 0777, true);
        file_put_contents("$this->site/storage/doctor/report.json", json_encode(['checks' => ['upload' => ['ok' => false, 'maxBytes' => 32 << 20]]]));

        self::assertSame(['image' => 16 << 20, 'pdf' => 16 << 20, 'audio' => 32 << 20, 'video' => 32 << 20], self::decode($this->api('GET', 'media')['body'])['maxBytes']);
    }

    public function testANewVersionKeepsTheKindOfTheFile(): void
    {
        $media = self::decode($this->upload('gespraech.mp3', (string) file_get_contents(__DIR__ . '/fixtures/media/gespraech.mp3'))['body'])['media'];
        self::assertIsArray($media);
        self::assertIsString($media['id']);

        $film = $this->upload('film.mp4', (string) file_get_contents(__DIR__ . '/fixtures/media/film.mp4'), "/{$media['id']}/file");
        $sound = $this->upload('ton.m4a', (string) file_get_contents(__DIR__ . '/fixtures/media/ton.m4a'), "/{$media['id']}/file");

        self::assertSame([422, 'kind'], [$film['status'], self::decode($film['body'])['code'] ?? null], $film['body']);
        self::assertSame(201, $sound['status'], $sound['body']);
    }

    public function testAnImageOverThePixelBudgetIsRefusedWithTheMaxMpMessage(): void
    {
        // 3600 MP in the header, against 19 MP at the server's 128 MB.
        $response = $this->upload('riesig.jpg', self::claimedJpeg(60000, 60000));

        self::assertSame(422, $response['status'], $response['body']);
        self::assertSame(['error' => 'riesig.jpg: image too large for this host, max 19 MP', 'code' => 'imageTooLarge', 'maxMp' => 19], self::decode($response['body']));
        self::assertSame(['md_01JFQB00000000000000000000', 'md_01JFQD00000000000000000000'], array_map(basename(...), glob("$this->site/media/md_*") ?: []), 'Nothing was stored.');
        self::assertFileDoesNotExist("$this->site/content/.changes/log/0000/00000001.json");
    }

    public function testAFileTheLibraryDoesNotTakeIsRefusedWithWhatIsWrong(): void
    {
        $response = $this->upload('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>');

        self::assertSame(422, $response['status'], $response['body']);
        self::assertSame(['error' => 'SVG-Dateien nimmt Leporello nicht, weil in ihnen Programme stecken können. Speichere die Grafik als PNG und lade sie dann hoch.', 'code' => 'svg'], self::decode($response['body']));
        self::assertFileDoesNotExist("$this->site/content/.changes/log/0000/00000001.json");
    }

    /** @return iterable<string, array{string, string, non-empty-string}> the bytes, the code and the start of what the panel says */
    public static function refusals(): iterable
    {
        $film = (string) file_get_contents(__DIR__ . '/fixtures/media/film.mp4');
        yield 'an unknown type' => ['OggS' . str_repeat("\0", 40), 'unknownType', 'Diese Art von Datei nimmt Leporello nicht.'];
        yield 'a film cut short' => [substr($film, 0, -9), 'damaged', 'Diese Datei ist unvollständig oder beschädigt.'];
        yield 'a film with PHP' => [self::film('<?php '), 'holdsPhp', 'In dieser Datei steckt Programmcode'];
        yield 'a MOV' => [self::film('x', brand: 'qt  '), 'mov', 'Das ist ein MOV-Film, den nicht jeder Browser abspielt. Speichere ihn als MP4 mit H.264'];
        yield 'a fragmented film' => [self::film('x', self::box('mvex')), 'fragmented', 'In diesem Film könnten Besucher nicht vor- und zurückspringen.'];
        yield 'a film without a picture' => [self::film('x', handler: 'text'), 'noPictureOrSound', 'In dieser Datei ist weder ein Film noch Ton.'];
        yield 'a film as HEVC' => [(string) file_get_contents(__DIR__ . '/fixtures/media/hevc.mp4'), 'codec', 'Diese Datei spielt nicht jeder Browser ab.'];
        yield 'a WAV with ADPCM' => ['RIFF' . pack('V', 28) . 'WAVEfmt ' . pack('VvvVVvv', 16, 2, 1, 8000, 4000, 1, 4), 'wavFormat', 'Diese WAV-Datei spielt nicht jeder Browser ab. Speichere die Aufnahme als MP3'];
    }

    /** @param non-empty-string $message */
    #[DataProvider('refusals')]
    public function testARefusedFileCarriesACodeAndAGermanSentenceThatSaysWhatToDo(string $bytes, string $code, string $message): void
    {
        $response = $this->upload('datei.mp4', $bytes);

        $answer = self::decode($response['body']);
        self::assertSame([422, $code], [$response['status'], $answer['code'] ?? null], $response['body']);
        self::assertIsString($answer['error']);
        self::assertStringStartsWith($message, $answer['error']);
        self::assertDoesNotMatchRegularExpression('/\b(?:the|is|not|file)\b/', $answer['error']);
    }

    public function testAnUploadWithoutAFileNameIsRefused(): void
    {
        $response = $this->request('PUT', '/panel/api/media', ['Cookie' => $this->anna['cookie'], 'X-Leporello-Csrf' => $this->anna['csrf'], 'Content-Type' => 'image/jpeg'], self::photo(64, 48));

        self::assertSame(400, $response['status'], $response['body']);
        self::assertFileDoesNotExist("$this->site/content/.changes/log/0000/00000001.json");
    }

    public function testAnUploadNeedsTheSessionsCsrfToken(): void
    {
        $response = $this->request('PUT', '/panel/api/media', ['Cookie' => $this->anna['cookie'], 'Content-Type' => 'image/jpeg', 'X-Leporello-File-Name' => 'foto.jpg'], self::photo(64, 48));

        self::assertSame(403, $response['status'], $response['body']);
        self::assertFileDoesNotExist("$this->site/content/.changes/log/0000/00000001.json");
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function upload(string $name, string $bytes, string $to = ''): array
    {
        return $this->request('PUT', "/panel/api/media$to", [
            'Cookie' => $this->anna['cookie'],
            'X-Leporello-Csrf' => $this->anna['csrf'],
            'Content-Type' => 'application/octet-stream',
            'X-Leporello-File-Name' => rawurlencode($name),
        ], $bytes);
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function api(string $method, string $path): array
    {
        return $this->request($method, "/panel/api/$path", ['Cookie' => $this->anna['cookie']]);
    }
}
