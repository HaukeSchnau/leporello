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

    public function testTheRouteGivesNothingButStoredFiles(): void
    {
        $photo = $this->importPhoto('sommerfest', 40);

        foreach (['media.json', '../../content/home/page.json', '', '0123456789abcdef.jpg'] as $name) {
            self::assertSame(404, $this->panel('GET', "media/$photo/file?name=" . rawurlencode($name))['status'], $name);
        }
        self::assertSame(404, $this->panel('GET', 'media/..%2f..%2fstorage/file?name=x')['status']);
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
