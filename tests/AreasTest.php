<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Seam 2: what the panel's lists and its start page need to know, as `GET pages` answers it: of a Page of an
 * Area, what its row shows, and everyone's drafts with whose they are.
 */
final class AreasTest extends TestCase
{
    use Editors;
    use FirstAdmin;
    use PanelClient;
    use SecondFactorLogin;
    use Webspace {
        setUp as private setUpWebspace;
        startServer as private startWebspace;
    }

    private const string BEN = 'ben@backstube-moewe.test';
    private const string NEWS = 'pg_01JFQ9NEVES000000000000000';
    private const string FEST = 'pg_01JFQ9FEST0000000000000000';
    private const string FOTO = 'md_01JFQB00000000000000000000';
    private const string PDF = 'md_01JFQD00000000000000000000';

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->createFirstAdmin(self::EMAIL, self::PASSWORD);
        $this->anna = $this->logIn();
    }

    private function startServer(): void
    {
        $schema = $this->release() . '/site/schema.php';
        file_put_contents($schema, str_replace('    ->templates(', <<<'PHP'
                ->templates(
                    Template::make('neuigkeit', 'Neuigkeit')->area('Neues', new: 'Neue Nachricht', icon: 'news')->under('aktuelles')->newestFirst('datum')->fields(
                        $titel(),
                        Date::make('datum', 'Datum')->required()->default('today'),
                        Date::make('bis', 'Zeigen bis'),
                        Select::make('stufe', 'Stufe')->multiple()->options(oben: 'Oberstufe', unten: 'Unterstufe'),
                        Link::make('merkblatt', 'Merkblatt'),
                        Image::make('foto', 'Foto'),
                    ),
                    Template::make('fest', 'Fest')->area('Feste', new: 'Neues Fest')->newestFirst('start')->fields(
                        $titel(),
                        Date::make('start', 'Beginn')->required()->withTime(optional: true),
                        Date::make('ende', 'Ende')->withTime(optional: true),
                    ),
                    Template::make('liste', 'Liste')->filteredBy('neuigkeit', 'stufe')->menuField('ohneMenue', hides: true)->cardField('karte')->fields($titel(), Toggle::make('ohneMenue', 'Nicht im Menü'), Toggle::make('karte', 'Karte zeigen')),
            PHP, (string) file_get_contents($schema)));
        foreach (['neuigkeit', 'fest', 'liste'] as $template) {
            file_put_contents($this->release() . "/site/templates/$template.php", '<h1><?= $page->title ?></h1>');
        }
        [$exitCode, $stdout] = $this->leporello(['build']);
        self::assertSame(0, $exitCode, $stdout);
        $this->page('aktuelles/backtag', self::NEWS, 'neuigkeit', ['title' => 'Backtag', 'datum' => '2027-01-20', 'bis' => '2027-03-01', 'stufe' => ['oben', 'unten'], 'merkblatt' => self::PDF, 'foto' => self::FOTO]);
        $this->page('hoffest', self::FEST, 'fest', ['title' => 'Hoffest', 'start' => '2027-05-08T14:00', 'ende' => '2027-05-09']);
        $this->startWebspace();
    }

    public function testTheSchemaTellsThePanelWhichPagesAreAnAreaAndWhichOfThoseTakePlaceOnTheirDate(): void
    {
        $templates = self::decode($this->api('GET', 'schema')['body'])['templates'];
        self::assertIsArray($templates);
        self::assertSame(
            [['label' => 'Neues', 'new' => 'Neue Nachricht', 'icon' => 'news'], ['label' => 'Feste', 'new' => 'Neues Fest', 'icon' => 'list', 'looksAhead' => true]],
            array_values(array_filter(array_map(static fn (mixed $template): mixed => is_array($template) ? $template['area'] ?? null : null, $templates))),
        );
    }

    public function testAPageOfAnAreaSaysWhatItsRowShows(): void
    {
        $news = $this->listed(self::NEWS);
        self::assertNotNull($news);
        self::assertSame(['chosen' => ['oben', 'unten'], 'thumbnail' => '/media/' . self::FOTO], [
            ...$news, 'thumbnail' => dirname(self::string($news['thumbnail'] ?? null)),
        ], 'The PDF before the photo is no picture, and until when a piece of news shows is no day it takes place on.');
        self::assertSame(['until' => '2027-05-09'], $this->listed(self::FEST));
        self::assertNull($this->listed(self::KURS), 'A Page of no Area.');

        $this->page('aktuelles/kurz', 'pg_01JFQ9KVRZ0000000000000000', 'neuigkeit', ['title' => 'Kurz notiert', 'datum' => '2027-01-21']);
        self::assertStringContainsString('"title":"Kurz notiert","date":"2027-01-21","entry":{},', $this->api('GET', 'pages')['body'], 'An object also when there is nothing to show.');
    }

    public function testAnEventSaysWhenItEndsWithItsTime(): void
    {
        $this->page('sprechtag', 'pg_01JFQ9SPRECHTAG00000000000', 'fest', ['title' => 'Sprechtag', 'start' => '2027-02-11T14:00', 'ende' => '2027-02-11T18:00']);

        self::assertSame(['until' => '2027-02-11T18:00'], $this->listed('pg_01JFQ9SPRECHTAG00000000000'));
    }

    public function testAPageSaysWhetherTheMenuAndTheOverviewHaveItWhereASwitchDecidesThat(): void
    {
        $this->page('drin', 'pg_01JFQ9DR1N0000000000000000', 'liste', ['title' => 'Drin']);
        $this->page('fehlt', 'pg_01JFQ9FEH1T000000000000000', 'liste', ['title' => 'Fehlt', 'ohneMenue' => true, 'karte' => true]);
        $inMenu = array_column($this->pages(), 'inMenu', 'id');
        $hasCard = array_column($this->pages(), 'hasCard', 'id');

        self::assertSame([true, false], [$inMenu['pg_01JFQ9DR1N0000000000000000'], $inMenu['pg_01JFQ9FEH1T000000000000000']]);
        self::assertSame([false, true], [$hasCard['pg_01JFQ9DR1N0000000000000000'], $hasCard['pg_01JFQ9FEH1T000000000000000']]);
        self::assertArrayNotHasKey(self::KURS, $inMenu + $hasCard, 'Its Template has no switch.');
    }

    public function testEveryoneSeesTheDraftsOfAllAndWhoseTheyAre(): void
    {
        $annas = $this->anna;
        $this->createEditor($annas, self::BEN, 'Roggen und Dinkel 42');
        $created = $this->api('POST', 'pages', ['template' => 'neuigkeit', 'path' => 'aktuelles/neuer-ofen', 'fields' => ['title' => 'Neuer Ofen']]);
        self::assertSame(201, $created['status'], $created['body']);
        $this->anna = $this->logInAs(self::BEN, 'Roggen und Dinkel 42');
        self::assertSame(200, $this->autosave(0, ['title' => 'Backkurs'])['status']);

        $own = ['record' => self::KURS, 'title' => 'Brotbackkurs', 'by' => 'ben@backstube-moewe.test', 'mine' => true, 'changes' => 1, 'days' => 0];
        $new = ['record' => self::string(self::decode($created['body'])['id'] ?? null), 'title' => 'Neuer Ofen', 'by' => 'anna@backstube-moewe.test', 'mine' => false, 'changes' => 3, 'days' => 0, 'created' => 'neuigkeit'];
        self::assertEqualsCanonicalizing([$own, $new], $this->drafts());
        self::assertNotContains($new['record'], array_column($this->pages(), 'id'), 'It is no Page yet that Ben could open.');

        self::assertSame(200, $this->autosave(1, [])['status']);
        self::assertSame([$new], $this->drafts());
        $this->anna = $annas;
        self::assertSame([['mine' => true] + $new], array_map(static fn (array $draft): array => ['mine' => $draft['mine']] + $draft, $this->drafts()));
    }

    /** @param array<string, mixed> $fields */
    private function page(string $path, string $id, string $template, array $fields): void
    {
        mkdir("$this->site/content/$path", recursive: true);
        file_put_contents("$this->site/content/$path/page.json", json_encode(['format' => 2, 'id' => $id, 'template' => $template, 'status' => 'listed', 'fields' => $fields], JSON_THROW_ON_ERROR));
    }

    /** @return list<array<mixed>> */
    private function pages(): array
    {
        return self::rows(self::decode($this->api('GET', 'pages')['body'])['pages'] ?? null);
    }

    /** @return list<array<mixed>> */
    private function drafts(): array
    {
        // What each would change and since when is TeamDraftsTest's.
        return array_map(static fn (array $draft): array => array_diff_key($draft, array_flip(['id', 'what', 'since', 'at', 'writing'])), self::rows(self::decode($this->api('GET', 'pages')['body'])['drafts'] ?? null));
    }

    /** @return ?array<mixed> what `GET pages` says of a Page as an entry of its Area */
    private function listed(string $id): ?array
    {
        $entry = array_column($this->pages(), null, 'id')[$id]['entry'] ?? null;
        self::assertTrue($entry === null || is_array($entry));

        return $entry;
    }

    /** @return list<array<mixed>> */
    private static function rows(mixed $rows): array
    {
        self::assertIsArray($rows);

        return array_values(array_filter($rows, is_array(...)));
    }

    private static function string(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }

    /** @return array{cookie: string, csrf: string} an editor has no second factor */
    private function logInAs(string $email, string $password): array
    {
        $login = $this->request('POST', '/panel/api/login', ['Content-Type' => 'application/json'], (string) json_encode(['email' => $email, 'password' => $password]));
        self::assertSame(200, $login['status'], $login['body']);

        return ['cookie' => explode(';', $login['headers']['set-cookie'])[0], 'csrf' => self::string(self::decode($login['body'])['csrf'] ?? null)];
    }
}
