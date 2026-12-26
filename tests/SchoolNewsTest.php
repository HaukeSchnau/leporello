<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/** Seam 1: what `check` and `export` do with Feeds and the parts of a list. */
final class SchoolNewsTest extends TestCase
{
    use OldAddresses;
    use RedirectChanges;
    use SchoolNews;
    use SearchPages;
    use FixtureSite {
        setUp as private copyFixture;
    }

    protected function setUp(): void
    {
        $this->copyFixture();
        $this->addSchoolNews($this->site);
    }

    public function testCheckFindsNoProblemWithPhpstanReadingTheTypesOfFilterAndPaged(): void
    {
        self::assertSame([], array_filter(self::decode($this->leporello(['check'], self::REAL_PHPSTAN)[1])));

        file_put_contents("$this->site/site/templates/seite.xml.php", '<?php /** @var \Site\SeitePage $page */ if ($page->filter() === \Site\NeuigkeitPageStufeOption::Mittelstufe) { echo $page->paged([1])->last; } ?><x/>');
        $problems = self::decode($this->leporello(['check'], self::REAL_PHPSTAN)[1])['phpstan'];
        self::assertIsArray($problems);
        self::assertSame([
            'Access to an undefined property Leporello\Render\Paged<int>::$last.',
            'Access to undefined constant Site\NeuigkeitPageStufeOption::Mittelstufe.',
            'Parameter #1 (mixed) of echo cannot be converted to string.',
        ], array_column($problems, 'message'));
    }

    public function testCheckRendersEachFeedAndEachPartOfAList(): void
    {
        file_put_contents("$this->site/site/templates/seite.ics.php", "<?php\nthrow new RuntimeException('no calendar');");
        file_put_contents("$this->site/site/templates/aktuelles.php", str_replace('<h1>', '<?php if ($stufe !== null && $liste->number === 2) { throw new RuntimeException("no second page"); } ?><h1>', self::AKTUELLES));
        $problems = self::decode($this->leporello(['check'])[1])['render'];
        self::assertIsArray($problems);

        self::assertEqualsCanonicalizing([
            ['content/aktuelles/page.json', 'site/templates/aktuelles.php:4: no second page'],
            ['content/home/page.json', 'site/templates/seite.ics.php:2: no calendar'],
            ['content/kontakt/page.json', 'site/templates/seite.ics.php:2: no calendar'],
            ['content/termine/page.json', 'site/templates/seite.ics.php:2: no calendar'],
        ], array_map(static fn (mixed $problem): array => is_array($problem) ? [$problem['file'], $problem['message']] : [], $problems));
    }

    public function testCheckNamesWhatASchemaSaysWrongAboutAList(): void
    {
        $schema = $this->read('site/schema.php');
        file_put_contents("$this->site/site/schema.php", str_replace("->paged(3)->filteredBy('neuigkeit', 'stufe')", "->paged(0)->filteredBy('neuigkeit', 'title')", $schema));

        self::assertSame([
            ['path' => 'templates/aktuelles', 'message' => 'is paged(0), but a list shows at least 1 entry at a time'],
            ['path' => 'templates/aktuelles', 'message' => 'is filtered by title of neuigkeit, which is no select Field of a Template'],
        ], self::decode($this->leporello(['check'])[1])['schema']);
    }

    public function testCheckNamesAnOldAddressAtAFeedOrAPartOfAListAndTakesOneThatLeadsThere(): void
    {
        $this->redirectOldAddresses([
            '/termine.ics' => self::KURS,
            '/aktuelles/seite-2' => self::KURS,
            '/alt.ics' => '/termine.ics',
            '/aktuelles?seite=2' => '/aktuelles/seite-2/',
            '/oberstufe' => '/aktuelles/oberstufe/',
            '/mittelstufe' => '/aktuelles/mittelstufe/',
        ]);

        self::assertSame([
            ['path' => '/termine.ics', 'message' => 'never redirects, because a Page has this URL'],
            ['path' => '/aktuelles/seite-2', 'message' => 'never redirects, because a Page has this URL'],
            ['path' => '/mittelstufe', 'message' => 'leads to /aktuelles/mittelstufe/, where no Page is'],
        ], self::decode($this->leporello(['check'])[1])['redirects']);
    }

