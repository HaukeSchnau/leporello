<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Assert;

/**
 * What the panel shows of files that are gone or were replaced, on the web servers hosts run: PHP's own server
 * hands out no media the way they do. Needs FpmWebspace, FirstAdmin, SecondFactorLogin, TestImages and PublishedSets.
 */
trait PastPictures
{
    private const string BACKSTUBE = 'pg_01JFQ9ABSCHN1TTE0000000000';
    private const string BILD = 'inhalt/se_01JFQA0HER0000000000000000/bild';
    private const string OLD_BILD = 'md_01JFQB00000000000000000000';

    /** @var array<string, string> the headers of someone who is logged in */
    private array $anna;

    public function testPicturesOfADeletedFileShowInThePanelAndToNoVisitor(): void
    {
        $photo = $this->importPhoto('sommerfest', 1200);
        $this->publishSet('user:x', [[self::BACKSTUBE, self::BILD, self::OLD_BILD, $photo]]);
        $this->publishSet('user:x', [[self::BACKSTUBE, self::BILD, $photo, self::OLD_BILD]]);
        $public = $this->pictures($this->panel('GET', "media/$photo")['body']);
        self::assertNotSame([], $public);
        self::assertSame(0, $this->leporello(['media:delete', $photo])[0]);

        $trash = $this->pictures($this->panel('GET', 'trash')['body'], $photo);
        $then = $this->pictures($this->panel('GET', 'pages/' . self::BACKSTUBE . '/history/2/preview')['body'], $photo);

        self::assertCount(1, $trash);
        self::assertGreaterThan(1, count($then), 'The page offers the photo in several widths.');
        foreach ([...$trash, ...$then] as $address) {
            $this->assertOnlyForThePanel($address);
        }
        foreach ($public as $address) {
            self::assertSame(404, $this->get($address)['status'], "$address answers no visitor.");
        }
    }

    public function testAReplacedPhotoIsPublicNoMoreAndItsAddressLeadsToTheNewOne(): void
    {
        $photo = $this->importPhoto('klasse', 1200);
        $old = $this->publicFiles($photo);
        self::assertNotSame([], $old);
        $this->assertPublic($photo, $old);

        $this->replacePhoto($photo, 1600);

        $new = array_values(array_diff($this->publicFiles($photo), $old));
        $this->assertPublic($photo, $new);
        foreach ($old as $name) {
            $visitor = $this->get("/media/$photo/$name");
            self::assertSame(302, $visitor['status'], $name);
            $to = self::string($visitor['headers']['location'] ?? null);
            self::assertContains(basename($to), $new);
            if (str_contains($name, '-')) {
                self::assertMatchesRegularExpression('/-\d+\.' . pathinfo($name, PATHINFO_EXTENSION) . '\z/', $to, "$name has a width, and so has what stands for it.");
            }
            $this->assertOnlyForThePanel("/panel/api/media/$photo/file?name=$name");
        }
        $versions = $this->pictures($this->panel('GET', "media/$photo")['body'], $photo);
        self::assertCount(2, array_filter($versions, static fn (string $address): bool => str_starts_with($address, '/panel/')), 'The replaced version and its thumbnail.');
        self::assertStringStartsWith('/panel/', $this->pictures($this->panel('GET', "media/$photo/history/1")['body'], $photo)[0]);

        $this->publishSet('user:x', [[$photo, '$file', $this->version($photo), $this->versionOf($photo, $old)]]);

        $this->assertPublic($photo, $old);
        foreach ($new as $name) {
            self::assertSame(302, $this->get("/media/$photo/$name")['status'], 'Taken back, the new version is the one nobody gets.');
        }
    }

    public function testAnEarlierVersionInADraftStaysHiddenUntilItIsOnline(): void
    {
        $photo = $this->importPhoto('klasse', 1200);
        $old = $this->publicFiles($photo);
        $this->replacePhoto($photo, 1600);
        $new = array_values(array_diff($this->publicFiles($photo), $old));

        $saved = $this->panel('PUT', "media/$photo/change-set", ['changeSet' => null, 'rev' => 0, 'changes' => [['field' => '$file', 'before' => $this->version($photo), 'after' => $this->versionOf($photo, $old)]]]);

        self::assertSame(200, $saved['status'], $saved['body']);
        $this->assertPublic($photo, $new);
        foreach ($old as $name) {
            self::assertSame(302, $this->get("/media/$photo/$name")['status'], 'Saving a draft puts nothing online.');
        }
        $set = self::decode($saved['body'])['changeSet'];
        self::assertIsArray($set);
        self::assertSame(200, $this->panel('POST', "media/$photo/change-set/publish", ['changeSet' => $set['id'], 'rev' => $set['rev']])['status']);
        $this->assertPublic($photo, $old);
    }

