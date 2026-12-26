<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Seam 2 on Apache: the parts of a Page's list at addresses of their own, `/aktuelles/oberstufe/seite-2/`. */
#[Group('apache')]
final class PagedListTest extends TestCase
{
    use OldAddresses;
    use RedirectChanges;
    use SchoolNews;
    use SearchPages;
    use ApacheWebspace {
        startServer as private startApache;
    }

    private function startServer(): void
    {
        $this->addSchoolNews($this->release());
        $this->startApache();
    }

    public function testEachPageOfTheListHasAnAddressThatComesFromTheCache(): void
    {
        foreach (['/aktuelles/' => ['G', 'F', 'E'], '/aktuelles/seite-2/' => ['D', 'C', 'B'], '/aktuelles/seite-3/' => ['A']] as $path => $titles) {
            foreach (['index.php', "cache{$path}index.html"] as $from) {
                $page = $this->get($path);
                self::assertSame([200, $titles], [$page['status'], self::entries($page['body'])], $path . $this->serverLog());
                self::assertSame($from, $this->lastServed());
                self::assertSame(['/aktuelles/', '/aktuelles/seite-2/', '/aktuelles/seite-3/'], self::linked($page['body'], 'seite'));
                self::assertStringContainsString("<link rel=\"canonical\" href=\"https://backstube-moewe.test$path\">", $page['body']);
            }
        }
        self::assertSame(301, $this->get('/aktuelles/seite-2')['status']);
    }

    public function testTheLayoutKnowsThePageNumberAndAFilterLeadsBackToAll(): void
    {
        $layout = $this->release() . '/site/layout.php';
        file_put_contents($layout, '<p class="wo"><?= $page->pageNumber() ?> <?= $page->filterUrl(null) ?></p>', FILE_APPEND);

        self::assertStringContainsString('<p class="wo">2 /aktuelles/</p>', $this->get('/aktuelles/oberstufe/seite-2/')['body']);
        self::assertStringContainsString('<p class="wo">1 /kontakt/</p>', $this->get('/kontakt/')['body']);
    }

    public function testAPathThatIsNoPartOfTheListIsNotFound(): void
    {
        foreach (['/aktuelles/seite-4/', '/aktuelles/seite-1/', '/aktuelles/seite-0/', '/aktuelles/seite-02/', '/aktuelles/page-2/', '/aktuelles/mittelstufe/', '/aktuelles/oberstufe/seite-3/', '/aktuelles/seite-2/oberstufe/', '/aktuelles/seite-2.xml', '/kontakt/seite-2/', '/seite-2/', '/aktuelles/g/seite-2/'] as $path) {
            self::assertSame(404, $this->get($path)['status'], $path);
            self::assertSame('index.php', $this->lastServed(), $path);
            self::assertSame(404, $this->get($path)['status'], $path);
        }
    }

    public function testEachOptionFiltersTheListAtAnAddressOfItsOwn(): void
    {
        $first = $this->get('/aktuelles/oberstufe/')['body'];
        self::assertSame(['G', 'E', 'D'], self::entries($first));
        self::assertStringContainsString('<h1>Aktuelles: Oberstufe</h1>', $first);
        self::assertSame(['/aktuelles/oberstufe/', '/aktuelles/unterstufe/'], self::linked($first, 'stufe'));
        self::assertSame(['/aktuelles/oberstufe/', '/aktuelles/oberstufe/seite-2/'], self::linked($first, 'seite'));
        self::assertSame(['C'], self::entries($this->get('/aktuelles/oberstufe/seite-2/')['body']));
        $empty = $this->get('/aktuelles/unterstufe/');
        self::assertSame([200, []], [$empty['status'], self::entries($empty['body'])], 'Still there while nothing chose it, as the list links to it.');

        $sitemap = $this->get('/sitemap.xml')['body'];
        self::assertStringContainsString('<loc>https://backstube-moewe.test/aktuelles/oberstufe/</loc>', $sitemap);
        self::assertStringNotContainsString('unterstufe', $sitemap);
        self::assertStringNotContainsString('seite-2', $sitemap);
    }

