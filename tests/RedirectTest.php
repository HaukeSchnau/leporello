<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Seam 2: the old URL of a Page that moved or changed a slug answers 301 with its URL now, worked out
 * from the Change log. The changes go live through `leporello publish`, as the panel and MCP publish them.
 */
final class RedirectTest extends TestCase
{
    use Webspace;
    use RedirectChanges;

    private const string KONTAKT = 'pg_01JFQ9K0NTAKT0000000000000';
    private const string NEW = 'pg_01JFQ9NEW00000000000000000';
    private const string LAST = 'cs_01JFQ8M3XK7T9V2B5N4R6WZZZZ';
    private const string BACKSTUBE = 'pg_01JFQ9ABSCHN1TTE0000000000';
    private const string HERO = 'inhalt/se_01JFQA0HER0000000000000000';

    private const string NEW_PAGE = <<<'JSON'
        {
            "format": 2,
            "id": "pg_01JFQ9NEW00000000000000000",
            "template": "seite",
            "status": "listed",
            "fields": {
                "title": "Öffnungszeiten"
            }
        }
        JSON;

    public function testTheOldGermanUrlRedirectsPermanentlyAfterTheFolderIsRenamed(): void
    {
        $this->publish(self::move(self::KONTAKT, 'kontakt', 'impressum'));

        self::assertRedirect(301, '/impressum/', $this->get('/kontakt/'));
        self::assertRedirect(301, '/impressum/', $this->get('/kontakt'), 'Without its slash, still one hop.');
        self::assertRedirect(301, '/impressum/?von=newsletter', $this->get('/kontakt/?von=newsletter'));
        self::assertSame(200, $this->get('/impressum/')['status']);
    }

    public function testTheOldEnglishUrlRedirectsPermanentlyAfterTheSlugChanges(): void
    {
        $this->publish(self::translateTermine());

        $this->publish([[self::TERMINE, '$slug', 'en', self::translation('events', 'termine'), self::translation('dates', 'termine')]]);

        self::assertRedirect(301, '/en/dates/', $this->get('/en/events/'));
        self::assertRedirect(301, '/en/dates/bread-class/', $this->get('/en/events/bread-class/'));
        self::assertSame(200, $this->get('/en/dates/bread-class/')['status']);
    }

    public function testAMoveRedirectsTheOldUrlsOfThePageAndItsChildPagesInEveryLanguage(): void
    {
        $this->publish([
            [self::KURS, '$slug', 'en', null, self::translation('bread-class', 'brotbackkurs')],
            [self::KURS, 'title', 'en', null, self::translation('Bread baking class', 'Brotbackkurs')],
        ]);

        $this->publish(self::move(self::TERMINE, 'termine', 'kurse'));

        self::assertRedirect(301, '/kurse/', $this->get('/termine/'));
        self::assertRedirect(301, '/kurse/brotbackkurs/', $this->get('/termine/brotbackkurs/'));
        self::assertRedirect(301, '/en/kurse/bread-class/', $this->get('/en/termine/bread-class/'));
        self::assertSame(200, $this->get('/en/kurse/bread-class/')['status']);
    }

    public function testAfterTwoRenamesTheFirstUrlRedirectsStraightToTheNewest(): void
    {
        $this->publish(self::move(self::KONTAKT, 'kontakt', 'impressum'));
        $this->publish(self::move(self::KONTAKT, 'impressum', 'anfahrt'));

        self::assertRedirect(301, '/anfahrt/', $this->get('/kontakt/'));
        self::assertRedirect(301, '/anfahrt/', $this->get('/impressum/'));
    }

    public function testANewPageAtAnOldUrlWinsOverTheRedirect(): void
    {
        $this->publish(self::move(self::KONTAKT, 'kontakt', 'impressum'));

        $this->publish([
            [self::NEW, '$page', null, null, json_decode(self::NEW_PAGE)],
            [self::NEW, '$path', null, null, 'kontakt'],
        ]);

        $response = $this->get('/kontakt/');
        self::assertSame(200, $response['status']);
        self::assertStringContainsString('<h1 data-field="title">Öffnungszeiten</h1>', $response['body']);
        self::assertSame(200, $this->get('/impressum/')['status']);
    }

    public function testTheOldUrlOfADeletedPageIsGone(): void
    {
        $this->publish(self::move(self::KONTAKT, 'kontakt', 'impressum'));

        $this->publish([
            [self::KONTAKT, '$page', null, json_decode($this->read('content/impressum/page.json')), null],
            [self::KONTAKT, '$path', null, 'impressum', null],
        ]);

        self::assertSame(410, $this->get('/kontakt/')['status']);
        self::assertSame(410, $this->get('/impressum/')['status']);
        self::assertSame(404, $this->get('/gab-es-nie/')['status']);
    }

    public function testAUrlThatNobodyEverSawIsNotGoneButUnknown(): void
    {
        $page = json_decode(self::NEW_PAGE);
        self::assertInstanceOf(\stdClass::class, $page);
        $page->status = 'draft';
        $this->publish([[self::NEW, '$page', null, null, $page], [self::NEW, '$path', null, null, 'geplant']]);
        $this->publish(self::move(self::NEW, 'geplant', 'bald'));
        $this->publish([[self::NEW, '$status', null, 'draft', 'listed']]);
        self::assertSame(200, $this->get('/bald/')['status']);
        self::assertSame(404, $this->get('/geplant/')['status']);

        $this->publish([[self::NEW, '$status', null, 'listed', 'draft']]);
        $this->publish(self::move(self::NEW, 'bald', 'spaeter'));
        self::assertSame(404, $this->get('/bald/')['status'], 'It is a draft now.');
        $this->publish([[self::NEW, '$page', null, json_decode($this->read('content/spaeter/page.json')), null], [self::NEW, '$path', null, 'spaeter', null]]);

        self::assertSame([404, 410, 404], array_map(fn (string $path): int => $this->get($path)['status'], ['/geplant/', '/bald/', '/spaeter/']));
    }

