<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Seam 1: the browser's search client, the bundle a Site serves, finds what `leporello search`
 * finds in the same index: the same hits in the same order, with the same scores, and the same
 * matched terms for its excerpts. Needs `node` on PATH.
 */
final class SearchClientTest extends TestCase
{
    use SearchPages;
    use FixtureSite {
        setUp as copyFixture;
    }

    /**
     * Umlauts and their ae/oe/ue spellings, ß and ss, hyphens, an accent, numbers, compounds, and
     * words on many Pages, so prefix expansions tie on Page count.
     *
     * @var array<string, array{string, string}> path in `content/` => title and text
     */
    private const array CORPUS = [
        'anmeldung' => ['Anmeldung für den 5. Jahrgang', 'Die Anmeldungen beginnen im Februar 2027. Bitte melden Sie Ihr Kind rechtzeitig an.'],
        'downloads' => ['Downloads', 'Formulare zur Anmeldung und die Schulbuchlisten für alle Jahrgänge, Stand 2026. Raum 1009 hat 10000 Bücher.'],
        'mediothek' => ['Mediothek', 'Die Schulbuchausleihe findet in der Mediothek statt. Schüler bringen ihre Schulbücher zurück.'],
        'foerderverein' => ['Förderverein', 'Der Förderverein unterstützt Ausflüge. Sie finden ihn in der Straße am Hafen.'],
        'offene-tuer' => ['Tag der offenen Tür', 'Am Tag der offenen Tür zeigen Schülerinnen und Schüler ihre Projekte im Oberstufen-Café.'],
        'schulleben' => ['Schulleben', 'Jeden Tag kocht die Mensa. Die Tür zum Garten bleibt zu. Elternabend am 12. März.'],
        'anfahrt' => ['Anfahrt', 'Sie finden uns in der Strasse gegenüber der Mensa, Bus 670 bis Schulzentrum.'],
        'mensa' => ['Unsere Mensa', 'Die Mensa kocht frisch. Bezahlt wird mit dem RFID-Chip, aufgeladen per E-Mail-Auftrag.'],
        'oberstufe' => ['Oberstufe', 'Die Oberstufe beginnt mit Jahrgang 11. Oberstufenkoordination, Oberstufenfahrt und Oberstufenball.'],
        'blaeser' => ['Bläserklasse', 'In der Bläserklasse lernen alle ein Blasinstrument. Bläser proben dienstags.'],
        'quelle' => ['Quellen', 'Die Quelle im Schulgarten und der Quader am Eingang. Aquarelle der Klasse 7.'],
    ];

    /** @var list<string> the search spike's queries, and the hard cases of the corpus above */
    private const array QUERIES = [
        'Anmeldung', 'Elternabend', 'Mensa', 'Oberstufe', 'Schulbücher', 'Schulbuch', 'Schuelerzeitung', 'Tag der offenen Tür',
        'Strasse', 'Foerderverein', 'Ober', 'Oberst', 'Schülerz', 'Schuelerz', 'Förder', 'Foerder', 'Anmel', 'Bläser', 'Elternab',
        'Mens', 'Straße', 'STRASSE', 'Strass', 'Hafen Straße', 'Baeser', 'Blaeserklasse', 'Tür', 'Tuer', 'Schü', 'Sch', 'Ob',
        'RFID-Chip', 'RFIDChip', 'RFID Chip', 'Chip', 'E-Mail', 'mail', 'E-Mail-Auf', 'Café', 'Cafe', 'Oberstufen-Ca',
        'Quelle', 'Quel', 'Aquarell', 'Quader', '2027', '2026', '20', '670', '100', '5.', 'Tag der offe', 'Mensa Strasse', 'Mensa Tür',
        'Februar Hafen', '-', 'Schulb Mens',
    ];

    /** @var array<string, string> words whose accents the German stemmer does not fold => the same without them, as a slug */
    private const array ACCENTED = [
        'Café' => 'cafe',
        'Ragoût' => 'ragout',
        'Señor' => 'senor',
        'Façade' => 'facade',
        'Dvořák' => 'dvorak',
        'Việt' => 'viet',
    ];

    private const string NOW = '2027-12-20T08:00:00Z';

    protected function setUp(): void
    {
        $this->copyFixture();
        foreach (['home', 'backstube', 'kontakt', 'termine'] as $tree) {
            self::removeTree("$this->site/content/$tree");
        }
    }

    public function testTheClientFindsWhatLeporelloSearchFindsInTheSameOrder(): void
    {
        foreach (self::CORPUS as $tree => [$title, $text]) {
            $this->writePage($tree, 'artikel', 'listed', ['title' => $title, 'text' => self::doc($text)]);
        }
        $this->publishIndex();

        $this->assertClientMatchesCli('de', self::QUERIES);
    }

