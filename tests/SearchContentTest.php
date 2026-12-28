<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Seam 2: `search_content` over `/mcp`. An Assistant searches the published Content in every
 * language through the Site's search index, and each hit names the Field it is in, as `get_page`
 * lists it.
 */
final class SearchContentTest extends TestCase
{
    use SecondFactorLogin;
    use Editors;
    use FirstAdmin;
    use McpCalls;
    use SearchPages;
    use TestPdfs;
    use Webspace {
        setUp as private setUpWebspace;
    }

    private const string BACKSTUBE = 'pg_01JFQ9ABSCHN1TTE0000000000';
    private const string HERO = 'se_01JFQA0HER0000000000000000';

    private string $anfahrt;

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->connectAssistant('anna@backstube-moewe.test', 'Sauerteig seit 1987');
        $this->anfahrt = $this->writePage('anfahrt', 'artikel', 'listed', [
            'title' => 'Anfahrt',
            'text' => self::doc('Parken ist schwierig.', 'Sie finden uns in der Straße am Hafen, gegenüber dem Fischmarkt. Der Eingang liegt im Hof.'),
        ], ['en' => [
            'title' => 'Directions',
            'text' => self::doc('Parking is hard.', 'Find us on the street by the Hafen, opposite the fish market.'),
        ]]);
        $this->writePage('hafenfest', 'artikel', 'draft', ['title' => 'Hafenfest', 'text' => self::doc('Das Fest am Hafen.')]);
    }

    public function testHitsSpanPagesAndLanguagesWithPageFieldPathLanguageAndSnippet(): void
    {
        $this->publishIndex();

        $result = $this->tool('search_content', ['query' => 'Hafen']);

        self::assertSame('Hafen', $result['query']);
        self::assertSame([
            [$this->anfahrt, 'de', 'text', 'Parken ist schwierig. Sie finden uns in der Straße am Hafen, gegenüber dem Fischmarkt. Der Eingang liegt im Hof.'],
            [self::BACKSTUBE, 'de', 'inhalt/' . self::HERO . '/titel', 'Brot vom Hafen'],
            [$this->anfahrt, 'en', 'text', 'Parking is hard. Find us on the street by the Hafen, opposite the fish market.'],
        ], array_map(static fn (array $hit) => [$hit['page'], $hit['lang'], $hit['field'], $hit['snippet']], self::hits($result)), 'The draft Hafenfest is not in the index.');
        self::assertSame(3, $result['total']);
        $hit = self::hits($result)[2];
        self::assertSame(['page', 'title', 'url', 'lang', 'field', 'snippet'], array_keys($hit));
        self::assertSame(['Directions', 'https://backstube-moewe.test/en/anfahrt/'], [$hit['title'], $hit['url']]);
    }

    public function testABrokenIndexNamesNoFolderOfTheServer(): void
    {
        $this->publishIndex();
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$this->site/search", \FilesystemIterator::SKIP_DOTS)) as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            if ($file->getExtension() === 'gz') {
                file_put_contents($file->getPathname(), 'broken');
            }
        }

        $answer = $this->errorText($this->callTool('search_content', ['query' => 'Hafen']));

        self::assertStringContainsString('missing or broken', $answer);
        self::assertStringNotContainsString(basename($this->site), $answer);
    }

    public function testStrasseFindsStrasseWithSharpS(): void
    {
        $this->publishIndex();

        $result = $this->tool('search_content', ['query' => 'Strasse']);

        self::assertSame([[$this->anfahrt, 'de', 'text']], array_map(static fn (array $hit) => [$hit['page'], $hit['lang'], $hit['field']], self::hits($result)));
        self::assertStringContainsString('Straße am Hafen', self::str(self::hits($result)[0]['snippet']));
    }

    public function testAMissingWordFindsNothing(): void
    {
        $this->publishIndex();

        self::assertSame(['query' => 'Hafen Fischbrötchen', 'total' => 0, 'hits' => []], $this->tool('search_content', ['query' => 'Hafen Fischbrötchen']));
        self::assertSame(['query' => 'Fischbrötchen', 'total' => 0, 'hits' => []], $this->tool('search_content', ['query' => 'Fischbrötchen']));
    }

    public function testALongFieldShowsTheTextAroundTheMatch(): void
    {
        $this->writePage('chronik', 'artikel', 'listed', ['title' => 'Chronik', 'text' => self::doc(
            str_repeat('Ein Jahr voller Brot und Kuchen. ', 10) . 'Dann zog die Backstube an den Hafen. ' . str_repeat('Seitdem riecht es dort nach Hefe. ', 10),
        )]);
        $this->publishIndex();

        $snippet = self::str($this->hitIn('Chronik', $this->tool('search_content', ['query' => 'Hafen']))['snippet']);

        self::assertStringContainsString('Dann zog die Backstube an den Hafen.', $snippet);
        self::assertStringStartsWith('…', $snippet);
        self::assertStringEndsWith('…', $snippet);
        self::assertLessThanOrEqual(162, mb_strlen($snippet));
    }

    public function testAHitInsideAnEmbedOrAListItemNamesTheFieldGetPageLists(): void
    {
        $paragraph = (object) ['type' => 'paragraph', 'content' => [(object) ['type' => 'text', 'text' => 'Wir backen jeden Tag.']]];
        $hinweis = (object) ['type' => 'embed', 'attrs' => (object) ['id' => 'em_01JFQSEARCHEMBED0000000000', 'type' => 'hinweis', 'fields' => (object) ['text' => 'Am Feiertag geschlossen.', 'ziel' => null]]];
        $doc = (object) ['type' => 'doc', 'content' => [$paragraph, $hinweis]];
        $id = $this->writePage('backtage', 'abschnitte', 'listed', ['title' => 'Backtage', 'inhalt' => [
            (object) ['id' => 'se_01JFQSEARCHTEXT00000000000', 'type' => 'text', 'variant' => 'normal', 'tone' => 'hell', 'fields' => (object) ['text' => $doc]],
            (object) ['id' => 'se_01JFQSEARCHT1ME00000000000', 'type' => 'oeffnungszeiten', 'variant' => 'tabelle', 'tone' => 'hell', 'fields' => (object) [
                'titel' => 'Zeiten', 'zeiten' => [(object) ['id' => 'it_01JFQSEARCH1TEM00000000000', 'fields' => (object) ['tage' => 'Feiertage', 'zeit' => null]]],
            ]],
        ]]);
        $this->publishIndex();

        $fields = array_column(self::hits($this->tool('search_content', ['query' => 'Feiertag'])), 'field');

        self::assertSame(['inhalt/se_01JFQSEARCHTEXT00000000000/text', 'inhalt/se_01JFQSEARCHT1ME00000000000/zeiten/it_01JFQSEARCH1TEM00000000000/tage'], $fields);
        $listed = array_map(self::str(...), array_column(self::array($this->tool('get_page', ['page' => $id])['fields']), 'path'));
        self::assertSame($fields, array_values(array_intersect($fields, $listed)), 'get_page lists the Field of every hit.');
    }

    public function testAPdfThatAListedPageLinksComesBackAsItsMediaFileWithTheFieldOrItsText(): void
    {
        file_put_contents("$this->site.pdf", self::textPdf(['Preisliste der Backstube Möwe', 'Roggenmischbrot vom Hafen 4,20 €']));
        [$exitCode, $stdout] = $this->leporello(['media:import', "$this->site.pdf"]);
        unlink("$this->site.pdf");
        self::assertSame(0, $exitCode, $stdout);
        $id = self::str(self::decode($stdout)['media']);
        $this->publishChanges([
            ['page' => $id, 'field' => 'title', 'lang' => 'de', 'before' => basename($this->site), 'after' => 'Preisliste'],
            ['page' => $id, 'field' => 'caption', 'lang' => 'de', 'before' => null, 'after' => 'Preise am Hafen'],
        ]);
        $link = (object) ['type' => 'text', 'marks' => [(object) ['type' => 'link', 'attrs' => (object) ['href' => $id]]], 'text' => 'unsere Preise'];
        $this->writePage('preise', 'artikel', 'listed', ['title' => 'Preise', 'text' => (object) ['type' => 'doc', 'content' => [
            (object) ['type' => 'paragraph', 'content' => [(object) ['type' => 'text', 'text' => 'Hier stehen '], $link, (object) ['type' => 'text', 'text' => '.']]],
        ]]]);
        $this->publishIndex();

        $hits = array_values(array_filter(self::hits($this->tool('search_content', ['query' => 'Hafen'])), static fn (array $hit) => $hit['page'] === $id));

        $name = basename(self::str(self::array(self::decode($this->read("media/$id/media.json"))['file'])['name']), '.pdf') . '/Preisliste.pdf';
        self::assertSame([
            [$id, 'Preisliste', "https://backstube-moewe.test/media/$id/$name", 'de', 'caption', 'Preise am Hafen'],
            [$id, 'Preisliste', "https://backstube-moewe.test/media/$id/$name", 'de', '$text', 'Preisliste der Backstube Möwe Roggenmischbrot vom Hafen 4,20 €'],
        ], array_map(static fn (array $hit) => array_values($hit), $hits));
    }

    public function testAFilmAPageLinksComesBackAsItsMediaFile(): void
    {
        [$exitCode, $stdout] = $this->leporello(['media:import', __DIR__ . '/fixtures/media/film.mp4']);
        self::assertSame(0, $exitCode, $stdout);
        $id = self::str(self::decode($stdout)['media']);
        $this->publishChanges([['page' => $id, 'field' => 'caption', 'lang' => 'de', 'before' => null, 'after' => 'Einlaufende Kutter']]);
        $link = (object) ['type' => 'text', 'marks' => [(object) ['type' => 'link', 'attrs' => (object) ['href' => $id]]], 'text' => 'Film'];
        $this->writePage('filme', 'artikel', 'listed', ['title' => 'Filme', 'text' => (object) ['type' => 'doc', 'content' => [(object) ['type' => 'paragraph', 'content' => [$link]]]]]);
        $this->publishIndex();

        $hits = self::hits($this->tool('search_content', ['query' => 'Kutter']));

        self::assertSame([[$id, 'film', 'caption', 'Einlaufende Kutter']], array_map(static fn (array $hit) => [$hit['page'], $hit['title'], $hit['field'], $hit['snippet']], $hits));
        self::assertStringEndsWith('.mp4', self::str($hits[0]['url']));
    }

    public function testSearchContentTakesOneQuery(): void
    {
        $this->publishIndex();

        self::assertStringContainsString('query', $this->toolError('search_content', new \stdClass()));
        self::assertStringContainsString('query', $this->toolError('search_content', ['query' => '  ']));
        self::assertStringContainsString('lang', $this->toolError('search_content', ['query' => 'Hafen', 'lang' => 'de']));
    }

    public function testASiteWithoutAnIndexSaysSo(): void
    {
        self::removeTree("$this->site/search");

        self::assertStringContainsString('search index', $this->toolError('search_content', ['query' => 'Hafen']));
    }

    /**
     * Builds the search index as a Publish does. The Pages written here leave the log's head where
     * it is, so the index the Site built before goes first.
     */
    private function publishIndex(): void
    {
        self::removeTree("$this->site/search");
        [$exitCode, $stdout, $stderr] = $this->leporello(['due']);
        self::assertSame(0, $exitCode, $stdout . $stderr);
    }

    /** @param list<array<string, mixed>> $changes published at once, by Anna */
    private function publishChanges(array $changes): void
    {
        $id = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z';
        @mkdir("$this->site/content/.changes/pending");
        file_put_contents("$this->site/content/.changes/pending/$id.json", json_encode(
            ['id' => $id, 'status' => 'editing', 'format' => 2, 'author' => 'user:anna', 'changes' => $changes],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        ));
        [$exitCode, $stdout] = $this->leporello(['publish', $id]);
        self::assertSame(0, $exitCode, $stdout);
    }

    /** @return array<mixed> */
    private static function array(mixed $value): array
    {
        self::assertIsArray($value);

        return $value;
    }

    /**
     * @param array<mixed> $result
     * @return list<array<string, mixed>>
     */
    private static function hits(array $result): array
    {
        /** @var list<array<string, mixed>> */
        return self::array($result['hits']);
    }

    /**
     * @param array<mixed> $result
     * @return array<string, mixed>
     */
    private function hitIn(string $title, array $result): array
    {
        foreach (self::hits($result) as $hit) {
            if ($hit['title'] === $title) {
                return $hit;
            }
        }
        self::fail("No hit on $title.");
    }
}
