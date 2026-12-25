<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Seam 1: what Publish and `export` write to the search index. Each language's manifest names its
 * current version and the one before; a version is a folder that never changes, written in full
 * before the manifest switches to it in one rename. A Publish killed at any point leaves the
 * previous version serving, and the next one finishes the switch.
 */
final class SearchIndexTest extends TestCase
{
    use CrashHarness;
    use SearchPages;
    use TestPdfs;
    use FixtureSite {
        setUp as copyFixture;
        tearDown as removeFixture;
    }

    private const string HOME = 'pg_01JFQ9H0ME0000000000000000';
    private const string COURSE = 'pg_01JFQ9BR0T0000000000000000';
    private const string FIRST_TITLE = 'Backstube Möwe – Brot & Kuchen';
    private const string NOW = '2027-12-20T08:00:00Z';

    protected function setUp(): void
    {
        $this->copyFixture();
        @mkdir("$this->site/content/.changes/pending", 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeFixture();
        $this->removeSnapshots();
    }

    public function testEachPublishSwitchesToANewVersionAndKeepsTheOneBefore(): void
    {
        $this->publish('cs_01JFZ000000000000000000001', self::HOME, 'title', self::FIRST_TITLE, 'Sommerfest am Hafen');
        $first = $this->manifest('de');
        self::assertNull($first['previous']);
        self::assertSame(1, $first['seq']);
        self::assertSame([$first['version']], $this->versions('de'));
        self::assertSame(['/'], $this->urls('Sommerfest'));

        $this->publish('cs_01JFZ000000000000000000002', self::HOME, 'title', 'Sommerfest am Hafen', 'Herbstmarkt');
        $second = $this->manifest('de');
        self::assertNotSame($first['version'], $second['version']);
        self::assertSame($first['version'], $second['previous']);
        self::assertEqualsCanonicalizing([$first['version'], $second['version']], $this->versions('de'), 'The version before stays for visitors who loaded the old manifest.');
        self::assertSame([], $this->urls('Sommerfest'));
        self::assertSame(['/'], $this->urls('Herbstmarkt'));

        $this->publish('cs_01JFZ000000000000000000003', self::HOME, 'title', 'Herbstmarkt', 'Wintermarkt');
        $third = $this->manifest('de');
        self::assertSame($second['version'], $third['previous']);
        self::assertEqualsCanonicalizing([$second['version'], $third['version']], $this->versions('de'), 'The next switch deletes the oldest version.');
    }

    public function testEveryLanguageHasItsOwnIndex(): void
    {
        $this->publish('cs_01JFZ000000000000000000001', self::HOME, 'title', self::FIRST_TITLE, 'Sommerfest am Hafen');

        self::assertSame(1, $this->manifest('en')['seq']);
        self::assertSame(0, $this->manifest('en')['n'], 'No fixture Page is translated.');
        self::assertSame(5, $this->manifest('de')['n']);
    }

    public function testAPublishThatChangesNothingSearchedKeepsTheVersion(): void
    {
        $this->publish('cs_01JFZ000000000000000000001', self::HOME, 'title', self::FIRST_TITLE, 'Sommerfest am Hafen');
        $before = $this->manifest('de');

        $this->publish('cs_01JFZ000000000000000000002', self::COURSE, 'plaetze', 12, 8);

        $after = $this->manifest('de');
        self::assertSame(2, $after['seq']);
        self::assertSame($before['version'], $after['version'], 'A number is not searched, so the index is the same.');
        self::assertNull($after['previous']);
    }

    public function testOnlyTheTextAVisitorReadsOnAListedPageIsSearched(): void
    {
        $schema = $this->read('site/schema.php');
        $schema = str_replace("Text::make('raum', 'Raum')->translatable(false)", "Text::make('raum', 'Raum')->translatable(false)->search(false)", $schema);
        $schema = str_replace("Template::make('angebot', 'Angebot')", "Template::make('angebot', 'Angebot')->search(false)", $schema);
        file_put_contents("$this->site/site/schema.php", $schema);
        // The hero is the only Section in the dark Tone.
        $backstube = str_replace('"tone": "dunkel",', "\"tone\": \"dunkel\",\n                \"hidden\": true,", $this->read('content/backstube/page.json'), $replaced);
        self::assertSame(1, $replaced);
        file_put_contents("$this->site/content/backstube/page.json", $backstube);
        $this->writePage('sonderangebot', 'angebot', 'listed', ['title' => 'Sonderangebot', 'gilt' => ['von' => '2027-01-01', 'bis' => '2027-01-31']]);
        $this->writePage('entwurf', 'artikel', 'draft', ['title' => 'Entwurfsseite', 'text' => self::doc('Noch nicht fertig.')]);
        $this->writePage('versteckt', 'artikel', 'unlisted', ['title' => 'Geheimseite', 'text' => self::doc('Nur mit dem Link zu finden.')]);

        $this->publish('cs_01JFZ000000000000000000001', self::HOME, 'title', self::FIRST_TITLE, 'Sommerfest im Garten');

        self::assertSame(
            "Sauerteig von Grund auf\nmit Anna aus der Backstube\nBrot wie früher\nDrei Stunden Sauerteig, dann Rezepte\nSchürze mitbringen",
            $this->fragment('de', '/termine/brotbackkurs/'),
            'Not the room, which is search: false, nor the image, link, dates, time, numbers, option, toggle, phone or email.',
        );
        self::assertSame(
            "Öffnungszeiten\nMo–Fr\n7–18 Uhr\nSo\nUnser Brot\nMontags backen wir nur Brot.\nMit Sauerteig",
            $this->fragment('de', '/backstube/'),
            'The list items, rich text and Embed of the visible Sections, not the hidden hero.',
        );
        self::assertSame(['/termine/brotbackkurs/'], $this->urls('Brotbackkurs'));
        foreach (['Hafen', 'Sonderangebot', 'Entwurfsseite', 'Geheimseite', 'md_01JFQB00000000000000000000', '2027', '49', 'example', 'kurse', '4298'] as $query) {
            self::assertSame([], $this->urls($query), $query);
        }
        self::assertEqualsCanonicalizing(['/', '/backstube/', '/kontakt/', '/termine/', '/termine/brotbackkurs/'], $this->indexedUrls('de'), 'Not the draft, the unlisted Page or the Page of a Template that is not searched.');
    }

    /** An editor may have taken a Page out of the search by taking it out of the menu, so only the Schema changes that. */
    public function testTheSearchFindsUnlistedPagesOnlyOfATemplateThatSaysSo(): void
    {
        file_put_contents("$this->site.pdf", self::textPdf(['Roggenmischbrot 3,90 €']));
        $pdf = self::decode($this->leporello(['media:import', "$this->site.pdf"])[1])['media'];
        self::assertIsString($pdf);
        unlink("$this->site.pdf");
        $link = (object) ['type' => 'doc', 'content' => [(object) ['type' => 'paragraph', 'content' => [(object) ['type' => 'text', 'marks' => [(object) ['type' => 'link', 'attrs' => (object) ['href' => $pdf]]], 'text' => 'Preisliste']]]]];
        $this->writePage('impressum', 'artikel', 'unlisted', ['title' => 'Impressum', 'text' => $link]);
        $this->writePage('404', 'artikel', 'unlisted', ['title' => 'Nichts gefunden', 'text' => self::doc('Hier war nie etwas.')]);
        $this->writePage('entwurf', 'artikel', 'draft', ['title' => 'Entwurfsseite', 'text' => self::doc('Noch nicht fertig.')]);
        $this->writePage('danke', 'seite', 'unlisted', ['title' => 'Dankeschön']);
        $this->publish('cs_01JFZ000000000000000000001', self::HOME, 'title', self::FIRST_TITLE, 'Sommerfest am Hafen');
        $before = $this->indexedUrls('de');
        self::assertEqualsCanonicalizing(['/', '/backstube/', '/kontakt/', '/termine/', '/termine/brotbackkurs/'], $before);
        self::assertSame([], $this->urls('Roggenmischbrot'), 'Nor a PDF that only an unlisted Page links.');

        file_put_contents("$this->site/site/schema.php", str_replace("Template::make('artikel', 'Artikel')", "Template::make('artikel', 'Artikel')->search(unlisted: true)", $this->read('site/schema.php')));
        $this->publish('cs_01JFZ000000000000000000002', self::HOME, 'title', 'Sommerfest am Hafen', 'Herbstmarkt');

        self::assertSame(['/impressum/'], $this->urls('Impressum'));
        self::assertStringStartsWith("/media/$pdf/", $this->urls('Roggenmischbrot')[0] ?? '');
        self::assertEqualsCanonicalizing([...$before, '/impressum/', ...$this->urls('Roggenmischbrot')], $this->indexedUrls('de'), 'Not the draft, the Page for paths without one or the unlisted Page of another Template.');
        $this->leporello(['build']);
        self::assertStringContainsString('"search": "unlisted"', $this->read('build/schema.json'));
    }

    /** A Publish takes what is still the same from the version before. The Export builds its index from nothing. */
    public function testAfterAnyEditTheIndexIsTheOneBuiltFromNothing(): void
    {
        $this->leporello(['build']);
        $this->writePage('mensa', 'artikel', 'listed', ['title' => 'Mensa', 'text' => self::doc('Montags gibt es 2027 Suppen und Brot.')]);
        $this->publish('cs_01JFZ000000000000000000001', self::HOME, 'title', self::FIRST_TITLE, 'Sommerfest am Hafen');
        $this->assertBuiltAsFromNothing();

        // The same text under another title, a new Page that moves all after it, and one that is gone.
        $this->publish('cs_01JFZ000000000000000000002', self::HOME, 'title', 'Sommerfest am Hafen', 'Herbstmarkt mit Brot');
        $this->assertBuiltAsFromNothing();
        $this->writePage('aula', 'artikel', 'listed', ['title' => 'Aula 7', 'text' => self::doc('Die Aula fasst 300 Gäste.')]);
        unlink("$this->site/content/mensa/page.json");
        $this->publish('cs_01JFZ000000000000000000003', self::HOME, 'title', 'Herbstmarkt mit Brot', 'Wintermarkt');
        $this->assertBuiltAsFromNothing();
        self::assertSame(['/aula/'], $this->urls('Gäste'));
        self::assertSame([], $this->urls('Suppen'));

        // A host that lost or cut a file must not lose its words for good.
        $version = "$this->site/search/de/{$this->manifest('de')['version']}";
        unlink("$version/t/" . bin2hex('au') . '.gz');
        $this->publish('cs_01JFZ000000000000000000004', self::HOME, 'title', 'Wintermarkt', 'Ostermarkt');
        $this->assertBuiltAsFromNothing();
        self::assertSame(['/aula/'], $this->urls('Aula'));
    }

    private function assertBuiltAsFromNothing(): void
    {
        [$exitCode, $stdout] = $this->leporello(['export'], ['LEPORELLO_TEST_NOW' => self::NOW]);
        self::assertSame(0, $exitCode, $stdout);
        $version = $this->manifest('de', 'public/search')['version'];
        self::assertSame($version, $this->manifest('de')['version']);
        self::assertSame(self::filesIn("$this->site/public/search/de/$version"), self::filesIn("$this->site/search/de/$version"));
    }

    public function testAPublishKilledAtAnyPointLeavesThePreviousVersionServingAndTheNextOneFinishesTheSwitch(): void
    {
        $this->publish('cs_01JFZ000000000000000000001', self::HOME, 'title', self::FIRST_TITLE, 'Sommerfest am Hafen');
        $id = 'cs_01JFZ000000000000000000002';
        $this->writePending($id, self::HOME, 'title', 'Sommerfest am Hafen', 'Herbstmarkt');
        $start = $this->snapshot();
        [, , $trace] = $this->leporello(['publish', $id], ['LEPORELLO_TEST_NOW' => self::NOW, 'LEPORELLO_TEST_TRACE' => '1']);
        $points = self::crashPoints($trace);
        self::assertContains('indexWritten', $points);
        self::assertContains('indexSwitched', $points);
        $golden = $this->searchTree();

        foreach ($points as $n => $name) {
            $at = "killed at crash point $n ($name)";
            $this->restore($start);
            [$exitCode] = $this->leporello(['publish', $id], ['LEPORELLO_TEST_NOW' => self::NOW, 'LEPORELLO_TEST_CRASH_AT' => (string) $n]);
            self::assertNotSame(0, $exitCode, $at);
            foreach (['de', 'en'] as $lang) {
                $this->assertServing($lang, $at);
            }
            self::assertCount(1, [...$this->urls('Sommerfest'), ...$this->urls('Herbstmarkt')], "$at: the old index or the new one");

            [$exitCode, $stdout] = $this->leporello(['publish', $id], ['LEPORELLO_TEST_NOW' => self::NOW]);
            self::assertSame(0, $exitCode, "$at: $stdout");
            self::assertSame($golden, $this->searchTree(), "$at: the next Publish finishes the switch");
        }
    }

    public function testAPageThatGoesOfflineLeavesNothingOfItInThePublicIndex(): void
    {
        $this->leporello(['build']);
        $this->publish('cs_01JFZ000000000000000000001', self::HOME, 'title', self::FIRST_TITLE, 'Sommerfest am Hafen');
        $this->publish('cs_01JFZ000000000000000000002', self::COURSE, 'title', 'Brotbackkurs', 'Geheimtreffen');
        $this->leporello(['export'], ['LEPORELLO_TEST_NOW' => self::NOW]);
        self::assertTrue($this->tells('search', 'Geheimtreffen') && $this->tells('public/search', 'Geheimtreffen'));
        $start = $this->snapshot();
        $id = 'cs_01JFZ000000000000000000003';

        $this->publish($id, self::COURSE, '$status', 'listed', 'draft');
        $this->leporello(['export'], ['LEPORELLO_TEST_NOW' => self::NOW]);

        foreach (['search', 'public/search'] as $index) {
            self::assertFalse($this->tells($index, 'Geheimtreffen'), $index);
            self::assertSame([null, [$this->manifest('de', $index)['version']]], [$this->manifest('de', $index)['previous'], $this->versions('de', $index)]);
        }
        $offline = $this->manifest('de')['version'];
        $this->publish('cs_01JFZ000000000000000000004', self::HOME, 'title', 'Sommerfest am Hafen', 'Herbstmarkt');
        self::assertSame($offline, $this->manifest('de')['previous'], 'The next Publish keeps the version before again.');

        $this->restore($start);
        $this->writePending($id, self::COURSE, '$status', 'listed', 'draft');
        $pending = $this->snapshot();
        [, , $trace] = $this->leporello(['publish', $id], ['LEPORELLO_TEST_NOW' => self::NOW, 'LEPORELLO_TEST_TRACE' => '1']);
        foreach (self::crashPoints($trace) as $n => $name) {
            $this->restore($pending);
            $this->leporello(['publish', $id], ['LEPORELLO_TEST_NOW' => self::NOW, 'LEPORELLO_TEST_CRASH_AT' => (string) $n]);
            $this->leporello(['publish', $id], ['LEPORELLO_TEST_NOW' => self::NOW]);
            self::assertFalse($this->tells('search', 'Geheimtreffen'), "killed at crash point $n ($name)");
        }
    }

    public function testADeletedPageLeavesNothingOfItInThePublicIndex(): void
    {
        $this->publish('cs_01JFZ000000000000000000001', self::COURSE, 'title', 'Brotbackkurs', 'Geheimtreffen');
        self::assertTrue($this->tells('search', 'Geheimtreffen'));
        $page = json_decode($this->read('content/termine/brotbackkurs/page.json'));
        file_put_contents("$this->site/content/.changes/pending/cs_01JFZ000000000000000000002.json", json_encode(['id' => 'cs_01JFZ000000000000000000002', 'status' => 'approved', 'format' => 2, 'author' => 'user:anna', 'changes' => [
            ['page' => self::COURSE, 'field' => '$page', 'before' => $page, 'after' => null],
            ['page' => self::COURSE, 'field' => '$path', 'before' => 'termine/brotbackkurs', 'after' => null],
        ]], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));

        [$exitCode, $stdout] = $this->leporello(['publish', 'cs_01JFZ000000000000000000002'], ['LEPORELLO_TEST_NOW' => self::NOW]);

        self::assertSame(0, $exitCode, $stdout);
        self::assertFalse($this->tells('search', 'Geheimtreffen'));
    }

    /** Whether any public file of the index holds $text. */
    private function tells(string $index, string $text): bool
    {
        return array_filter(self::filesIn("$this->site/$index"), static fn (string $bytes): bool => str_contains(str_starts_with($bytes, "\x1f\x8b") ? (string) gzdecode($bytes) : $bytes, $text)) !== [];
    }

    public function testTheExportWritesTheIndexAndKeepsTheVersionBefore(): void
    {
        $this->leporello(['build']);
        [$exitCode, $stdout] = $this->leporello(['export'], ['LEPORELLO_TEST_NOW' => self::NOW]);
        self::assertSame(0, $exitCode, $stdout);
        $first = $this->manifest('de', 'public/search');
        self::assertNull($first['previous']);
        $this->leporello(['due'], ['LEPORELLO_TEST_NOW' => self::NOW]);
        self::assertSame($this->manifest('de')['version'], $first['version']);
        self::assertSame(self::filesIn("$this->site/search/de/{$first['version']}"), self::filesIn("$this->site/public/search/de/{$first['version']}"), 'The same index a Publish writes.');

        $this->publish('cs_01JFZ000000000000000000001', self::HOME, 'title', self::FIRST_TITLE, 'Sommerfest am Hafen');
        $this->leporello(['export'], ['LEPORELLO_TEST_NOW' => self::NOW]);
        $second = $this->manifest('de', 'public/search');
        self::assertSame($first['version'], $second['previous']);
        self::assertEqualsCanonicalizing([$first['version'], $second['version']], $this->versions('de', 'public/search'));
        self::assertSame(self::filesIn("$this->site/search/de/{$first['version']}"), self::filesIn("$this->site/public/search/de/{$first['version']}"));

        $this->publish('cs_01JFZ000000000000000000002', self::HOME, 'title', 'Sommerfest am Hafen', 'Herbstmarkt');
        $this->leporello(['export'], ['LEPORELLO_TEST_NOW' => self::NOW]);
        self::assertEqualsCanonicalizing([$second['version'], $this->manifest('de', 'public/search')['version']], $this->versions('de', 'public/search'));
        self::assertSame(0, $this->manifest('en', 'public/search')['n']);
    }

    private function publish(string $id, string $page, string $field, mixed $before, mixed $after): void
    {
        $this->writePending($id, $page, $field, $before, $after);
        [$exitCode, $stdout] = $this->leporello(['publish', $id], ['LEPORELLO_TEST_NOW' => self::NOW]);
        self::assertSame(0, $exitCode, $stdout);
        self::assertSame('live', self::decode($stdout)['result'], $stdout);
    }

    private function writePending(string $id, string $page, string $field, mixed $before, mixed $after): void
    {
        $changeSet = ['id' => $id, 'status' => 'approved', 'format' => 2, 'author' => 'user:anna', 'changes' => [
            ['page' => $page, 'field' => $field, 'before' => $before, 'after' => $after],
        ]];
        file_put_contents("$this->site/content/.changes/pending/$id.json", json_encode($changeSet, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    }

    /** @return list<string> the URLs a German search finds */
    private function urls(string $query): array
    {
        return array_column($this->search($query)['hits'], 'url');
    }

    /** @return array{version: string, previous: ?string, seq: int, n: int, bucket: int, shards: list<string>} */
    private function manifest(string $lang, string $index = 'search'): array
    {
        $manifest = self::decode($this->read("$index/$lang/manifest.json"));
        ['version' => $version, 'previous' => $previous, 'seq' => $seq, 'n' => $n, 'bucket' => $bucket, 'shards' => $shards] = $manifest;
        self::assertIsString($version);
        self::assertTrue($previous === null || is_string($previous));
        self::assertIsInt($seq);
        self::assertIsInt($n);
        self::assertIsInt($bucket);
        self::assertIsList($shards);
        self::assertContainsOnlyString($shards);

        return ['version' => $version, 'previous' => $previous, 'seq' => $seq, 'n' => $n, 'bucket' => $bucket, 'shards' => $shards];
    }

    /** @return list<string> the version folders on disk */
    private function versions(string $lang, string $index = 'search'): array
    {
        return array_values(array_filter(scandir("$this->site/$index/$lang") ?: [], fn (string $entry) => !in_array($entry, ['.', '..'], true) && is_dir("$this->site/$index/$lang/$entry")));
    }

    /** @return list<string> the URL of every Page in the current version, in index order */
    private function indexedUrls(string $lang): array
    {
        $manifest = $this->manifest($lang);
        $urls = [];
        for ($bucket = 0; $bucket * $manifest['bucket'] < $manifest['n']; $bucket++) {
            $rows = json_decode((string) gzdecode($this->read("search/$lang/{$manifest['version']}/m/$bucket.gz")), true);
            self::assertIsArray($rows);
            foreach ($rows as $row) {
                self::assertIsArray($row);
                self::assertIsString($row[0]);
                $urls[] = $row[0];
            }
        }

        return $urls;
    }

    /** The text the current version holds for the excerpts of a Page. */
    private function fragment(string $lang, string $url): string
    {
        $doc = array_search($url, $this->indexedUrls($lang), true);
        self::assertIsInt($doc, "$url is not indexed");

        return (string) gzdecode($this->read("search/$lang/{$this->manifest($lang)['version']}/f/$doc.gz"));
    }

    /** The manifest names a version that is all there: every shard, bucket and fragment it needs. */
    private function assertServing(string $lang, string $at): void
    {
        $manifest = $this->manifest($lang);
        $version = "$this->site/search/$lang/{$manifest['version']}";
        foreach ($manifest['shards'] as $key) {
            self::assertFileExists("$version/t/" . bin2hex($key) . '.gz', $at);
        }
        for ($doc = 0; $doc < $manifest['n']; $doc++) {
            self::assertFileExists("$version/m/" . intdiv($doc, $manifest['bucket']) . '.gz', $at);
            self::assertFileExists("$version/f/$doc.gz", $at);
        }
    }

    /** @return array<string, string> every file of the search index by path */
    private function searchTree(): array
    {
        return self::filesIn("$this->site/search");
    }

    /** @return array<string, string> */
    private static function filesIn(string $folder): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            $files[substr($file->getPathname(), strlen($folder) + 1)] = (string) file_get_contents($file->getPathname());
        }
        ksort($files);

        return $files;
    }
}
