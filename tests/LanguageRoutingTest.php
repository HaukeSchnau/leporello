<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Seam 2: German at the root and English under `/en/`, through the fixture Site's webspace. The English
 * Translations go live through `leporello publish`, as the panel and MCP will publish them.
 */
final class LanguageRoutingTest extends TestCase
{
    use Webspace;

    private const string ORIGIN = 'https://backstube-moewe.test';
    private const string TERMINE = 'pg_01JFQ9TERM0000000000000000';
    private const string KURS = 'pg_01JFQ9BR0T0000000000000000';
    private const string KONTAKT = 'pg_01JFQ9K0NTAKT0000000000000';
    private const string FIRST = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z';
    private const string SECOND = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y1A';

    public function testTheGermanPathServesGermanAndTheTranslatedSlugServesEnglish(): void
    {
        $this->translateTermine();

        $german = $this->get('/termine/brotbackkurs/');
        $english = $this->get('/en/events/bread-class/');

        self::assertSame(200, $german['status']);
        self::assertStringContainsString('<html lang="de">', $german['body']);
        self::assertStringContainsString('<h1 data-field="title">Brotbackkurs</h1>', $german['body']);
        self::assertSame(200, $english['status']);
        self::assertStringContainsString('<html lang="en">', $english['body']);
        self::assertStringContainsString('<h1 data-field="title">Bread baking class</h1>', $english['body']);
        self::assertStringContainsString('<p data-field="untertitel">Sauerteig von Grund auf', $english['body'], 'A Field without a Translation shows the German.');
        foreach (['/termine/brotbackkurs' => '/termine/brotbackkurs/', '/en/events/bread-class' => '/en/events/bread-class/'] as $path => $canonical) {
            $response = $this->get($path);
            self::assertSame(301, $response['status'], $path);
            self::assertSame($canonical, $response['headers']['location']);
        }
        $this->assertCheckIsClean();
    }

    public function testAnEnglishSlugThatIsNoSlugIsRefusedWithItsPath(): void
    {
        $this->writePending(self::FIRST, [[self::TERMINE, '$slug', 'en', null, self::translation('Our Events', 'termine')]]);

        [$exitCode, $stdout] = $this->leporello(['publish', self::FIRST]);

        self::assertSame(1, $exitCode);
        self::assertSame(['result' => 'invalid', 'id' => self::FIRST, 'problems' => [[
            'page' => self::TERMINE, 'field' => '$slug', 'lang' => 'en',
            'message' => 'a slug is lower-case letters and digits joined by single hyphens, got "Our Events"', 'code' => 'invalidValue',
        ]]], self::decode($stdout));
    }

    /** @return iterable<string, array{string, string}> an English path and where it redirects */
    public static function pathsWithoutAnEnglishPage(): iterable
    {
        yield 'a Page without a Translation' => ['/en/kontakt/', '/kontakt/'];
        yield 'the home Page without a Translation' => ['/en/', '/'];
        yield 'a query string stays' => ['/en/kontakt/?von=newsletter', '/kontakt/?von=newsletter'];
        yield 'the German path of a translated Page' => ['/en/termine/brotbackkurs/', '/en/events/bread-class/'];
    }

    #[DataProvider('pathsWithoutAnEnglishPage')]
    public function testTheEnglishPathOfAPageWithoutAnEnglishTranslationRedirectsToTheGermanPage(string $path, string $location): void
    {
        $this->translateTermine();

        $response = $this->get($path);

        self::assertSame(302, $response['status']);
        self::assertSame($location, $response['headers']['location']);
    }

    public function testAnEnglishPathOfNoPageIsNotFound(): void
    {
        $this->translateTermine();

        self::assertSame(404, $this->get('/en/gibt-es-nicht/')['status']);
        self::assertSame(404, $this->get('/en/events/gibt-es-nicht/')['status']);
    }

    public function testTheEnglishMenuListsOnlyTranslatedPages(): void
    {
        $this->translateTermine();

        $german = $this->menu($this->get('/termine/')['body']);
        $english = $this->menu($this->get('/en/events/')['body']);

        self::assertSame([
            '/' => 'Backstube Möwe – Brot &amp; Kuchen',
            '/backstube/' => 'Über die Backstube',
            '/kontakt/' => 'Kontakt',
            '/termine/' => 'Termine',
        ], $german);
        self::assertSame(['/en/events/' => 'Events'], $english);
    }