    public function testTheEnglishUrlOfARemovedTranslationRedirectsTemporarilyToTheGermanPage(): void
    {
        $this->publish(self::translateTermine());

        $this->publish([
            [self::TERMINE, '$slug', 'en', self::translation('events', 'termine'), null],
            [self::TERMINE, 'title', 'en', self::translation('Events', 'Termine'), null],
        ]);

        self::assertRedirect(302, '/termine/', $this->get('/en/events/'));
        self::assertRedirect(301, '/en/termine/bread-class/', $this->get('/en/events/bread-class/'), 'The child Page is still in English.');
    }

    public function testTheRedirectsComeBackAfterTheCacheIsCleared(): void
    {
        $this->publish(self::move(self::KONTAKT, 'kontakt', 'impressum'));
        self::assertRedirect(301, '/impressum/', $this->get('/kontakt/'));

        self::removeTree("$this->site/cache");
        mkdir("$this->site/cache");

        self::assertRedirect(301, '/impressum/', $this->get('/kontakt/'));
    }

    public function testPublishRefusesTwoSiblingPagesWithTheSameEnglishSlug(): void
    {
        $this->publish(self::translateTermine());
        $original = $this->read('content/kontakt/page.json');
        $this->writePending(self::LAST, [[self::KONTAKT, '$slug', 'en', null, self::translation('events', 'kontakt')]]);

        [$exitCode, $stdout] = $this->leporello(['publish', self::LAST]);

        self::assertSame(1, $exitCode, $stdout);
        self::assertSame(['result' => 'invalid', 'id' => self::LAST, 'problems' => [[
            'page' => self::KONTAKT, 'field' => '$slug', 'lang' => 'en',
            'message' => 'its URL /en/events/ is the URL of pg_01JFQ9TERM0000000000000000 too', 'code' => 'urlClash',
        ]]], self::decode($stdout));
        self::assertSame($original, $this->read('content/kontakt/page.json'));
    }

    public function testCheckReportsTwoSiblingPagesWithTheSameEnglishSlug(): void
    {
        $this->publish(self::translateTermine());
        $kontakt = json_decode($this->read('content/kontakt/page.json'));
        self::assertInstanceOf(\stdClass::class, $kontakt);
        $kontakt->translations = ['en' => ['$slug' => self::translation('events', 'kontakt')]];
        file_put_contents("$this->site/content/kontakt/page.json", json_encode($kontakt, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        [$exitCode, $stdout] = $this->leporello(['check']);

        self::assertSame(1, $exitCode, $stdout);
        self::assertSame([[
            'file' => 'content/kontakt/page.json', 'page' => self::KONTAKT, 'field' => '$slug', 'lang' => 'en',
            'message' => 'its URL /en/events/ is the URL of pg_01JFQ9TERM0000000000000000 too',
        ], [
            'file' => 'content/termine/page.json', 'page' => self::TERMINE, 'field' => '$slug', 'lang' => 'en',
            'message' => 'its URL /en/events/ is the URL of pg_01JFQ9K0NTAKT0000000000000 too',
        ]], self::decode($stdout)['content']);
    }

    public function testAContentFormatStepLeavesEveryUrlAnsweringAsBefore(): void
    {
        $this->releaseWithoutSteps();
        $this->restartServer([]);
        $this->publish(self::move(self::KONTAKT, 'kontakt', 'impressum'));
        $this->publish(self::translateTermine());
        // The Backstube is in English only through the hero's `titel`, a path the step renames.
        $this->publish([[self::BACKSTUBE, self::HERO . '/titel', 'en', null, self::translation('Bread from the harbour', 'Brot vom Hafen')]]);
        $urls = ['/', '/backstube/', '/en/backstube/', '/impressum/', '/kontakt/', '/termine/', '/termine/brotbackkurs/', '/en/events/', '/en/events/bread-class/', '/en/termine/', '/en/kontakt/'];
        $before = array_map($this->answer(...), $urls);
        self::assertSame([301, '/impressum/'], $before[4]);
        self::assertSame(200, $before[2][0]);

        $release = ['LEPORELLO_TEST_MIGRATIONS' => __DIR__ . '/fixtures/migrations/rename'];
        [$exitCode, $stdout] = $this->leporello(['migrate'], $release);
        self::assertSame(0, $exitCode, $stdout);
        $this->restartServer($release);

        self::assertSame(array_combine($urls, $before), array_combine($urls, array_map($this->answer(...), $urls)));
    }

    /** @return array{int, ?string} the status and `Location` a URL answers with */
    private function answer(string $url): array
    {
        $response = $this->get($url);

        return [$response['status'], $response['headers']['location'] ?? null];
    }

    /** @param array{status: int, headers: array<string, string>, body: string} $response */
    private static function assertRedirect(int $status, string $location, array $response, string $message = ''): void
    {
        self::assertSame([$status, $location], [$response['status'], $response['headers']['location'] ?? null], $message);
    }
}