    public function testThePartsFollowEachPublishThatChangesWhatTheyShow(): void
    {
        foreach (['/aktuelles/', '/aktuelles/seite-2/', '/aktuelles/oberstufe/'] as $path) {
            $this->get($path);
        }
        $this->publish([[$this->pageId('aktuelles/d'), 'title', null, 'D', 'Neu']]);
        self::assertSame(['Neu', 'C', 'B'], self::entries($this->get('/aktuelles/seite-2/')['body']));
        self::assertSame(['G', 'E', 'Neu'], self::entries($this->get('/aktuelles/oberstufe/')['body']));

        // Neither of them lists its own Page, yet both show its title.
        $this->publish([[$this->pageId('aktuelles'), 'title', null, 'Aktuelles', 'Neues']]);
        self::assertStringContainsString('<h1>Neues</h1>', $this->get('/aktuelles/seite-2/')['body']);
        self::assertStringContainsString('<h1>Neues: Oberstufe</h1>', $this->get('/aktuelles/oberstufe/')['body']);

        $this->get('/aktuelles/seite-3/');
        $gone = $this->pageId('aktuelles/a');
        $this->publish([[$gone, '$page', null, json_decode($this->read('content/aktuelles/a/page.json')), null], [$gone, '$path', null, 'aktuelles/a', null]]);
        self::assertSame(404, $this->get('/aktuelles/seite-3/')['status'], 'The list is shorter now.');
    }

    public function testAPageOfItsOwnWinsAndAnswersForWhatIsBelowIt(): void
    {
        $this->get('/aktuelles/oberstufe/');
        $page = json_decode('{"format": 2, "id": "pg_01JFQ90BERSTVFE00000000000", "template": "seite", "status": "listed", "fields": {"title": "Unsere Oberstufe"}}');
        $this->publish([['pg_01JFQ90BERSTVFE00000000000', '$page', null, null, $page], ['pg_01JFQ90BERSTVFE00000000000', '$path', null, null, 'aktuelles/oberstufe']]);

        self::assertStringContainsString('Unsere Oberstufe</h1>', $this->get('/aktuelles/oberstufe/')['body']);
        self::assertSame(404, $this->get('/aktuelles/oberstufe/seite-2/')['status']);
        self::assertSame(1, substr_count($this->get('/sitemap.xml')['body'], '/aktuelles/oberstufe/</loc>'));
    }

    public function testAFilterAnswersAtTheOldAddressOfAPageThatMovedAway(): void
    {
        $id = $this->writePage('aktuelles/oberstufe', 'seite', 'listed', ['title' => 'Unsere Oberstufe']);
        self::assertStringContainsString('Unsere Oberstufe', $this->get('/aktuelles/oberstufe/')['body']);
        $this->publish(self::move($id, 'aktuelles/oberstufe', 'oberstufe'));

        foreach (['index.php', 'cache/aktuelles/oberstufe/index.html'] as $from) {
            $filter = $this->get('/aktuelles/oberstufe/');
            self::assertSame([200, ['G', 'E', 'D']], [$filter['status'], self::entries($filter['body'])]);
            self::assertSame($from, $this->lastServed());
        }
        self::assertSame(200, $this->get('/aktuelles/oberstufe/seite-2/')['status']);
    }

    public function testCheckNamesAPageThatHidesANumberedPageOfTheList(): void
    {
        $id = $this->writePage('aktuelles/seite-2', 'seite', 'listed', ['title' => 'Zwei']);

        self::assertSame([['file' => 'content/aktuelles/seite-2/page.json', 'page' => $id, 'field' => '$path', 'message' => 'its URL /aktuelles/seite-2/ hides page 2 of the list at /aktuelles/']], self::decode($this->leporello(['check'])[1])['content']);
    }

    public function testTheSitemapHasTheFiltersOfASelectWithSeveralOptionsWhereItShows(): void
    {
        $schema = $this->release() . '/site/schema.php';
        $before = (string) file_get_contents($schema);
        $after = preg_replace("/(Select::make\\('stufe'(?:(?!Select::make).)*?->options\\([^)]*\\))/s", "Toggle::make('ohne', 'Ohne Stufe'), $1->multiple()->when('ohne', false)", $before, 1);
        self::assertNotSame($before, $after);
        file_put_contents($schema, $after);
        foreach (glob("$this->site/content/aktuelles/*/page.json") ?: [] as $file) {
            $page = self::decode((string) file_get_contents($file));
            self::assertIsArray($page['fields']);
            $isHidden = basename(dirname($file)) === 'a';
            $page['fields'] = ['ohne' => $isHidden, 'stufe' => [$isHidden ? 'unterstufe' : 'oberstufe']] + $page['fields'];
            file_put_contents($file, json_encode($page, JSON_THROW_ON_ERROR));
        }
        self::assertSame(0, $this->leporello(['build'])[0]);

        $sitemap = $this->get('/sitemap.xml')['body'];
        self::assertStringContainsString('/aktuelles/oberstufe/</loc>', $sitemap);
        self::assertStringNotContainsString('unterstufe', $sitemap, 'The one entry that chose it hides the select.');
    }

