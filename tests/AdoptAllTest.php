<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Seams 1 and 2: `leporello adopt --all` makes the Pages and media files an importer wrote the start of the
 * Site's history. The fixture's Pages and files are written by hand, so its log knows none of them.
 */
final class AdoptAllTest extends TestCase
{
    use CrashHarness;
    use FirstAdmin;
    use PanelClient;
    use RedirectChanges {
        RedirectChanges::publish as private publishChanges;
    }
    use SearchPages;
    use SecondFactorLogin;
    use Webspace {
        tearDown as private tearDownWebspace;
    }

    private const string HOME = 'pg_01JFQ9H0ME0000000000000000';
    private const string KONTAKT = 'pg_01JFQ9K0NTAKT0000000000000';

    protected function tearDown(): void
    {
        $this->tearDownWebspace();
        $this->removeSnapshots();
    }

    public function testItRecordsEveryPageAndFileOnceAndFromThenOnEveryHandEditIsDrift(): void
    {
        $content = $this->pages();

        $answer = $this->adoptAll();

        self::assertSame(['live', 1, count($content), 2], [$answer['result'], $answer['seq'], $answer['pages'], $answer['media']]);
        $entry = $this->logEntry(1);
        self::assertSame(['sync', $answer['id']], [$entry['author'] ?? null, $entry['id'] ?? null]);
        self::assertSame($content, $this->pages(), 'It changes no Page.');
        self::assertSame(['result' => 'clean'], $this->adoptAll(), 'A second run finds nothing new.');
        self::assertSame([], $this->drift());

        $this->replaceIn(self::KURS_FILE, '"raum": "Backstube"', '"raum": "Hafenspeicher"');
        self::assertSame([[self::KURS, '$page']], $this->drift());
        [$exitCode, $stdout] = $this->leporello(['adopt']);
        self::assertSame([0, 'live', 2], [$exitCode, self::decode($stdout)['result'], self::decode($stdout)['seq'] ?? null], $stdout);
        self::assertSame([], $this->drift());
    }

    public function testItGivesNoPageAndNoFileTheDayOfTheAdoption(): void
    {
        $template = $this->release() . '/site/templates/termin.php';
        file_put_contents($template, '<p>Stand <?= $page->bild->file()?->replaced()?->format(\'d.m.Y\') ?>.</p>', FILE_APPEND);
        $this->adoptAll();

        self::assertStringContainsString('<p>Stand .</p>', $this->get('/termine/brotbackkurs/')['body']);
        self::assertStringNotContainsString('<lastmod>', $this->get('/sitemap.xml')['body']);

        $this->replaceIn(self::KURS_FILE, '"raum": "Backstube"', '"raum": "Hafenspeicher"');
        $this->adoptAll();
        self::assertStringContainsString('<lastmod>', $this->get('/sitemap.xml')['body'], 'What changed since has its day.');
    }

    public function testAHandEditRecordedWithAnImportHasTheDayItWasRecorded(): void
    {
        $this->publishChanges([[self::KURS, 'raum', null, 'Backstube', null]]);
        $this->replaceIn(self::KURS_FILE, '"raum": null', '"raum": "Hafenspeicher"');

        self::assertSame(0, $this->leporello(['adopt', '--all'], ['LEPORELLO_TEST_NOW' => '2031-05-01T08:00:00Z'])[0]);

        self::assertMatchesRegularExpression('~/termine/brotbackkurs/</loc><lastmod>2031-05-01T~', $this->get('/sitemap.xml')['body']);
    }