    public function testTheEnglishClientFindsWhatLeporelloSearchFinds(): void
    {
        $this->writePage('aufnahme', 'artikel', 'listed', ['title' => 'Aufnahme', 'text' => self::doc('Eltern melden ihre Kinder an.')], ['en' => [
            'title' => 'Admissions',
            'text' => self::doc('Parents register their children for year 5 before the deadline. Registration forms are online, e-mail us.'),
        ]]);
        $this->writePage('mensa', 'artikel', 'listed', ['title' => 'Mensa', 'text' => self::doc('Das Mittagessen wird vorbestellt.')], ['en' => [
            'title' => 'Canteen',
            'text' => self::doc("Lunches are ordered a day ahead. Children pay with a chip at the canteen's café."),
        ]]);
        $this->publishIndex();

        $this->assertClientMatchesCli('en', ['registering', 'registrations', 'regist', 'lunch', 'children', 'child', 'admission', 'e-mail', 'cafe', 'canteen chip', 'Mittagessen', 'canteen\'s']);
    }

    /** A redaction deletes the version before at once, while a page left open still holds the old manifest. */
    public function testAClientWhoseIndexVersionIsGoneSearchesTheNewOne(): void
    {
        $id = $this->writePage('anfahrt', 'artikel', 'listed', ['title' => 'Anfahrt', 'text' => self::doc('Mit dem Bus zum Hafen.')]);
        $this->writePage('mensa', 'artikel', 'listed', ['title' => 'Mensa', 'text' => self::doc('Am Hafen kocht die Mensa.')]);
        $this->publishIndex();
        $old = "$this->site.manifest.json";
        copy("$this->site/search/de/manifest.json", $old);
        $version = self::decode((string) file_get_contents($old))['version'];
        self::assertIsString($version);
        @mkdir("$this->site/content/.changes/pending");
        file_put_contents("$this->site/content/.changes/pending/cs_01JFQ8000000000000000000S1.json", json_encode([
            'id' => 'cs_01JFQ8000000000000000000S1', 'status' => 'approved', 'format' => 2, 'author' => 'user:anna',
            'changes' => [['page' => $id, 'field' => 'title', 'before' => 'Anfahrt', 'after' => 'Weg zum Hafen']],
        ], JSON_THROW_ON_ERROR));
        self::assertSame(0, $this->leporello(['publish', 'cs_01JFQ8000000000000000000S1'])[0]);
        self::assertSame(0, $this->leporello(['redact', $id, 'title', 'Löschantrag'])[0]);
        self::assertDirectoryDoesNotExist("$this->site/search/de/$version");

        $answers = $this->client('de', [['query' => 'Hafen', 'typing' => false]], $old);
        unlink($old);

        $expected = $this->searchWithTerms('Hafen', 'de', false);
        self::assertSame(2, $expected['total']);
        self::assertIsArray($answers[0]);
        self::assertIsArray($answers[0]['hits']);
        self::assertSame(array_column($expected['hits'], 'title'), array_column($answers[0]['hits'], 'title'));
    }

    /** A host may lack PHP's intl extension, while every browser has its own normaliser. */
    public function testAnIndexBuiltWithoutIntlIsTheSameAndTheClientFindsItsAccentedWords(): void
    {
        foreach (self::ACCENTED as $word => $plain) {
            $this->writePage($plain, 'artikel', 'listed', ['title' => "Seite $plain", 'text' => self::doc("Hier steht $word im Text.")]);
        }
        $this->publishIndex();
        $withIntl = $this->read('search/de/manifest.json');
        self::removeTree("$this->site/search");

        [$exitCode, $stdout, $stderr] = $this->leporello(['due'], ['LEPORELLO_TEST_NOW' => self::NOW], binary: self::phpWithoutIntl());

        self::assertSame(0, $exitCode, $stdout . $stderr);
        self::assertSame($withIntl, $this->read('search/de/manifest.json'), 'The version is a hash of every term, so both hosts wrote the same ones.');
        $queries = array_map(strval(...), [...array_keys(self::ACCENTED), ...array_values(self::ACCENTED)]);
        $answers = $this->client('de', array_map(static fn (string $query): array => ['query' => $query, 'typing' => false], $queries));
        foreach ($queries as $i => $query) {
            self::assertIsArray($answers[$i]);
            self::assertSame(1, $answers[$i]['total'], "The client finds \"$query\".");
            [$exitCode, $stdout, $stderr] = $this->leporello(['search', '--lang', 'de', $query], binary: self::phpWithoutIntl());
            self::assertSame(0, $exitCode, $stdout . $stderr);
            self::assertSame(1, self::decode($stdout)['total'], "leporello search finds \"$query\".");
        }
    }

