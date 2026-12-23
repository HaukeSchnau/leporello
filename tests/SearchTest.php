<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Seam 1: the search index that Publish and `export` write, read back by `leporello search`, which
 * queries it as the browser client does: BM25 with a title bonus, every word must match, and a
 * missing word finds nothing.
 */
final class SearchTest extends TestCase
{
    use SearchPages;
    use FixtureSite {
        setUp as copyFixture;
    }

    private const string NOW = '2027-12-20T08:00:00Z';

    /**
     * A small German corpus with the spike's hard cases: inflections, compounds that only match from
     * the front, ß and ae/oe/ue spellings, a word that is nowhere, and a phrase whose words are spread
     * over several Pages.
     *
     * @var array<string, array{string, string}> path in `content/` => title and text
     */
    private const array CORPUS = [
        'anmeldung' => ['Anmeldung für den 5. Jahrgang', 'Die Anmeldungen beginnen im Februar. Bitte melden Sie Ihr Kind rechtzeitig an.'],
        'downloads' => ['Downloads', 'Formulare zur Anmeldung und die Schulbuchlisten für alle Jahrgänge.'],
        'mediothek' => ['Mediothek', 'Die Schulbuchausleihe findet in der Mediothek statt. Schüler bringen ihre Schulbücher zurück.'],
        'foerderverein' => ['Förderverein', 'Der Förderverein unterstützt Ausflüge. Sie finden ihn in der Straße am Hafen.'],
        'offene-tuer' => ['Tag der offenen Tür', 'Am Tag der offenen Tür zeigen Schülerinnen und Schüler ihre Projekte.'],
        'schulleben' => ['Schulleben', 'Jeden Tag kocht die Mensa. Die Tür zum Garten bleibt zu.'],
        'anfahrt' => ['Anfahrt', 'Sie finden uns in der Strasse gegenüber der Mensa.'],
    ];

    protected function setUp(): void
    {
        $this->copyFixture();
        foreach (['home', 'backstube', 'kontakt', 'termine'] as $tree) {
            self::removeTree("$this->site/content/$tree");
        }
    }

    /** @return array<string, array{string, int, list<string>}> query => expected hit count and the first hits */
    public static function germanQueries(): array
    {
        return [
            'an inflected word, the Page with it in its title first' => ['Anmeldung', 2, ['/anmeldung/', '/downloads/']],
            'a compound found from the front' => ['Schulbuch', 2, ['/mediothek/']],
            'a plural meets its singular' => ['Schulbücher', 2, ['/mediothek/']],
            'a word that is nowhere finds nothing, not its shorter stem' => ['Schuelerzeitung', 0, []],
            'every word must match' => ['Tag der offenen Tür', 1, ['/offene-tuer/']],
            'ss finds ß' => ['Strasse', 2, []],
            'oe finds ö' => ['Foerderverein', 1, ['/foerderverein/']],
            'a word on two Pages' => ['Mensa', 2, []],
        ];
    }

    /** @param list<string> $first */
    #[\PHPUnit\Framework\Attributes\DataProvider('germanQueries')]
    public function testAGermanQueryFindsThePagesThatHoldEveryWord(string $query, int $total, array $first): void
    {
        $this->writeCorpus();

        $result = $this->search($query);

        self::assertSame($query, $result['query']);
        self::assertSame($total, $result['total']);
        self::assertCount($total, $result['hits']);
        self::assertSame($first, array_slice(array_column($result['hits'], 'url'), 0, count($first)));
    }

    public function testWhileTypingTheLastWordIsAPrefix(): void
    {
        $this->writeCorpus();

        self::assertSame(['/foerderverein/'], array_column($this->search('Förder', prefix: true)['hits'], 'url'));
        self::assertSame(['/foerderverein/'], array_column($this->search('Foerder', prefix: true)['hits'], 'url'));
        self::assertSame(['/offene-tuer/'], array_column($this->search('Tag der offe', prefix: true)['hits'], 'url'));
    }

    public function testTheEnglishIndexFindsInflectedForms(): void
    {
        $this->writePage('aufnahme', 'artikel', 'listed', ['title' => 'Aufnahme', 'text' => self::doc('Eltern melden ihre Kinder an.')], ['en' => [
            'title' => 'Admissions',
            'text' => self::doc('Parents register their children for year 5 before the deadline. Registration forms are online.'),
        ]]);
        $this->writePage('mensa', 'artikel', 'listed', ['title' => 'Mensa', 'text' => self::doc('Das Mittagessen wird vorbestellt.')], ['en' => [
            'title' => 'Canteen',
            'text' => self::doc('Lunches are ordered a day ahead. Children pay with a chip.'),
        ]]);
        $this->leporello(['due'], ['LEPORELLO_TEST_NOW' => self::NOW]);

        foreach (['registering' => ['/en/aufnahme/'], 'registrations' => ['/en/aufnahme/'], 'lunch' => ['/en/mensa/'], 'admission' => ['/en/aufnahme/']] as $query => $urls) {
            self::assertSame($urls, array_column($this->search($query, 'en')['hits'], 'url'), $query);
        }
        self::assertSame(2, $this->search('children', 'en')['total']);
        self::assertSame(0, $this->search('Mittagessen', 'en')['total'], 'Each language has its own index.');
        self::assertSame(['/mensa/'], array_column($this->search('Mittagessen')['hits'], 'url'));
    }

    public function testAHitCarriesItsUrlTitleAndScore(): void
    {
        $this->writeCorpus();

        $hit = $this->search('Mediothek')['hits'][0];

        self::assertSame(['url', 'title', 'score'], array_keys($hit));
        self::assertSame(['/mediothek/', 'Mediothek'], [$hit['url'], $hit['title']]);
        self::assertGreaterThan(0, $hit['score']);
    }

    private function writeCorpus(): void
    {
        foreach (self::CORPUS as $tree => [$title, $text]) {
            $this->writePage($tree, 'artikel', 'listed', ['title' => $title, 'text' => self::doc($text)]);
        }
        [$exitCode, $stdout, $stderr] = $this->leporello(['due'], ['LEPORELLO_TEST_NOW' => self::NOW]);
        self::assertSame(0, $exitCode, $stdout . $stderr);
    }
}