    public function testCheckNamesAPageThatHidesAFilterOfTheList(): void
    {
        $id = $this->writePage('aktuelles/oberstufe', 'neuigkeit', 'listed', ['title' => 'Oberstufe', 'datum' => '2027-01-01', 'stufe' => null], ['en' => ['title' => 'Sixth form']]);
        $this->writePage('aktuelles/unterstufe', 'neuigkeit', 'draft', ['title' => 'Unterstufe', 'datum' => '2027-01-01', 'stufe' => null]);
        $list = json_decode($this->read('content/aktuelles/page.json'), true);
        self::assertIsArray($list);
        file_put_contents("$this->site/content/aktuelles/page.json", json_encode($list + ['translations' => ['en' => ['$slug' => ['value' => 'news', 'source' => '0000000000000000']]]], JSON_THROW_ON_ERROR));

        $file = 'content/aktuelles/oberstufe/page.json';
        self::assertSame([
            ['file' => $file, 'page' => $id, 'field' => '$path', 'message' => 'its URL /aktuelles/oberstufe/ hides the filter oberstufe of the list at /aktuelles/'],
            ['file' => $file, 'page' => $id, 'field' => '$slug', 'lang' => 'en', 'message' => 'its URL /en/news/oberstufe/ hides the filter oberstufe of the list at /en/news/'],
        ], self::decode($this->leporello(['check'])[1])['content'], 'Not the draft, which no URL serves.');
    }

    public function testCheckNamesAPageThatHidesANumberedPageOfAFilter(): void
    {
        $id = $this->writePage('aktuelles/oberstufe/seite-2', 'seite', 'listed', ['title' => 'Eine andere Seite']);
        $file = 'content/aktuelles/oberstufe/seite-2/page.json';
        self::assertSame([
            ['file' => $file, 'page' => $id, 'field' => '$path', 'message' => 'its URL /aktuelles/oberstufe/seite-2/ hides page 2 of the list at /aktuelles/oberstufe/'],
        ], self::decode($this->leporello(['check'])[1])['content']);

        $list = $this->read('content/aktuelles/page.json');
        file_put_contents("$this->site/content/aktuelles/page.json", str_replace('"status":"listed"', '"status":"draft"', str_replace('"status": "', '"status":"', $list)));
        self::assertStringContainsString('"status":"draft"', $this->read('content/aktuelles/page.json'));
        self::assertSame([], $this->messages('content'), 'A list that is a draft has no address to hide.');
        file_put_contents("$this->site/content/aktuelles/page.json", $list);

        $this->writePage('aktuelles/oberstufe', 'seite', 'listed', ['title' => 'Unsere Oberstufe']);
        self::assertSame(['its URL /aktuelles/oberstufe/ hides the filter oberstufe of the list at /aktuelles/'], $this->messages('content'), 'What is below it is that Page\'s.');
    }

    public function testCheckNamesAFilterThatTheNumberedPagesHide(): void
    {
        $schema = $this->read('site/schema.php');
        file_put_contents("$this->site/site/schema.php", str_replace("oberstufe: 'Oberstufe', unterstufe: 'Unterstufe'", "...['seite-2' => 'Zweite Seite', 'page-3' => 'Dritte', 'seite-zwei' => 'Zwei']", $schema));

        $hidden = static fn (string $option): string => "is filtered by stufe of neuigkeit, whose option $option is the address of a numbered page; give the option another name";
        self::assertSame([$hidden('seite-2'), $hidden('page-3')], $this->messages('schema'));
    }

    public function testCheckNamesAnOldAddressThatLeadsPastTheLastPageOfAList(): void
    {
        $this->publish(self::move($this->pageId('aktuelles'), 'aktuelles', 'neues'));
        $this->redirectOldAddresses([
            '/letzte' => '/neues/seite-3/',
            '/danach' => '/neues/seite-4/',
            '/oberstufe' => '/neues/oberstufe/seite-3/',
            '/umgezogen' => '/aktuelles/seite-3/',
            '/umgezogen-danach' => '/aktuelles/seite-4/',
            '/neues/seite-9' => '/neues/',
        ]);

        self::assertSame([
            ['path' => '/danach', 'message' => 'leads to /neues/seite-4/, where no Page is'],
            ['path' => '/oberstufe', 'message' => 'leads to /neues/oberstufe/seite-3/, where no Page is'],
            ['path' => '/umgezogen-danach', 'message' => 'leads to /aktuelles/seite-4/, where no Page is'],
        ], self::decode($this->leporello(['check'])[1])['redirects']);
    }