    public function testHreflangLinksOnlyPagesThatExistInBothLanguages(): void
    {
        $this->translateTermine();
        $alternates = '<link rel="alternate" hreflang="de" href="' . self::ORIGIN . '/termine/">' . "\n"
            . '<link rel="alternate" hreflang="en" href="' . self::ORIGIN . '/en/events/">';

        self::assertStringContainsString($alternates, $this->get('/termine/')['body']);
        self::assertStringContainsString($alternates, $this->get('/en/events/')['body']);
        self::assertStringNotContainsString('hreflang', $this->get('/kontakt/')['body']);
        self::assertStringNotContainsString('hreflang', $this->get('/')['body']);
    }

    public function testATemplateListsTheLanguagesOfItsPageForASwitch(): void
    {
        $layout = $this->release() . '/site/layout.php';
        file_put_contents($layout, str_replace('<main>', '<p><?php foreach ($page->languages() as $language): ?>[<?= $language->lang ?> <?= $language->url ?><?= $language->isCurrent() ? " now" : "" ?>]<?php endforeach ?></p><main>', (string) file_get_contents($layout)));
        $languages = function (string $path): string {
            preg_match('~<p>(\[.*?)</p>~', $this->get($path)['body'], $found);

            return $found[1] ?? '';
        };
        self::assertSame('[de /termine/brotbackkurs/ now]', $languages('/termine/brotbackkurs/'));

        // The cached German Page gets the English one with the Publish that makes it.
        $this->translateTermine();

        self::assertSame('[de /termine/brotbackkurs/ now][en /en/events/bread-class/]', $languages('/termine/brotbackkurs/'));
        self::assertSame('[de /termine/brotbackkurs/][en /en/events/bread-class/ now]', $languages('/en/events/bread-class/'));
        self::assertSame('[de /kontakt/ now]', $languages('/kontakt/'));
        self::assertSame('[de / now]', $languages('/'), 'Whatever language the browser asks for.');
    }

    public function testTheGermanHomePageAnswersABrowserThatAsksForEnglish(): void
    {
        $this->writePending(self::FIRST, [['pg_01JFQ9H0ME0000000000000000', 'title', 'en', null, self::translation('Bakery', 'Backstube Möwe – Brot & Kuchen')]]);
        self::assertSame(0, $this->leporello(['publish', self::FIRST])[0]);

        $response = $this->get('/', ['Accept-Language' => 'en-GB,en;q=0.9']);

        self::assertSame(200, $response['status']);
        self::assertStringContainsString('<html lang="de">', $response['body']);
        self::assertArrayNotHasKey('vary', $response['headers']);
    }

    public function testTheSitemapListsEveryListedPageInBothLanguages(): void
    {
        $this->translateTermine();
        $kontakt = $this->read('content/kontakt/page.json');
        file_put_contents("$this->site/content/kontakt/page.json", str_replace('"status": "listed"', '"status": "unlisted"', $kontakt));
        $backstube = $this->read('content/backstube/page.json');
        file_put_contents("$this->site/content/backstube/page.json", str_replace('"status": "listed"', '"status": "draft"', $backstube));

        $response = $this->get('/sitemap.xml');

        self::assertSame(200, $response['status']);
        self::assertSame('application/xml; charset=utf-8', $response['headers']['content-type']);
        $sitemap = simplexml_load_string($response['body']);
        self::assertNotFalse($sitemap);
        $locations = [];
        foreach ($sitemap->url as $url) {
            $locations[] = (string) $url->loc;
        }
        self::assertSame(array_map(static fn (string $path) => self::ORIGIN . $path, [
            '/',
            '/termine/',
            '/en/events/',
            '/termine/brotbackkurs/',
            '/en/events/bread-class/',
        ]), $locations, 'Neither the draft nor the Page that is only for whoever has its link.');
        self::assertSame(200, $this->get('/kontakt/')['status']);
    }