    /** The spike's own corpus, 310 Pages, when LEPORELLO_TEST_SEARCH_CORPUS points at its `docs.json`. SearchCorpusTest says more. */
    public function testOnTheSpikeCorpusTheClientFindsWhatLeporelloSearchFinds(): void
    {
        $corpus = getenv('LEPORELLO_TEST_SEARCH_CORPUS');
        if ($corpus === false || $corpus === '') {
            self::markTestSkipped('Set LEPORELLO_TEST_SEARCH_CORPUS to the search spike\'s docs.json.');
        }
        foreach (self::decode((string) file_get_contents($corpus)) as $item) {
            self::assertIsArray($item);
            ['url' => $url, 'title' => $title, 'text' => $text] = $item;
            self::assertIsString($url);
            self::assertIsString($title);
            self::assertIsString($text);
            $this->writePage(trim($url, '/'), 'artikel', 'listed', ['title' => $title, 'text' => $text === '' ? null : self::doc($text)]);
        }
        $this->publishIndex();

        $this->assertClientMatchesCli('de', self::QUERIES);
    }

    /** The flake's PHP without intl, or the test is skipped where the flake did not build it. */
    private static function phpWithoutIntl(): string
    {
        $php = getenv('LEPORELLO_TEST_PHP_NO_INTL');
        if ($php === false || !is_executable($php)) {
            self::markTestSkipped('LEPORELLO_TEST_PHP_NO_INTL names no PHP; the flake\'s checks build it.');
        }

        return $php;
    }

    private function publishIndex(): void
    {
        [$exitCode, $stdout, $stderr] = $this->leporello(['due'], ['LEPORELLO_TEST_NOW' => self::NOW]);
        self::assertSame(0, $exitCode, $stdout . $stderr);
    }

    /** @param list<string> $queries each run as finished words and as typed so far */
    private function assertClientMatchesCli(string $lang, array $queries): void
    {
        $runs = [];
        foreach ($queries as $query) {
            foreach ([false, true] as $typing) {
                $runs[] = ['query' => $query, 'typing' => $typing];
            }
        }
        $client = $this->client($lang, $runs);
        $found = 0;
        foreach ($runs as $i => ['query' => $query, 'typing' => $typing]) {
            $expected = $this->searchWithTerms($query, $lang, $typing);
            $actual = $client[$i];
            $what = ($typing ? 'typing ' : '') . "\"$query\"";
            self::assertIsArray($actual);
            self::assertSame($expected['total'], $actual['total'], $what);
            self::assertSame($expected['terms'], $actual['terms'], $what);
            self::assertIsArray($actual['hits']);
            $hits = array_map(static fn (mixed $hit) => is_array($hit) ? [$hit['url'] ?? null, $hit['title'] ?? null, $hit['score'] ?? null] : null, $actual['hits']);
            self::assertSame(
                array_map(static fn (array $hit) => [$hit['url'], $hit['title']], $expected['hits']),
                array_map(static fn (?array $hit) => $hit === null ? null : array_slice($hit, 0, 2), $hits),
                $what,
            );
            foreach ($expected['hits'] as $j => $hit) {
                $score = $hits[$j][2] ?? null;
                self::assertIsNumeric($score);
                self::assertEqualsWithDelta($hit['score'], $score, 0.0011, "$what, hit $j");
            }
            $found += $expected['total'];
        }
        self::assertGreaterThan(count($runs), $found, 'The queries find something to compare.');
    }

    /** @return array{total: int, hits: list<array{url: string, title: string, score: float}>, terms: list<string>} */
    private function searchWithTerms(string $query, string $lang, bool $typing): array
    {
        [$exitCode, $stdout, $stderr] = $this->leporello(['search', '--lang', $lang, ...($typing ? ['--prefix'] : []), $query]);
        self::assertSame(0, $exitCode, $stdout . $stderr);
        /** @var array{total: int, hits: list<array{url: string, title: string, score: float}>, terms: list<string>} */
        return self::decode($stdout);
    }

    /**
     * @param list<array{query: string, typing: bool}> $runs
     * @param ?string $manifest the older manifest the page loaded, if not the current one
     * @return list<mixed> what the client answers to each
     */
    private function client(string $lang, array $runs, ?string $manifest = null): array
    {
        $process = proc_open(
            ['node', __DIR__ . '/searchclient.mjs', "$this->site/search/$lang", $lang, ...($manifest === null ? [] : [$manifest])],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        fwrite($pipes[0], json_encode($runs, JSON_THROW_ON_ERROR));
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        self::assertSame(0, proc_close($process), $stderr);

        return array_values(self::decode($stdout));
    }
}
