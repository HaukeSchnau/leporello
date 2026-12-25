<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Seam 2 on Apache with PHP-FPM, as hosts run it: the upload endpoint takes a file of 10 MB, which
 * is more than PHP's default `post_max_size` of 8 MB. PHP runs with its defaults, which show errors,
 * so a warning about the body's size would come before the answer and break it.
 */
#[Group('apache')]
final class MediaUploadApacheTest extends TestCase
{
    use SecondFactorLogin;
    use FirstAdmin;
    use TestFilms;
    use ApacheWebspace {
        setUp as private setUpWebspace;
    }

    private const string EMAIL = 'anna@backstube-moewe.test';
    private const string PASSWORD = 'Sauerteig seit 1987';

    /** @var array{cookie: string, csrf: string} */
    private array $anna;

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->createFirstAdmin(self::EMAIL, self::PASSWORD);
        $login = $this->finishLogin($this->request('POST', '/panel/api/login', ['Content-Type' => 'application/json'], (string) json_encode(['email' => self::EMAIL, 'password' => self::PASSWORD])), self::EMAIL);
        $this->anna = ['cookie' => self::cookieOf($login), 'csrf' => self::stringAt(self::decode($login['body']), 'csrf')];
    }

    public function testTheUploadEndpointTakesTenMegabytes(): void
    {
        $png = self::gradientPng(1900, 1850);
        self::assertGreaterThan(10 * 1024 * 1024, strlen($png));

        $response = $this->upload('verlauf.png', $png);

        self::assertSame(201, $response['status'], $response['body'] . $this->serverLog());
        $media = self::decode($response['body'])['media'];
        self::assertIsArray($media);
        self::assertIsString($media['id']);
        $record = self::decode($this->read("media/{$media['id']}/media.json"));
        self::assertIsArray($record['file']);
        self::assertSame(['image/png', 1900, 1850], [$record['file']['type'], $record['file']['width'], $record['file']['height']]);
    }

    public function testAFilmMayBeLargerThanAPhoto(): void
    {
        self::writeLongFilm("$this->site.mp4", 30);

        $response = $this->upload('hafen.mp4', (string) file_get_contents("$this->site.mp4"));
        unlink("$this->site.mp4");

        self::assertSame(201, $response['status'], $response['body'] . $this->serverLog());
        $media = self::decode($response['body'])['media'];
        self::assertIsArray($media);
        self::assertSame(['video/mp4', 'hafen', null], [$media['type'], $media['title'], $media['thumbnail']]);
    }

    public function testAFileOverSixteenMegabytesIsRefused(): void
    {
        $response = $this->upload('riesig.png', str_repeat("\0", 16 * 1024 * 1024 + 1));

        self::assertSame(413, $response['status'], $response['body'] . $this->serverLog());
        self::assertSame(['error' => 'Die Datei ist größer als 16 MB.', 'code' => 'tooBig'], self::decode($response['body']));
    }

    public function testARecordingThatIsTooLargeSaysToSaveItAsMp3(): void
    {
        $response = $this->upload('Chorprobe.WAV', str_repeat("\0", 16 * 1024 * 1024 + 1));

        self::assertSame(413, $response['status'], $response['body'] . $this->serverLog());
        self::assertSame(['error' => 'Die Datei ist größer als 16 MB. Speichere die Aufnahme als MP3, dann ist sie etwa zehnmal kleiner.', 'code' => 'tooBig'], self::decode($response['body']));
    }

    public function testARecordingCutOffOnItsWayIsNotStoredAsAShorterOne(): void
    {
        $mp3 = str_repeat((string) file_get_contents(__DIR__ . '/fixtures/media/gespraech.mp3'), 200);
        $before = glob("$this->site/media/*");
        $socket = stream_socket_client("tcp://$this->address");
        self::assertIsResource($socket);
        fwrite($socket, "PUT /panel/api/media HTTP/1.1\r\nHost: " . self::HOST . "\r\nOrigin: https://" . self::HOST . "\r\nCookie: {$this->anna['cookie']}\r\nX-Leporello-Csrf: {$this->anna['csrf']}\r\n"
            . "Content-Type: application/octet-stream\r\nX-Leporello-File-Name: gespraech.mp3\r\nContent-Length: " . strlen($mp3) . "\r\n\r\n" . substr($mp3, 0, intdiv(strlen($mp3), 2)));
        stream_socket_shutdown($socket, STREAM_SHUT_WR);
        $answer = stream_get_contents($socket);
        fclose($socket);

        // Apache answers at once, while PHP still works on what it got.
        sleep(2);
        self::assertSame($before, glob("$this->site/media/*"), (string) $answer);
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function upload(string $name, string $bytes): array
    {
        return $this->request('PUT', '/panel/api/media', [
            'Cookie' => $this->anna['cookie'],
            'X-Leporello-Csrf' => $this->anna['csrf'],
            'Content-Type' => 'application/octet-stream',
            'X-Leporello-File-Name' => $name,
        ], $bytes);
    }

    /**
     * An RGB PNG of random pixels, stored without compression, so its size is about 3 bytes a pixel.
     *
     * @param int<1, max> $width
     * @param int<1, max> $height
     */
    private static function gradientPng(int $width, int $height): string
    {
        $rows = '';
        for ($y = 0; $y < $height; $y++) {
            $rows .= "\0" . str_repeat(chr(intdiv(255 * $y, $height)) . "\x80\xC0", $width);
        }
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));

        return "\x89PNG\r\n\x1A\n"
            . $chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0))
            . $chunk('IDAT', (string) gzcompress($rows, 0))
            . $chunk('IEND', '');
    }
}
