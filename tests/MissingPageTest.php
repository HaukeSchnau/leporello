<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/** Seam 2: the Page at `content/404/` is what visitors see at a path that serves none. */
final class MissingPageTest extends TestCase
{
    use Webspace;
    use RedirectChanges;

    private const string MISSING = 'pg_01JFQ9M1SS1NG0000000000000';
    private const string KONTAKT = 'pg_01JFQ9K0NTAKT0000000000000';

    public function testTheSitesOwnPageAnswersAPathWithoutOneInItsDesignAndLanguage(): void
    {
        self::assertStringContainsString('<h1>Seite nicht gefunden</h1>', $this->get('/gab-es-nie/')['body'], 'Leporello\'s own, while the Site has none.');
        $this->publishMissingPage();

        foreach (['/gab-es-nie/', '/gab-es-nie', '/wp-login.php', '/gab-es-nie/?x=1', '/en/never-was/'] as $path) {
            $answer = $this->get($path);
            self::assertSame(404, $answer['status'], $path);
            self::assertStringContainsString('<h1 data-field="title">Hier ist nichts</h1>', $answer['body'], $path);
            self::assertStringContainsString('<nav', $answer['body'], 'With the Site\'s layout.');
        }

        $this->publish([[self::MISSING, 'title', 'en', null, self::translation('Nothing here', 'Hier ist nichts')]]);
        self::assertStringContainsString('<h1 data-field="title">Nothing here</h1>', $this->get('/en/never-was/')['body']);
        self::assertStringContainsString('<h1 data-field="title">Hier ist nichts</h1>', $this->get('/gab-es-nie/')['body']);

        $sitemap = $this->get('/sitemap.xml')['body'];
        self::assertStringContainsString('/kontakt/</loc>', $sitemap);
        self::assertStringNotContainsString('404', $sitemap);
    }

    public function testADeletedPageAnswersGoneWithIt(): void
    {
        $this->publishMissingPage();
        $kontakt = json_decode($this->read('content/kontakt/page.json'));
        $this->publish([[self::KONTAKT, '$page', null, $kontakt, null], [self::KONTAKT, '$path', null, 'kontakt', null]]);

        $answer = $this->get('/kontakt/');

        self::assertSame(410, $answer['status']);
        self::assertStringContainsString('Hier ist nichts', $answer['body']);
    }

    public function testItIsRenderedOnceForAllPathsAndAgainAfterAChange(): void
    {
        $this->publishMissingPage();
        file_put_contents("$this->site/releases/test/site/templates/seite.php", '<?php file_put_contents(__DIR__ . "/renders", "x", FILE_APPEND) ?>', FILE_APPEND);
        foreach (['/a/', '/b', '/c.php?x=1', '/d/'] as $path) {
            self::assertSame(404, $this->get($path)['status']);
        }
        self::assertSame(404, $this->request('POST', '/xmlrpc.php', [], 'x=1')['status']);
        self::assertSame(404, $this->get('/e/', ['Cookie' => 'a=b'])['status']);
        self::assertSame('x', file_get_contents("$this->site/releases/test/site/templates/renders"));

        $this->publish([[self::MISSING, 'title', null, 'Hier ist nichts', 'Verlaufen?']]);

        self::assertStringContainsString('Verlaufen?', $this->get('/b')['body'], 'A path without its slash shows the change too.');
    }

    public function testOneThatFailsToRenderLeavesThePlainPage(): void
    {
        $this->publishMissingPage();
        file_put_contents("$this->site/releases/test/site/templates/seite.php", '<?php throw new \RuntimeException("kaputt") ?>');

        $answer = $this->get('/gab-es-nie/');

        self::assertSame(404, $answer['status']);
        self::assertStringContainsString('<h1>Seite nicht gefunden</h1>', $answer['body']);
    }

    public function testADraftOfItChangesNothing(): void
    {
        $this->publishMissingPage('draft');

        $answer = $this->get('/gab-es-nie/');

        self::assertSame(404, $answer['status']);
        self::assertStringContainsString('<h1>Seite nicht gefunden</h1>', $answer['body']);
    }

    private function publishMissingPage(string $status = 'unlisted'): void
    {
        $page = json_decode('{"format": 2, "id": "' . self::MISSING . '", "template": "seite", "status": "' . $status . '", "fields": {"title": "Hier ist nichts"}}');
        $this->publish([[self::MISSING, '$page', null, null, $page], [self::MISSING, '$path', null, null, '404']]);
    }
}