    public function testThePartsAreInEachLanguageAndGoWhereTheirPageGoes(): void
    {
        $changes = [];
        foreach (['aktuelles' => 'Aktuelles', 'aktuelles/g' => 'G', 'aktuelles/e' => 'E', 'aktuelles/d' => 'D', 'aktuelles/c' => 'C'] as $path => $title) {
            $changes[] = [$this->pageId($path), 'title', 'en', null, self::translation("$title (en)", $title)];
        }
        $this->publish([...$changes, [$this->pageId('aktuelles'), '$slug', 'en', null, self::translation('news', 'aktuelles')]]);

        self::assertSame(['C (en)'], self::entries($this->get('/en/news/page-2/')['body']));
        self::assertSame(['C (en)'], self::entries($this->get('/en/news/oberstufe/page-2/')['body']));
        self::assertSame(404, $this->get('/en/news/seite-2/')['status']);
        self::assertStringContainsString('hreflang="en" href="https://backstube-moewe.test/en/news/oberstufe/"', $this->get('/aktuelles/oberstufe/')['body']);
        self::assertStringNotContainsString('hreflang', $this->get('/aktuelles/seite-2/')['body'], 'The other language may have fewer pages.');

        $this->publish(self::move($this->pageId('aktuelles'), 'aktuelles', 'neues'));
        self::assertSame([301, '/neues/seite-2/'], $this->leads('/aktuelles/seite-2/'));
        self::assertSame([301, '/neues/oberstufe/seite-2/'], $this->leads('/aktuelles/oberstufe/seite-2'));
        foreach (['/aktuelles/mittelstufe/', '/aktuelles/seite-1/', '/aktuelles/oberstufe/seite-1/', '/aktuelles/seite-02/'] as $never) {
            self::assertSame(404, $this->get($never)['status'], $never);
        }
    }

    public function testTheNumberedPagesOfAListThatLostItsEnglishLeadToTheGermanOnes(): void
    {
        $changes = [];
        foreach (['aktuelles' => 'Aktuelles', 'aktuelles/g' => 'G', 'aktuelles/e' => 'E', 'aktuelles/d' => 'D', 'aktuelles/c' => 'C'] as $path => $title) {
            $changes[] = [$this->pageId($path), 'title', 'en', null, self::translation("$title (en)", $title)];
        }
        $this->publish($changes);
        self::assertSame(200, $this->get('/en/aktuelles/oberstufe/page-2/')['status']);
        [$list, $field, $lang, , $english] = $changes[0];
        $this->publish([[$list, $field, $lang, $english, null]]);

        self::assertSame([302, '/aktuelles/seite-2/'], $this->leads('/en/aktuelles/page-2/'));
        self::assertSame([302, '/aktuelles/oberstufe/seite-2/'], $this->leads('/en/aktuelles/oberstufe/page-2'));
        self::assertSame([302, '/aktuelles/oberstufe/'], $this->leads('/en/aktuelles/oberstufe/'));
        self::assertSame(404, $this->get('/en/aktuelles/seite-2/')['status'], 'It never was an address.');
        self::assertSame(0, $this->leporello(['export'])[0]);
        $redirects = self::decode($this->read('public/.export.json'))['redirects'];
        self::assertIsArray($redirects);
        self::assertSame(['status' => 302, 'location' => '/aktuelles/oberstufe/seite-2/'], $redirects['/en/aktuelles/oberstufe/page-2/'] ?? null);
        self::assertArrayNotHasKey('/en/aktuelles/seite-2/', $redirects);
    }

    public function testOldAddressesWithAPageNumberInTheirQueryLeadToTheParts(): void
    {
        $old = [];
        foreach (range(2, 3) as $number) {
            $old["/aktuelles?stufe=oberstufe&seite=$number"] = "/aktuelles/oberstufe/seite-$number/";
            $old["/aktuelles?seite=$number"] = "/aktuelles/seite-$number/";
            $old["/news/page:$number"] = "/aktuelles/seite-$number/";
        }
        $this->redirectOldAddresses($old);

        self::assertSame([301, '/aktuelles/seite-2/'], $this->leads('/aktuelles?seite=2'));
        self::assertSame([301, '/aktuelles/seite-3/'], $this->leads('/aktuelles/?seite=3'));
        self::assertSame([301, '/aktuelles/oberstufe/seite-2/'], $this->leads('/aktuelles/?seite=2&stufe=oberstufe'));
        self::assertSame([301, '/aktuelles/seite-2/'], $this->leads('/news/page:2'));
    }

    /** @return array{int, ?string} the status and the path a request is sent to */
    private function leads(string $path): array
    {
        $answer = $this->get($path);

        return [$answer['status'], isset($answer['headers']['location']) ? (string) preg_replace('~\Ahttps?://[^/]+~', '', $answer['headers']['location']) : null];
    }
}
