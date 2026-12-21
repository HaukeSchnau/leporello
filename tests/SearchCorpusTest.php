<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Seam 1: the search spike's bar on the spike's own corpus, 310 Pages of a real Site's text. The
 * corpus is not ours to publish, so it stays out of the repository: set LEPORELLO_TEST_SEARCH_CORPUS
 * to the spike's `docs.json`, a list of `{url, title, text}`, and each item becomes a listed
 * Page of the fixture's `artikel` Template. Without it the test is skipped, and SearchTest's small
 * corpus covers the same cases.
 */
final class SearchCorpusTest extends TestCase
{
    use SearchPages;
    use FixtureSite {
        setUp as copyFixture;
        tearDown as removeFixture;
    }

    /** The PHP builder's hit counts in the search spike, which matched Pagefind's on every query. */
    private const array EXACT = [
        'Anmeldung' => 10,
        'Elternabend' => 5,
        'Mensa' => 14,
        'Oberstufe' => 72,
        'Schulbücher' => 3,
        'Schulbuch' => 3,
        'Schuelerzeitung' => 0,
        'Tag der offenen Tür' => 3,
        'Strasse' => 5,
        'Foerderverein' => 4,
    ];

    /** The same for half-typed queries. */
    private const array TYPING = [
        'Ober' => 74,
        'Oberst' => 73,
        'Schülerz' => 1,
        'Schuelerz' => 1,
        'Förder' => 41,
        'Foerder' => 41,
        'Anmel' => 10,
        'Bläser' => 17,
        'Elternab' => 5,
        'Mens' => 50,
    ];

    protected function setUp(): void
    {
        $corpus = getenv('LEPORELLO_TEST_SEARCH_CORPUS');
        if ($corpus === false || $corpus === '') {
            self::markTestSkipped('Set LEPORELLO_TEST_SEARCH_CORPUS to the search spike\'s docs.json.');
        }
        $this->copyFixture();
        foreach (['home', 'backstube', 'kontakt', 'termine'] as $tree) {
            self::removeTree("$this->site/content/$tree");
        }
        $items = self::decode((string) file_get_contents($corpus));
        foreach ($items as $item) {
            self::assertIsArray($item);
            ['url' => $url, 'title' => $title, 'text' => $text] = $item;
            self::assertIsString($url);
            self::assertIsString($title);
            self::assertIsString($text);
            $this->writePage(trim($url, '/'), 'artikel', 'listed', ['title' => $title, 'text' => $text === '' ? null : self::doc($text)]);
        }
        [$exitCode, $stdout, $stderr] = $this->leporello(['due']);
        self::assertSame(0, $exitCode, $stdout . $stderr);
    }

    protected function tearDown(): void
    {
        if (isset($this->site)) {
            $this->removeFixture();
        }
    }

    public function testTheSpikesQueriesFindAsManyPagesAsInTheSpike(): void
    {
        $found = [];
        foreach (self::EXACT as $query => $total) {
            $found[$query] = $this->search($query)['total'];
        }

        self::assertSame(self::EXACT, $found);
    }

    public function testTheSpikesHalfTypedQueriesFindAsManyPagesAsInTheSpike(): void
    {
        $found = [];
        foreach (self::TYPING as $query => $total) {
            $found[$query] = $this->search($query, prefix: true)['total'];
        }

        self::assertSame(self::TYPING, $found);
    }
}