    public function testAPageAndAFileSomeonePutBackHaveTheDayThatWasRecorded(): void
    {
        $template = $this->release() . '/site/templates/termin.php';
        file_put_contents($template, '<p>Stand <?= $page->bild->file()?->replaced()?->format(\'d.m.Y\') ?>.</p>', FILE_APPEND);
        $this->adoptAll();
        $folders = ['foto' => 'media/md_01JFQB00000000000000000000', 'seite' => 'content/termine/brotbackkurs'];
        foreach ($folders as $aside => $folder) {
            rename("$this->site/$folder", "$this->site/$aside");
        }
        self::assertSame(0, $this->leporello(['adopt', '--all'], ['LEPORELLO_TEST_NOW' => '2030-01-01T08:00:00Z'])[0]);
        foreach ($folders as $aside => $folder) {
            rename("$this->site/$aside", "$this->site/$folder");
        }
        // Beside an import, which makes the set an adoption.
        mkdir("$this->site/content/neu");
        file_put_contents("$this->site/content/neu/page.json", str_replace(self::KONTAKT, 'pg_01JFQ9NEW00000000000000000', $this->read('content/kontakt/page.json')));

        [$exitCode, $stdout] = $this->leporello(['adopt', '--all'], ['LEPORELLO_TEST_NOW' => '2031-05-01T08:00:00Z']);

        self::assertSame([0, 'ad_'], [$exitCode, substr(self::stringAt(self::decode($stdout), 'id'), 0, 3)], $stdout);
        $sitemap = $this->get('/sitemap.xml')['body'];
        self::assertMatchesRegularExpression('~/termine/brotbackkurs/</loc><lastmod>2031-05-01T~', $sitemap);
        self::assertStringContainsString('/neu/</loc></url>', $sitemap, 'The import has no day.');
        self::assertStringContainsString('<p>Stand 01.05.2031.</p>', $this->get('/termine/brotbackkurs/')['body']);
    }

    public function testASecondImportReachesVisitorsAndTheSearch(): void
    {
        $this->adoptAll();
        self::assertStringContainsString('>Kontakt</h1>', $this->get('/kontakt/')['body']);
        self::assertFileExists("$this->site/cache/kontakt/index.html");

        // The importer runs again: one Page has another title, one lies elsewhere, one is gone and one is new.
        $this->replaceIn('content/kontakt/page.json', '"title": "Kontakt"', '"title": "Anfahrt"');
        rename("$this->site/content/termine/brotbackkurs", "$this->site/content/backkurs");
        self::removeTree("$this->site/content/backstube");
        mkdir("$this->site/content/neu");
        file_put_contents("$this->site/content/neu/page.json", str_replace([self::KONTAKT, 'Anfahrt'], ['pg_01JFQ9NEW00000000000000000', 'Zimtschnecken'], $this->read('content/kontakt/page.json')));
        $answer = $this->adoptAll();

        self::assertSame([2, 4, 0], [$answer['seq'], $answer['pages'], $answer['media']]);
        self::assertFileDoesNotExist("$this->site/cache/kontakt/index.html");
        self::assertStringContainsString('>Anfahrt</h1>', $this->get('/kontakt/')['body']);
        self::assertSame([301, '/backkurs/'], [$this->get('/termine/brotbackkurs/')['status'], $this->get('/termine/brotbackkurs/')['headers']['location'] ?? null]);
        self::assertSame(410, $this->get('/backstube/')['status']);
        self::assertSame(200, $this->get('/neu/')['status']);
        self::assertStringContainsString('/neu/', $this->leporello(['search', 'Zimtschnecken'])[1]);
        self::assertSame([], $this->drift());
    }

    public function testOnASiteWithAHistoryItKeepsTheOldAddressesAndTheEarlierEditsCanStillBeUndone(): void
    {
        $this->logInAsAnna();
        $this->publishChanges(self::move(self::TERMINE, 'termine', 'kurse'));
        $edit = $this->publishAsAnna(['title' => 'Brotbackkurs am Hafen']);

        $answer = $this->adoptAll();

        self::assertSame(['live', 3], [$answer['result'], $answer['seq']]);
        self::assertSame([], $this->drift());
        // The course was never named by a move. Its address changed with the Page above it.
        foreach (['/termine/' => '/kurse/', '/termine/brotbackkurs/' => '/kurse/brotbackkurs/'] as $old => $new) {
            $response = $this->get($old);
            self::assertSame([301, $new], [$response['status'], $response['headers']['location'] ?? null], $old);
        }
        $revert = $this->api('POST', 'pages/' . self::KURS . '/revert', ['id' => $edit]);
        self::assertSame(200, $revert['status'], $revert['body']);
        self::assertStringContainsString('>Brotbackkurs</h1>', $this->get('/kurse/brotbackkurs/')['body']);
        self::assertSame(['result' => 'clean'], $this->adoptAll());
    }