    public function testTheExportHoldsTheFeedsAndEveryPartOfTheListAndTheirRedirects(): void
    {
        $this->publish(self::move($this->pageId('aktuelles'), 'aktuelles', 'neues'));
        [$exitCode, $stdout] = $this->leporello(['export']);
        self::assertSame(0, $exitCode, $stdout);

        self::assertSame(['A'], self::entries($this->read('public/neues/seite-3/index.html')));
        self::assertSame(['C'], self::entries($this->read('public/neues/oberstufe/seite-2/index.html')));
        self::assertSame([], self::entries($this->read('public/neues/unterstufe/index.html')));
        self::assertFileDoesNotExist("$this->site/public/neues/seite-4");
        self::assertStringStartsWith('BEGIN:VCALENDAR', $this->read('public/termine.ics'));
        self::assertStringStartsWith('<rss', ltrim($this->read('public/neues.xml')));

        $manifest = self::decode($this->read('public/.export.json'));
        self::assertIsArray($manifest['pages']);
        self::assertContains('/termine.ics', $manifest['pages']);
        self::assertContains('/neues/oberstufe/seite-2/', $manifest['pages']);
        $htaccess = $this->read('public/.htaccess');
        foreach (['aktuelles\.xml/?$ /neues.xml', 'aktuelles/seite\-2/?$ /neues/seite-2/', 'aktuelles/oberstufe/seite\-2/?$ /neues/oberstufe/seite-2/'] as $rule) {
            self::assertStringContainsString("RewriteRule ^$rule [R=301,L]\n", $htaccess);
        }
        self::assertStringContainsString('url=/neues/seite-2/"', $this->read('public/aktuelles/seite-2/index.html'), 'For a host without .htaccess.');
        self::assertSame([], glob("$this->site/public/aktuelles.xml*"), 'A page that sends a browser on is no feed.');
    }

    public function testAFilterThatWorksAtTheOldAddressOfAPageIsExportedInsteadOfItsRedirect(): void
    {
        $moved = $this->writePage('aktuelles/oberstufe', 'seite', 'listed', ['title' => 'Unsere Oberstufe']);
        $gone = $this->writePage('aktuelles/unterstufe', 'seite', 'listed', ['title' => 'Unsere Unterstufe']);
        $this->publish([[$gone, '$page', null, json_decode($this->read('content/aktuelles/unterstufe/page.json')), null], [$gone, '$path', null, 'aktuelles/unterstufe', null]]);
        $this->publish(self::move($moved, 'aktuelles/oberstufe', 'oberstufe'));

        self::assertSame(0, $this->leporello(['export'])[0]);

        self::assertSame(['G', 'E', 'D'], self::entries($this->read('public/aktuelles/oberstufe/index.html')));
        self::assertStringContainsString('<h1>Aktuelles: Unterstufe</h1>', $this->read('public/aktuelles/unterstufe/index.html'));
        $this->assertNothingIsAPageAndARedirect();
        self::assertDoesNotMatchRegularExpression('~\^aktuelles/(ober|unter)stufe/\?~', $this->read('public/.htaccess'));
    }

    public function testAFilterInEnglishIsExportedWhereAPageHasNoEnglish(): void
    {
        $this->publish([[$this->pageId('aktuelles'), 'title', 'en', null, self::translation('News', 'Aktuelles')]]);
        $this->writePage('aktuelles/oberstufe', 'seite', 'listed', ['title' => 'Unsere Oberstufe']);

        self::assertSame(0, $this->leporello(['export'])[0]);

        self::assertStringContainsString('<h1>News: Oberstufe</h1>', $this->read('public/en/aktuelles/oberstufe/index.html'));
        $this->assertNothingIsAPageAndARedirect();
    }

    public function testTheNumberedPagesOfAGermanListAreExportedUnderTheirEnglishAddresses(): void
    {
        self::assertSame(0, $this->leporello(['export'])[0]);

        self::assertStringContainsString("RewriteRule ^en/aktuelles/oberstufe/page\\-2/?$ /aktuelles/oberstufe/seite-2/ [R=302,L]\n", $this->read('public/.htaccess'));
        self::assertStringContainsString('url=/aktuelles/seite-2/"', $this->read('public/en/aktuelles/page-2/index.html'));
        self::assertDirectoryDoesNotExist("$this->site/public/en/aktuelles/seite-2");
    }

    /** @return list<mixed> what `check` says under $key */
    private function messages(string $key): array
    {
        $problems = self::decode($this->leporello(['check'])[1])[$key];
        self::assertIsArray($problems);

        return array_column($problems, 'message');
    }

    private function assertNothingIsAPageAndARedirect(): void
    {
        $manifest = self::decode($this->read('public/.export.json'));
        self::assertIsArray($manifest['pages']);
        self::assertIsArray($manifest['redirects']);
        self::assertSame([], array_values(array_filter(array_keys($manifest['redirects']), static fn (int|string $url): bool => in_array($url, $manifest['pages'], true))));
    }
}
