<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Seam 2 on Apache: a preview passes the HTML cache by, in both directions. */
#[Group('apache')]
final class PreviewLinkApacheTest extends TestCase
{
    use SecondFactorLogin;
    use FirstAdmin;
    use PanelClient;
    use ApacheWebspace {
        setUp as private setUpWebspace;
    }

    private const string KURS_URL = '/termine/brotbackkurs/';

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->createFirstAdmin(self::EMAIL, self::PASSWORD);
        $this->anna = $this->logIn();
    }

    public function testAPreviewNeverComesFromTheCacheNorLandsInIt(): void
    {
        self::assertSame(200, $this->autosave(0, ['title' => 'Brotbackkurs am Hafen'])['status']);
        $created = $this->api('POST', 'pages/' . self::KURS . '/preview-links');
        self::assertSame(201, $created['status'], $created['body']);
        $link = self::body($created)['link'];
        self::assertIsArray($link);
        self::assertIsString($link['url']);
        $landing = $this->get((string) parse_url($link['url'], PHP_URL_PATH));
        self::assertSame(303, $landing['status'], $landing['body']);
        $cookie = explode(';', $landing['headers']['set-cookie'])[0];

        $cold = $this->get(self::KURS_URL, ['Cookie' => $cookie]);
        self::assertSame('index.php', $this->lastServed());
        self::assertStringContainsString('am Hafen', $cold['body']);
        self::assertFileDoesNotExist("$this->site/cache/termine/brotbackkurs/index.html");

        $this->get(self::KURS_URL);
        $this->get(self::KURS_URL);
        self::assertSame('cache/termine/brotbackkurs/index.html', $this->lastServed(), 'Visitors get the cache.');

        $warm = $this->get(self::KURS_URL, ['Cookie' => $cookie]);

        self::assertSame('index.php', $this->lastServed());
        self::assertStringContainsString('am Hafen', $warm['body']);
        self::assertSame('private, no-store', $warm['headers']['cache-control']);
        self::assertSame('noindex', $warm['headers']['x-robots-tag']);
        self::assertStringNotContainsString('am Hafen', (string) file_get_contents("$this->site/cache/termine/brotbackkurs/index.html"));
    }
}