    public function testTheSitemapSaysWhenAPageOrOneBelowItLastChanged(): void
    {
        self::assertSame(['/' => '', '/backstube/' => '', '/kontakt/' => '', '/termine/' => '', '/termine/brotbackkurs/' => ''], $this->lastmods(), 'The Change log knows nothing of these Pages yet.');

        $this->publishAt('2026-12-01T08:00:00Z', self::FIRST, [[self::KURS, 'title', 'de', 'Brotbackkurs', 'Brotkurs']]);
        $course = ['/' => '2026-12-01T08:00:00Z', '/backstube/' => '', '/kontakt/' => '', '/termine/' => '2026-12-01T08:00:00Z', '/termine/brotbackkurs/' => '2026-12-01T08:00:00Z'];
        self::assertSame($course, $this->lastmods(), 'The Page above it lists it, and the home Page may.');

        $this->publishAt('2026-12-05T08:00:00Z', self::SECOND, [[self::KONTAKT, 'title', 'de', 'Kontakt', 'Anfahrt']]);
        self::assertSame(['/' => '2026-12-05T08:00:00Z', '/kontakt/' => '2026-12-05T08:00:00Z'] + $course, array_replace(['/' => '', '/kontakt/' => ''], $this->lastmods()));

        // What was kept for the last sitemap is derived, and a sitemap needs no room for it.
        unlink("$this->site/cache/.changed");
        mkdir("$this->site/cache/.changed");
        self::assertSame('2026-12-01T08:00:00Z', $this->lastmods()['/termine/']);
        rmdir("$this->site/cache/.changed");
        self::assertSame('2026-12-01T08:00:00Z', $this->lastmods()['/termine/']);

        $listed = $this->read('content/kontakt/page.json');
        foreach (['draft', 'unlisted'] as $status) {
            file_put_contents("$this->site/content/kontakt/page.json", str_replace('"status": "listed"', "\"status\": \"$status\"", $listed));
            self::assertSame(array_diff_key($course, ['/kontakt/' => true]), $this->lastmods(), "A Page that is $status gives nothing away.");
        }

        // As a prune does.
        unlink("$this->site/content/.changes/log/0000/00000001.json");
        self::assertSame('', $this->lastmods()['/termine/']);
    }

    /** @param list<array{string, string, string, mixed, mixed}> $changes */
    private function publishAt(string $now, string $id, array $changes): void
    {
        $this->writePending($id, $changes);
        [$exitCode, $stdout] = $this->leporello(['publish', $id], ['LEPORELLO_TEST_NOW' => $now]);
        self::assertSame(0, $exitCode, $stdout);
    }

    /** @return array<string, string> each path in the sitemap and its lastmod, '' for none, by path */
    private function lastmods(): array
    {
        $sitemap = simplexml_load_string($this->get('/sitemap.xml')['body']);
        self::assertNotFalse($sitemap);
        $lastmods = [];
        foreach ($sitemap->url as $url) {
            $lastmods[substr((string) $url->loc, strlen(self::ORIGIN))] = (string) $url->lastmod;
        }
        ksort($lastmods);

        return $lastmods;
    }

    public function testInternalLinksInEnglishTextLeadToTheEnglishPageWhereThereIsOne(): void
    {
        $this->translateTermine();
        $news = 'pg_01JFQ9NEWS0000000000000000';
        mkdir("$this->site/content/aktuelles");
        copy(__DIR__ . '/fixtures/artikel.page.json', "$this->site/content/aktuelles/page.json");
        $text = self::doc(['Book ', self::KURS . '#anmeldung'], [' or ', self::KONTAKT]);
        $this->writePending(self::SECOND, [[$news, 'text', 'en', null, self::translation($text, 'unbekannt')]]);
        [$exitCode, $stdout] = $this->leporello(['publish', self::SECOND]);
        self::assertSame(0, $exitCode, $stdout);

        $body = $this->get('/en/aktuelles/')['body'];

        self::assertStringContainsString('<a href="/en/events/bread-class/#anmeldung">', $body);
        self::assertStringContainsString('<a href="/kontakt/">', $body, 'A Page without English links to its German page.');
        self::assertStringContainsString('<a href="/termine/brotbackkurs/#anmeldung">', $this->get('/aktuelles/')['body']);
    }

    /** @return iterable<string, array{string}> */
    public static function reservedPaths(): iterable
    {
        foreach (['content', 'storage', 'media', 'cache', 'pointers', 'releases', 'panel', 'mcp', 'assets', 'search', 'en'] as $slug) {
            yield $slug => [$slug];
        }
        yield 'a Page under the home Page' => ['home/neu'];
    }

    #[DataProvider('reservedPaths')]
    public function testAPageCannotMoveToAReservedPath(string $path): void
    {
        $original = $this->read('content/kontakt/page.json');
        $this->writePending(self::FIRST, [[self::KONTAKT, '$path', null, 'kontakt', $path]]);

        [$exitCode, $stdout] = $this->leporello(['publish', self::FIRST]);

        self::assertSame(1, $exitCode, $stdout);
        $result = self::decode($stdout);
        self::assertSame('invalid', $result['result']);
        self::assertSame([['page' => self::KONTAKT, 'field' => '$path', 'message' => self::reservedMessage($path), 'code' => 'reservedPath']], $result['problems']);
        self::assertSame($original, $this->read('content/kontakt/page.json'));
    }

