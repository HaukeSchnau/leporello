<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Seam 2: the panel's upload endpoint, `PUT /panel/api/media`. The browser has shrunk the photo
 * already; the server checks it, resizes it and adds it to the library as a live Change set.
 */
final class MediaUploadTest extends TestCase
{
    use SecondFactorLogin;
    use FirstAdmin;
    use TestImages;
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
            'thumbnail' => "/media/$id/$stem-480.jpg",
            'title' => 'Brotkorb am Hafen',
            'alt' => null,
            'record' => $record,
        ], $media);
        self::assertSame(['name' => $master, 'type' => 'image/jpeg', 'size' => strlen($this->read("media/$id/$master")), 'width' => 1600, 'height' => 1200], $record['file']);
        foreach ([480, 960, 1600] as $width) {
            self::assertFileExists("$this->site/media/$id/$stem-$width.jpg");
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
        self::assertContains($media + ['uses' => []], $listed, 'An image Field offers it at once.');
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
        self::assertSame(['error' => 'logo.svg: SVG files are not allowed, since they can carry script. Upload a PNG instead.', 'code' => 'file'], self::decode($response['body']));
        self::assertFileDoesNotExist("$this->site/content/.changes/log/0000/00000001.json");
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
    private function upload(string $name, string $bytes): array
    {
        return $this->request('PUT', '/panel/api/media', [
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
