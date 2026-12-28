<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Seam 2: what a Template says about its Pages holds on a running Site: listed by a date, the newest first,
 * where they may lie, that there is one at most, and what a new one starts with. And without any of that,
 * folder names count as a person counts.
 */
final class PageRulesTest extends TestCase
{
    use EditingTab;
    use FirstAdmin;
    use McpCalls;
    use SecondFactorLogin;
    use Webspace {
        startServer as private startWebspace;
    }

    private const string AKTUELLES = 'pg_01JFQ9AKTVE000000000000000';

    /** Half past midnight in Berlin, where the fixture Site is, and the day before in UTC. */
    private const string NOW = '2027-03-01T23:30:00Z';

    private function startServer(): void
    {
        $schema = $this->release() . '/site/schema.php';
        file_put_contents($schema, str_replace('    ->templates(', <<<'PHP'
                ->templates(
                    Template::make('neuigkeit', 'Neuigkeit')->under('aktuelles')->newestFirst('datum')->fields(
                        $titel(),
                        Date::make('datum', 'Datum')->required()->default('today'),
                        Toggle::make('oben', 'Oben halten')->default(true),
                        \Leporello\Schema\Pages::make('ziele', 'Ziele')->of('seite')->default(['pg_01JFQ9AKTVE000000000000000']),
                    ),
                    Template::make('impressum', 'Impressum')->once()->fields($titel()),
            PHP, (string) file_get_contents($schema)));
        file_put_contents($this->release() . '/site/templates/neuigkeit.php', '<h1><?= $page->title ?></h1>');
        file_put_contents($this->release() . '/site/templates/impressum.php', '<h1><?= $page->title ?></h1>');
        file_put_contents($this->release() . '/site/templates/seite.php', '<?php foreach ($pages->of(\Site\NeuigkeitPage::class) as $neu): ?><li><?= $neu->title ?></li><?php endforeach ?>');
        [$exitCode, $stdout] = $this->leporello(['build']);
        self::assertSame(0, $exitCode, $stdout);
        $this->page('aktuelles', self::AKTUELLES, 'seite', ['title' => 'Aktuelles']);
        $this->startWebspace();
        $this->restartServer(['LEPORELLO_TEST_NOW' => self::NOW]);
        $this->connectAssistant('anna@backstube-moewe.test', 'Sauerteig seit 1987');
    }

    public function testFolderNamesCountAsAPersonCountsAndAnOrderOnlyWritesWhatTheyDoNotSay(): void
    {
        $ids = [];
        foreach (['jahrgang-10', 'jahrgang-5', 'jahrgang-05b', 'jahrgang', 'jahrgang-9'] as $i => $folder) {
            $this->page("aktuelles/$folder", $ids[$folder] = "pg_01JFQ9JAHRG00000000000000$i", 'seite', ['title' => $folder]);
        }
        $order = ['jahrgang', 'jahrgang-5', 'jahrgang-05b', 'jahrgang-9', 'jahrgang-10'];

        self::assertSame($order, $this->folder('aktuelles'));
        $answer = $this->api('POST', 'pages/order', ['under' => 'aktuelles', 'pages' => array_map(static fn (string $folder): string => $ids[$folder], ['jahrgang-5', 'jahrgang', 'jahrgang-05b', 'jahrgang-9', 'jahrgang-10'])]);
        self::assertSame(200, $answer['status'], $answer['body']);
        self::assertSame([[$ids['jahrgang-5'], 1]], array_map(static fn (mixed $change): array => [self::array($change)['page'], self::array($change)['after']], self::array(self::decode($this->read('content/.changes/log/0000/00000001.json'))['changes'])));
    }

    public function testDatedPagesStandTheNewestFirstEverywhereBehindTheOthers(): void
    {
        $this->news('fest', 1, '2027-02-10');
        $this->news('alt', 2, '2026-12-24', sort: 1);
        $this->news('neu', 3, '2027-02-20');
        $this->news('leer', 4, null);
        $this->page('aktuelles/zeitung', 'pg_01JFQ9ZE1TVNG0000000000000', 'seite', ['title' => 'Zeitung']);
        $order = ['zeitung', 'neu', 'fest', 'alt', 'leer'];

        self::assertSame($order, $this->folder('aktuelles'));
        self::assertSame(['neu', 'fest', 'alt', 'leer'], $this->listed('/aktuelles/'));
        self::assertSame($order, $this->under(array_column(self::array($this->tool('get_site', new \stdClass())['pages']), 'path')));
        preg_match_all('~<loc>https://[^/]+/(aktuelles/[^/]+)/</loc>~', $this->get('/sitemap.xml')['body'], $found);
        self::assertSame($order, $this->under($found[1]));
        $dates = array_column(self::array(self::decode($this->api('GET', 'pages')['body'])['pages']), 'date', 'path');
        self::assertSame(['aktuelles/neu' => '2027-02-20', 'aktuelles/fest' => '2027-02-10', 'aktuelles/alt' => '2026-12-24', 'aktuelles/leer' => null], $dates, 'Only a Page its Template lists by a date has one.');

        // A new date moves it, on the cached list too.
        $this->publish('pg_01JFQ9NE000000000000000002', ['datum' => '2027-03-01']);
        self::assertSame(['alt', 'neu', 'fest', 'leer'], $this->listed('/aktuelles/'));
    }

    public function testAListOfNewsGoesByItsDateAcrossFolders(): void
    {
        $this->news('alt', 1, '2026-12-24');
        $this->news('neu', 2, '2027-02-20');
        $this->page('termine/fest', 'pg_01JFQ9NE000000000000000003', 'neuigkeit', ['title' => 'fest', 'datum' => '2027-02-27', 'oben' => null]);
        $this->page('termine/markt', 'pg_01JFQ9NE000000000000000004', 'neuigkeit', ['title' => 'markt', 'datum' => '2027-01-10', 'oben' => null]);

        self::assertSame(['fest', 'neu', 'markt', 'alt'], $this->listed('/aktuelles/'));
        self::assertSame(['neu', 'alt'], $this->folder('aktuelles'), 'A folder still holds its own.');
    }

    public function testNobodyGivesADatedPageAPlace(): void
    {
        $this->news('fest', 1, '2027-02-10');
        $this->page('aktuelles/zeitung', 'pg_01JFQ9ZE1TVNG0000000000000', 'seite', ['title' => 'Zeitung']);
        $this->page('aktuelles/archiv', 'pg_01JFQ9ARCH1V00000000000000', 'seite', ['title' => 'Archiv']);

        $all = $this->api('POST', 'pages/order', ['under' => 'aktuelles', 'pages' => ['pg_01JFQ9NE000000000000000001', 'pg_01JFQ9ZE1TVNG0000000000000', 'pg_01JFQ9ARCH1V00000000000000']]);
        self::assertSame([409, ['pg_01JFQ9ARCH1V00000000000000', 'pg_01JFQ9ZE1TVNG0000000000000']], [$all['status'], self::decode($all['body'])['pages']]);

        $others = $this->api('POST', 'pages/order', ['under' => 'aktuelles', 'pages' => ['pg_01JFQ9ZE1TVNG0000000000000', 'pg_01JFQ9ARCH1V00000000000000']]);
        self::assertSame(200, $others['status'], $others['body']);
        self::assertSame(['zeitung', 'archiv', 'fest'], $this->folder('aktuelles'));
    }

    public function testANewPageStartsWithTheDefaultsAndTodayIsTheSitesDay(): void
    {
        $created = $this->create('neuigkeit', 'aktuelles/hoffest', ['title' => 'Hoffest']);
        self::assertSame(201, $created['status'], $created['body']);
        self::assertSame(['title' => 'Hoffest', 'datum' => '2027-03-02', 'oben' => true, 'ziele' => [self::AKTUELLES]], $this->fieldsOf($created));

        $given = $this->create('neuigkeit', 'aktuelles/ostern', ['title' => 'Ostern', 'datum' => '2027-03-28', 'oben' => false, 'ziele' => null]);
        self::assertSame(['title' => 'Ostern', 'datum' => '2027-03-28', 'oben' => false, 'ziele' => null], $this->fieldsOf($given));

        $proposed = $this->tool('propose_change', ['note' => 'Markt', 'changes' => [['op' => 'create_page', 'template' => 'neuigkeit', 'path' => 'aktuelles/markt', 'fields' => ['title' => 'Markt']]]]);
        $set = self::decode($this->read('content/.changes/pending/' . self::str($proposed['id']) . '.json'));
        self::assertSame(['title' => 'Markt', 'datum' => '2027-03-02', 'oben' => true, 'ziele' => [self::AKTUELLES]], self::array(self::array(self::array(self::array($set['changes'])[0])['after']))['fields']);
    }

    public function testAPageLiesOnlyWhereItsTemplateLetsIt(): void
    {
        $wrong = 'Seiten mit dieser Vorlage liegen woanders. Wähl bitte eine andere Stelle.';
        foreach (['neu', 'termine/neu', 'aktuelles/neu/neu'] as $path) {
            $path === 'aktuelles/neu/neu' && $this->news('neu', 1, '2027-02-10');
            self::assertSame([422, '$path', $wrong], $this->refusal($this->create('neuigkeit', $path, ['title' => 'Neu'])), $path);
        }
        $page = 'pg_01JFQ9NE000000000000000001';
        self::assertSame([422, '$path', $wrong], $this->refusal($this->save($page, ['$path' => 'termine/neu'])));
        self::assertSame(200, $this->save($page, ['$path' => 'aktuelles/neues'])['status'], 'A new address in its folder is fine.');
        self::assertStringContainsString('is no place for the Template neuigkeit, whose Pages lie right under aktuelles', $this->toolError('propose_change', ['note' => 'Markt', 'changes' => [['op' => 'create_page', 'template' => 'neuigkeit', 'path' => 'termine/markt', 'fields' => ['title' => 'Markt']]]]));

        // A client who moves the folder is not left without a place for news.
        $this->publish(self::AKTUELLES, ['$path' => 'news']);
        self::assertSame(201, $this->create('neuigkeit', 'news/markt', ['title' => 'Markt'])['status']);
    }

    public function testAFolderWithoutAPageOfItsOwnIsAPlaceToo(): void
    {
        $schema = $this->release() . '/site/schema.php';
        file_put_contents($schema, str_replace("->under('aktuelles')", "->under('aktuelles', 'presse')", (string) file_get_contents($schema)));
        $this->page('presse/anfang', 'pg_01JFQ9ANFANG00000000000000', 'neuigkeit', ['title' => 'Anfang', 'datum' => '2027-01-01', 'oben' => null]);
        self::assertSame(201, $this->create('neuigkeit', 'presse/markt', ['title' => 'Markt'])['status']);

        rename("$this->site/content/aktuelles", "$this->site/content/news");
        self::assertSame([422, '$path', 'Seiten mit dieser Vorlage liegen woanders. Wähl bitte eine andere Stelle.'], $this->refusal($this->create('neuigkeit', 'markt', ['title' => 'Markt'])), 'With that folder alone the rule holds.');
    }

    public function testATemplateASiteHasOnceTakesNoSecondPage(): void
    {
        $first = $this->create('impressum', 'impressum', ['title' => 'Impressum']);
        self::assertSame(201, $first['status'], $first['body']);
        $this->page('rechtliches', 'pg_01JFQ9RECHT000000000000000', 'impressum', ['title' => 'Rechtliches']);

        $message = 'Von dieser Vorlage hat die Website höchstens eine Seite, und die gibt es schon.';
        self::assertSame([422, '$page', $message], $this->refusal($this->create('impressum', 'impressum-2', ['title' => 'Impressum'])));
        $id = self::str(self::decode($first['body'])['id']);
        self::assertSame([422, '$page', $message], $this->refusal($this->api('POST', "pages/$id/change-set/publish", ['rev' => 1])), 'Nor does a draft from before the other one.');
    }

    public function testAFolderWithoutAPageHoldsNewPagesToo(): void
    {
        $this->page('publikationen/brotbuch', 'pg_01JFQ9BR0TBVCH000000000000', 'seite', ['title' => 'Brotbuch']);

        self::assertSame(200, $this->save('pg_01JFQ9BR0TBVCH000000000000', ['$path' => 'publikationen/das-brotbuch'])['status']);
        self::assertSame(201, $this->create('seite', 'publikationen/kuchenbuch', ['title' => 'Kuchenbuch'])['status']);
        self::assertSame('Die Seite darüber gibt es nicht.', $this->refusal($this->create('seite', 'publi/kuchenbuch', ['title' => 'Kuchenbuch']))[2]);
    }

    /** @param array<string, mixed> $fields */
    private function page(string $path, string $id, string $template, array $fields, ?int $sort = null): void
    {
        mkdir("$this->site/content/$path", 0777, true);
        file_put_contents("$this->site/content/$path/page.json", json_encode(['format' => 2, 'id' => $id, 'template' => $template, 'status' => 'listed', ...($sort === null ? [] : ['sort' => $sort]), 'fields' => $fields], JSON_THROW_ON_ERROR));
    }

    private function news(string $slug, int $number, ?string $date, ?int $sort = null): void
    {
        $this->page("aktuelles/$slug", "pg_01JFQ9NE00000000000000000$number", 'neuigkeit', ['title' => $slug, 'datum' => $date, 'oben' => null], $sort);
    }

    /**
     * @param array<string, mixed> $fields
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function create(string $template, string $path, array $fields): array
    {
        return $this->api('POST', 'pages', ['template' => $template, 'path' => $path, 'fields' => $fields]);
    }

    /**
     * @param array<string, mixed> $after
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function save(string $page, array $after): array
    {
        return $this->api('PUT', "pages/$page/change-set", ['rev' => 0, 'changes' => array_map(static fn (string $field, mixed $value): array => ['field' => $field, 'after' => $value], array_keys($after), $after)]);
    }

    /** @param array<string, mixed> $after */
    private function publish(string $page, array $after): void
    {
        $saved = $this->save($page, $after);
        self::assertSame(200, $saved['status'], $saved['body']);
        $answer = $this->api('POST', "pages/$page/change-set/publish", ['rev' => 1]);
        self::assertSame(200, $answer['status'], $answer['body']);
    }

    /**
     * @param array{status: int, headers: array<string, string>, body: string} $created
     * @return array<mixed> each Field as the new Page's draft holds it
     */
    private function fieldsOf(array $created): array
    {
        return self::array(self::array(self::decode($this->api('GET', 'pages/' . self::str(self::decode($created['body'])['id']))['body'])['page'])['fields']);
    }

    /**
     * @param array{status: int, headers: array<string, string>, body: string} $answer
     * @return array{int, mixed, mixed} the status, and where the one problem is and what it says
     */
    private function refusal(array $answer): array
    {
        $problems = self::array(self::decode($answer['body'])['problems'] ?? null);
        self::assertCount(1, $problems, $answer['body']);

        return [$answer['status'], self::array($problems[0])['field'], self::array($problems[0])['message']];
    }

    /** @return list<string> the folder names in $folder, as the panel lists its Pages */
    private function folder(string $folder): array
    {
        return $this->under(array_column(self::array(self::decode($this->api('GET', 'pages')['body'])['pages']), 'path'), $folder);
    }

    /**
     * @param array<mixed> $paths
     * @return list<string>
     */
    private function under(array $paths, string $folder = 'aktuelles'): array
    {
        $names = [];
        foreach ($paths as $path) {
            if (is_string($path) && dirname($path) === $folder) {
                $names[] = basename($path);
            }
        }

        return $names;
    }

    /** @return list<string> the titles `$pages->of()` lists on $path */
    private function listed(string $path): array
    {
        $response = $this->get($path);
        self::assertSame(200, $response['status'], $this->serverLog());
        preg_match_all('~<li>([^<]*)</li>~', $response['body'], $found);

        return $found[1];
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function api(string $method, string $path, mixed $body = null): array
    {
        $headers = ['Cookie' => $this->owner['cookie'], 'X-Leporello-Csrf' => $this->owner['csrf'], 'Content-Type' => 'application/json'];
        $body = $this->namingItsSet($this->owner['cookie'], $path, $body);

        return $this->seeing($this->owner['cookie'], $path, $this->request($method, "/panel/api/$path", $headers, $body === null ? '' : (string) json_encode($body, JSON_UNESCAPED_UNICODE)));
    }

    /** @return array<mixed> */
    private static function array(mixed $value): array
    {
        self::assertIsArray($value);

        return $value;
    }
}