    public function testAfterAContentFormatStepItStillRecordsWhereEachPageLies(): void
    {
        $this->migrateFromFormat1();
        $pages = count($this->pages());

        $answer = $this->adoptAll();

        self::assertSame([2, $pages, 2], [$answer['seq'], $answer['pages'], $answer['media']], 'The step recorded each Page whole, but not its place.');
        self::assertSame(['result' => 'clean'], $this->adoptAll());
        self::assertSame(200, $this->get('/kontakt/')['status']);
        rename("$this->site/content/kontakt", "$this->site/content/anfahrt");
        self::assertSame([[self::KONTAKT, '$path']], $this->drift());
        self::assertSame(1, $this->adoptAll()['pages']);

        $old = $this->get('/kontakt/');
        self::assertSame([301, '/anfahrt/'], [$old['status'], $old['headers']['location'] ?? null]);
        self::assertSame(['/anfahrt/'], $this->found('Kontakt'));
        self::assertSame([], $this->drift());
    }

    public function testAPageMovedByHandSinceAContentFormatStepIsFoundWhereItLiesNow(): void
    {
        $this->migrateFromFormat1();
        self::assertSame(200, $this->get('/kontakt/')['status']);
        self::assertSame(['/kontakt/'], $this->found('Kontakt'));
        rename("$this->site/content/kontakt", "$this->site/content/anfahrt");

        $this->adoptAll();

        self::assertFileDoesNotExist("$this->site/cache/kontakt/index.html");
        self::assertSame([404, 200], [$this->get('/kontakt/')['status'], $this->get('/anfahrt/')['status']], 'No entry knows the address before.');
        self::assertSame(['/anfahrt/'], $this->found('Kontakt'));
    }

    public function testAnEnglishSlugChangedByHandRedirectsFromTheOneBefore(): void
    {
        $file = 'content/termine/page.json';
        $page = self::decode($this->read($file));
        foreach (['events', 'dates'] as $slug) {
            $page['translations'] = ['en' => ['$slug' => self::translation($slug, 'termine'), 'title' => self::translation('Events', 'Termine')]];
            file_put_contents("$this->site/$file", json_encode($page, JSON_THROW_ON_ERROR));
            $this->adoptAll();
            self::assertSame(200, $this->get("/en/$slug/")['status']);
        }

        $old = $this->get('/en/events/');
        self::assertSame([301, '/en/dates/'], [$old['status'], $old['headers']['location'] ?? null]);
        self::assertSame(0, $this->leporello(['export'])[0]);
        self::assertStringContainsString("RewriteRule ^en/events/?$ /en/dates/ [R=301,L]\n", $this->read('public/.htaccess'));
    }

    public function testRueckgaengigUndoesALaterEditButNeverTheAdoption(): void
    {
        $this->logInAsAnna();
        // One Page and no files: undoing the set would otherwise be a deletion like any other.
        foreach (['backstube', 'kontakt', 'termine'] as $page) {
            self::removeTree("$this->site/content/$page");
        }
        self::removeTree("$this->site/media");
        $home = $this->read('content/home/page.json');
        $adoption = $this->adoptAll()['id'];

        $revert = $this->api('POST', 'pages/' . self::HOME . '/revert', ['id' => $adoption]);

        self::assertSame([422, 'cannot'], [$revert['status'], self::body($revert)['code']], $revert['body']);
        self::assertSame($home, $this->read('content/home/page.json'));

        $saved = $this->api('PUT', 'pages/' . self::HOME . '/change-set', ['rev' => 0, 'changes' => [['field' => 'title', 'after' => 'Backstube']]]);
        self::assertSame(200, $saved['status'], $saved['body']);
        $published = $this->api('POST', 'pages/' . self::HOME . '/change-set/publish', ['rev' => 1]);
        self::assertSame(200, $published['status'], $published['body']);
        self::assertNotSame($home, $this->read('content/home/page.json'));
        $revert = $this->api('POST', 'pages/' . self::HOME . '/revert', ['id' => self::body($published)['id']]);
        self::assertSame(200, $revert['status'], $revert['body']);
        self::assertSame($home, $this->read('content/home/page.json'));
    }