    public function testAPhotoExchangedInThePanelIsHiddenOnceTheNewOneIsOnline(): void
    {
        $photo = $this->importPhoto('klasse', 1200);
        $old = $this->publicFiles($photo);

        $stored = $this->request('PUT', "/panel/api/media/$photo/file", $this->anna + ['Content-Type' => 'application/octet-stream', 'X-Leporello-File-Name' => 'neu.jpg'], self::photo(900, 600));

        self::assertSame(201, $stored['status'], $stored['body']);
        $this->assertPublic($photo, $old);
        $set = self::decode($this->panel('GET', "media/$photo")['body'])['changeSet'];
        self::assertIsArray($set);
        self::assertSame(200, $this->panel('POST', "media/$photo/change-set/publish", ['changeSet' => $set['id'], 'rev' => $set['rev']])['status']);
        $this->assertPublic($photo, array_values(array_diff($this->publicFiles($photo), $old)));
        foreach ($old as $name) {
            self::assertSame(302, $this->get("/media/$photo/$name")['status'], $name);
        }
    }

    public function testAnUpdateHidesTheOldVersionsAReleaseBeforeLeftPublic(): void
    {
        $photo = $this->importPhoto('klasse', 1200);
        $old = $this->publicFiles($photo);
        $this->replacePhoto($photo, 1600);
        // As a release before this one leaves it: no marks, and rules that know of none.
        array_map(unlink(...), glob("$this->site/media/*/*.old") ?: []);
        $rules = $this->read('.htaccess');
        file_put_contents("$this->site/.htaccess", str_replace("RewriteCond %1%2.old !-f\n", '', $rules));

        $this->get('/kontakt/?update');

        self::assertSame($rules, $this->read('.htaccess'));
        foreach ($old as $name) {
            self::assertSame(302, $this->get("/media/$photo/$name")['status'], $name);
        }
    }

    public function testAReplacementCutShortHidesTheOldVersionOnceItIsFinished(): void
    {
        $photo = $this->importPhoto('klasse', 1200);
        $old = $this->publicFiles($photo);
        file_put_contents("$this->site/neu.jpg", self::photo(1600, 900));
        [, , $trace] = $this->leporello(['media:replace', $photo, 'neu.jpg'], ['LEPORELLO_TEST_TRACE' => '1']);
        if (preg_match('/crash point (\d+) mediaWritten /', $trace, $point) !== 1) {
            self::fail($trace);
        }
        $other = $this->importPhoto('andere', 1100);
        $before = $this->publicFiles($other);

        self::assertNotSame(0, $this->leporello(['media:replace', $other, 'neu.jpg'], ['LEPORELLO_TEST_CRASH_AT' => $point[1]])[0]);
        self::assertSame(0, $this->leporello(['due'])[0]);

        foreach ([[$photo, $old], [$other, $before]] as [$id, $names]) {
            foreach ($names as $name) {
                self::assertSame(302, $this->get("/media/$id/$name")['status'], "$id/$name");
            }
        }
    }

    public function testTheRouteGivesNothingButStoredFiles(): void
    {
        $photo = $this->importPhoto('sommerfest', 40);

        foreach (['media.json', '../../content/home/page.json', '', '0123456789abcdef.jpg'] as $name) {
            self::assertSame(404, $this->panel('GET', "media/$photo/file?name=" . rawurlencode($name))['status'], $name);
        }
        self::assertSame(404, $this->panel('GET', 'media/..%2f..%2fstorage/file?name=x')['status']);
    }