    #[DataProvider('reservedPaths')]
    public function testAPageAtAReservedPathIsNotServedAndCheckReportsIt(string $path): void
    {
        mkdir("$this->site/content/$path", 0777, true);
        rename("$this->site/content/kontakt/page.json", "$this->site/content/$path/page.json");
        rmdir("$this->site/content/kontakt");

        $response = $this->get("/$path/");
        self::assertNotSame(200, $response['status']);
        self::assertStringNotContainsString('Kontakt', $response['body']);
        [$exitCode, $stdout] = $this->leporello(['check']);
        self::assertSame(1, $exitCode);
        self::assertSame(
            [['file' => "content/$path/page.json", 'page' => self::KONTAKT, 'message' => self::reservedMessage($path)]],
            self::decode($stdout)['content'],
        );
    }

    public function testTheHomePageHasOnlyTheRootPath(): void
    {
        self::assertSame(200, $this->get('/')['status']);
        self::assertSame(404, $this->get('/home/')['status']);
        self::assertSame(404, $this->get('/home')['status']);
    }

    private static function reservedMessage(string $path): string
    {
        return str_starts_with($path, 'home/')
            ? 'sits under the home Page, which is / and has no child Pages'
            : "starts with the reserved slug $path, which the webspace or a language uses";
    }

    /** Termine becomes Events and its Brotbackkurs the Bread baking class, both with their own slug. */
    private function translateTermine(): void
    {
        $this->writePending(self::FIRST, [
            [self::TERMINE, '$slug', 'en', null, self::translation('events', 'termine')],
            [self::TERMINE, 'title', 'en', null, self::translation('Events', 'Termine')],
            [self::KURS, '$slug', 'en', null, self::translation('bread-class', 'brotbackkurs')],
            [self::KURS, 'title', 'en', null, self::translation('Bread baking class', 'Brotbackkurs')],
        ]);
        [$exitCode, $stdout] = $this->leporello(['publish', self::FIRST]);
        self::assertSame(0, $exitCode, $stdout);
    }

    /** @return array<string, string> each menu link's URL and its text */
    private function menu(string $html): array
    {
        self::assertSame(1, preg_match('~<nav>(.*?)</nav>~s', $html, $nav), $html);
        preg_match_all('~<a href="([^"]*)">([^<]*)</a>~', $nav[1] ?? '', $links, PREG_SET_ORDER);

        return array_column($links, 2, 1);
    }

    /**
     * A rich text paragraph per argument, each a text run and a link to a Page.
     *
     * @param array{string, string} ...$paragraphs text and link target
     * @return array<string, mixed>
     */
    private static function doc(array ...$paragraphs): array
    {
        return ['type' => 'doc', 'content' => array_map(static fn (array $paragraph) => ['type' => 'paragraph', 'content' => [
            ['type' => 'text', 'text' => $paragraph[0]],
            ['type' => 'text', 'marks' => [['type' => 'link', 'attrs' => ['href' => $paragraph[1]]]], 'text' => 'here'],
        ]], $paragraphs)];
    }

    /** @return array{value: mixed, source: string} */
    private static function translation(mixed $value, string $german): array
    {
        return ['value' => $value, 'source' => substr(hash('sha256', json_encode($german, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)), 0, 16)];
    }

    private function assertCheckIsClean(): void
    {
        [$exitCode, $stdout] = $this->leporello(['check']);
        self::assertSame(['config' => [], 'schema' => [], 'phpstan' => [], 'content' => [], 'drift' => [], 'render' => [], 'clockReads' => [], 'pending' => [], 'stale' => []], self::decode($stdout));
        self::assertSame(0, $exitCode);
    }

    /** @param list<array{string, string, ?string, mixed, mixed}> $changes page, field, lang, before and after */
    private function writePending(string $id, array $changes): void
    {
        @mkdir("$this->site/content/.changes/pending");
        file_put_contents("$this->site/content/.changes/pending/$id.json", json_encode([
            'id' => $id,
            'status' => 'editing',
            'format' => 2,
            'author' => 'user:anna',
            'changes' => array_map(static fn (array $change) => ['page' => $change[0], 'field' => $change[1]]
                + ($change[2] === null ? [] : ['lang' => $change[2]])
                + ['before' => $change[3], 'after' => $change[4]], $changes),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }
}