    public function testAPageThatDoesNotParseStopsItBeforeItRecordsAnything(): void
    {
        file_put_contents("$this->site/content/kontakt/page.json", '{"format": 2,');

        [$exitCode, $stdout] = $this->leporello(['adopt', '--all']);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('kontakt/page.json', $stdout);
        self::assertNull($this->logEntry(1));
    }

    public function testAKillAtAnyPointLeavesNoHistoryOrAWholeOne(): void
    {
        $site = $this->snapshot();
        $points = self::crashPoints($this->leporello(['adopt', '--all'], ['LEPORELLO_TEST_TRACE' => '1'])[2]);
        self::assertContains('linked', $points);
        foreach (array_keys($points) as $point) {
            $this->restore($site);
            self::assertSame(9, $this->leporello(['adopt', '--all'], ['LEPORELLO_TEST_CRASH_AT' => (string) $point])[0], "$point $points[$point]");

            $wasLive = $this->logEntry(1) !== null;
            self::assertSame($wasLive ? 'clean' : 'live', $this->adoptAll()['result'], "$point $points[$point]");

            self::assertIsArray($this->logEntry(1));
            self::assertNull($this->logEntry(2));
            self::assertStringContainsString('/kontakt/', $this->leporello(['search', 'Kontakt'])[1], "$point $points[$point]");
        }
    }

    public function testRedactErasesAValueTheAdoptionRecorded(): void
    {
        $this->adoptAll();
        $this->publishChanges([[self::KONTAKT, 'title', null, 'Kontakt', 'Anfahrt']]);

        [$exitCode, $stdout] = $this->leporello(['redact', self::KONTAKT, 'title', 'Löschantrag']);

        self::assertSame(0, $exitCode, $stdout);
        self::assertSame([1, 2], self::decode($stdout)['seqs']);
        self::assertStringNotContainsString('"Kontakt"', $this->read('content/.changes/log/0000/00000001.json'));
        self::assertSame([], $this->drift());
        self::assertSame(['result' => 'clean'], $this->adoptAll());
    }

    /** A Site from before format 2, whose log then holds the step to it and nothing else. */
    private function migrateFromFormat1(): void
    {
        $this->toFormat1();
        [$exitCode, $stdout] = $this->leporello(['migrate']);
        self::assertSame(0, $exitCode, $stdout);
        self::assertSame(2, $this->siteFormat());
        self::assertStringStartsWith('mg_', self::stringAt($this->logEntry(1) ?? [], 'id'));
    }

    /** @return list<string> the URLs the search finds for $query */
    private function found(string $query): array
    {
        return array_column($this->search($query)['hits'], 'url');
    }

    private function logInAsAnna(): void
    {
        $this->createFirstAdmin(self::EMAIL, self::PASSWORD);
        $this->anna = $this->logIn();
    }

    /** @return array<mixed> */
    private function adoptAll(): array
    {
        [$exitCode, $stdout, $stderr] = $this->leporello(['adopt', '--all']);
        self::assertSame([0, ''], [$exitCode, $stderr], $stdout);

        return self::decode($stdout);
    }

    /** @return list<array{mixed, mixed}> the Page and the Field of each finding of `check` */
    private function drift(): array
    {
        $drift = self::decode($this->leporello(['check'])[1])['drift'] ?? null;
        self::assertIsArray($drift);

        return array_values(array_map(static fn (mixed $finding): array => is_array($finding) ? [$finding['page'], $finding['field']] : [null, null], $drift));
    }

    private function replaceIn(string $file, string $old, string $new): void
    {
        $json = $this->read($file);
        self::assertStringContainsString($old, $json);
        file_put_contents("$this->site/$file", str_replace($old, $new, $json));
    }

    /** @return array<string, string> every page.json, by path */
    private function pages(): array
    {
        return array_filter($this->tree(), static fn (string $path): bool => basename($path) === 'page.json', ARRAY_FILTER_USE_KEY);
    }
}