    /**
     * What a visitor gets of a photo. nginx sends the request to PHP, which hands out no media, so there it is nothing, and
     * never the old version.
     *
     * @param list<string> $names
     */
    private function assertPublic(string $photo, array $names): void
    {
        foreach ($names as $name) {
            Assert::assertSame(self::SERVES_MEDIA ? 200 : 404, $this->get("/media/$photo/$name")['status'], "$name: " . $this->serverLog());
        }
    }

    /** @return list<string> every picture stored for the file, of any version */
    private function publicFiles(string $photo): array
    {
        return array_map(basename(...), glob("$this->site/media/$photo/*.{jpg,webp}", GLOB_BRACE) ?: []);
    }

    /** @param int<3, max> $width */
    private function replacePhoto(string $photo, int $width): void
    {
        file_put_contents("$this->site/neu.jpg", self::photo($width, max(1, intdiv($width, 2))));
        [$exitCode, $stdout] = $this->leporello(['media:replace', $photo, 'neu.jpg']);
        Assert::assertSame(0, $exitCode, $stdout);
    }

    private function version(string $photo): mixed
    {
        return $this->pageAsJson("media/$photo/media.json")->file ?? null;
    }

    /**
     * The version that these files are of, as the log's first entry on the photo holds it.
     *
     * @param list<string> $names
     */
    private function versionOf(string $photo, array $names): mixed
    {
        $then = json_decode($this->panel('GET', "media/$photo/history/1")['body']);
        Assert::assertInstanceOf(\stdClass::class, $then);
        Assert::assertInstanceOf(\stdClass::class, $then->record);
        Assert::assertInstanceOf(\stdClass::class, $then->record->file);
        Assert::assertContains($then->record->file->name, $names);

        return $then->record->file;
    }

    private static function string(mixed $value): string
    {
        Assert::assertIsString($value);

        return $value;
    }

    /** The address gives a picture to whoever is logged in, and nothing to anyone else. */
    private function assertOnlyForThePanel(string $address): void
    {
        $shown = $this->get($address, $this->anna);
        Assert::assertSame(200, $shown['status'], "$address: " . $this->serverLog());
        Assert::assertStringStartsWith('image/', $shown['headers']['content-type']);
        Assert::assertNotFalse(getimagesizefromstring($shown['body']), $address);
        Assert::assertSame('private, no-store', $shown['headers']['cache-control']);
        $visitor = $this->get($address);
        Assert::assertSame(401, $visitor['status'], $address);
        Assert::assertStringStartsWith('application/json', $visitor['headers']['content-type']);
    }

    /** @return list<string> the address of each picture of $photo that a body names, once */
    private function pictures(string $body, string $photo = 'md_'): array
    {
        preg_match_all('~/(?:panel/api/)?media/[^\s"\'<>,]+?\.(?:jpg|webp|png)~', str_replace('\/', '/', html_entity_decode($body)), $found);

        return array_values(array_unique(array_filter($found[0], static fn (string $address): bool => str_contains($address, $photo))));
    }

    /** @param int<3, max> $width */
    private function importPhoto(string $name, int $width): string
    {
        file_put_contents("$this->site/$name.jpg", self::photo($width, max(1, intdiv($width * 2, 3))));
        [$exitCode, $stdout] = $this->leporello(['media:import', "$name.jpg"]);
        Assert::assertSame(0, $exitCode, $stdout);
        unlink("$this->site/$name.jpg");
        $media = self::decode($stdout)['media'];
        Assert::assertIsString($media);

        return $media;
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function panel(string $method, string $route, mixed $body = null): array
    {
        return $this->request($method, "/panel/api/$route", $this->anna + ['Content-Type' => 'application/json'], $body === null ? '' : (string) json_encode($body));
    }

    private function logAnnaIn(): void
    {
        [$email, $password] = ['anna@backstube-moewe.test', 'Sauerteig seit 1987'];
        $this->createFirstAdmin($email, $password);
        $login = $this->finishLogin($this->request('POST', '/panel/api/login', ['Content-Type' => 'application/json'], (string) json_encode(['email' => $email, 'password' => $password])), $email);
        Assert::assertSame(200, $login['status'], $login['body']);
        $csrf = self::decode($login['body'])['csrf'];
        Assert::assertIsString($csrf);
        $this->anna = ['Cookie' => explode(';', $login['headers']['set-cookie'])[0], 'X-Leporello-Csrf' => $csrf];
    }
}
