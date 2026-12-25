<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Seam 2: the panel's JSON API reads Pages and the dump and keeps each editor's editing Change set. */
final class PanelApiTest extends TestCase
{
    use EditingTab;
    use SecondFactorLogin;
    use Editors;
    use FirstAdmin;
    use Webspace {
        setUp as private setUpWebspace;
    }

    private const string EMAIL = 'anna@backstube-moewe.test';
    private const string PASSWORD = 'Sauerteig seit 1987';
    private const string KURS = 'pg_01JFQ9BR0T0000000000000000';
    private const string BACKSTUBE = 'pg_01JFQ9ABSCHN1TTE0000000000';

    private string $accountId;

    /** @var array{cookie: string, csrf: string} */
    private array $anna;

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->accountId = $this->createFirstAdmin(self::EMAIL, self::PASSWORD);
        $this->anna = $this->logIn();
    }

    public function testAnEditorReadsAPageWithItsFields(): void
    {
        $response = $this->api('GET', 'pages/' . self::KURS);

        self::assertSame(200, $response['status'], $response['body']);
        self::assertSame('no-store', $response['headers']['cache-control']);
        $body = self::decode($response['body']);
        self::assertSame('termine/brotbackkurs', $body['path']);
        self::assertSame(self::decode($this->read('content/termine/brotbackkurs/page.json')), $body['page']);
        self::assertNull($body['changeSet'], 'Nothing is being edited yet.');
    }

    public function testAnEditorReadsTheSchemaDump(): void
    {
        self::assertSame(0, $this->leporello(['build'])[0]);

        $response = $this->api('GET', 'schema');

        self::assertSame(200, $response['status'], $response['body']);
        self::assertSame(self::decode($this->read('releases/test/build/schema.json')), self::decode($response['body']));
    }

    public function testAnEditorListsThePages(): void
    {
        $response = $this->api('GET', 'pages');

        self::assertSame(200, $response['status'], $response['body']);
        $pages = self::decode($response['body'])['pages'];
        self::assertIsArray($pages);
        self::assertContains(
            ['id' => self::KURS, 'path' => 'termine/brotbackkurs', 'template' => 'termin', 'status' => 'listed', 'title' => 'Brotbackkurs', 'sections' => [], 'urls' => ['de' => '/termine/brotbackkurs/'], 'translations' => ['en' => ['current' => 0, 'stale' => 0, 'missing' => 3]]],
            $pages,
        );
        self::assertCount(5, $pages);
        self::assertSame(['de' => '/'], array_column($pages, 'urls', 'path')['home'] ?? null, 'The start page is /, not /home/.');
    }

    public function testThePageListNamesTheSectionsALinkCanLeadTo(): void
    {
        $file = "$this->site/content/backstube/page.json";
        file_put_contents($file, str_replace('"type": "oeffnungszeiten",', '"type": "oeffnungszeiten", "hidden": true,', (string) file_get_contents($file)));

        $pages = self::decode($this->api('GET', 'pages')['body'])['pages'];

        self::assertIsArray($pages);
        // By type and by the first text a visitor reads in it, which tells two of one type apart. A hidden one is on no page.
        self::assertSame([
            ['id' => 'se_01JFQA0HER0000000000000000', 'type' => 'hero', 'text' => 'Brot vom Hafen'],
            ['id' => 'se_01JFQA0TXT0000000000000000', 'type' => 'text', 'text' => null],
        ], array_column($pages, 'sections', 'path')['backstube'] ?? null);
    }

    public function testAPageNoVisitorCanSeeHasNoAddress(): void
    {
        $file = "$this->site/content/kontakt/page.json";
        file_put_contents($file, str_replace('"status": "listed"', '"status": "draft"', (string) file_get_contents($file)));

        $pages = self::decode($this->api('GET', 'pages')['body'])['pages'];

        self::assertIsArray($pages);
        self::assertSame([], array_column($pages, 'urls', 'path')['kontakt'] ?? null);
        self::assertSame(404, $this->get('/kontakt/')['status']);
    }

    public function testAnAutosaveWritesTheEditorsEditingChangeSetWithRev(): void
    {
        $first = $this->autosave(self::KURS, 0, ['title' => 'Brotbackkurs am Hafen']);

        self::assertSame(200, $first['status'], $first['body']);
        $set = self::changeSet($first);
        self::assertSame(1, $set['rev']);
        self::assertSame(0, $set['baseSeq']);
        self::assertSame([['field' => 'title', 'before' => 'Brotbackkurs', 'after' => 'Brotbackkurs am Hafen']], $set['changes']);
        self::assertSame([], $set['moved']);
        $file = $this->pendingFile();
        self::assertSame('content/.changes/pending/' . self::string($set['id']) . '.json', $file);
        $onDisk = self::decode($this->read(self::string($file)));
        self::assertSame(['id', 'status', 'rev', 'baseSeq', 'format', 'author', 'createdAt', 'changes'], array_keys($onDisk));
        self::assertSame(['editing', 1, 0, 2, "user:$this->accountId"], [$onDisk['status'], $onDisk['rev'], $onDisk['baseSeq'], $onDisk['format'], $onDisk['author']]);
        self::assertSame([['page' => self::KURS, 'field' => 'title', 'before' => 'Brotbackkurs', 'after' => 'Brotbackkurs am Hafen']], $onDisk['changes']);
        self::assertStringContainsString('"title": "Brotbackkurs",', $this->read('content/termine/brotbackkurs/page.json'), 'An autosave never touches live Content.');

        $second = $this->autosave(self::KURS, 1, ['title' => 'Brotbackkurs im Hafen', 'plaetze' => 10]);

        self::assertSame(200, $second['status'], $second['body']);
        $set = self::changeSet($second);
        self::assertSame(2, $set['rev']);
        self::assertSame([
            ['field' => 'title', 'before' => 'Brotbackkurs', 'after' => 'Brotbackkurs im Hafen'],
            ['field' => 'plaetze', 'before' => 12, 'after' => 10],
        ], $set['changes'], 'A Field keeps the before it entered the set with.');
        self::assertSame($file, $this->pendingFile(), 'One editing Change set per editor and Page.');
    }

    public function testTheEditingChangeSetSurvivesAClosedTab(): void
    {
        $this->autosave(self::KURS, 0, ['title' => 'Brotbackkurs am Hafen']);

        $laptop = $this->logIn(from: '127.0.0.2');
        $set = self::changeSet($this->api('GET', 'pages/' . self::KURS, as: $laptop));

        self::assertSame(1, $set['rev']);
        self::assertSame([['field' => 'title', 'before' => 'Brotbackkurs', 'after' => 'Brotbackkurs am Hafen']], $set['changes']);
        self::assertSame(200, $this->autosave(self::KURS, 1, ['title' => 'Brotbackkurs am Deich'], as: $laptop)['status'], 'The laptop carries on where the phone stopped.');
    }

    public function testEachPageHasItsOwnEditingChangeSet(): void
    {
        $kurs = self::changeSet($this->autosave(self::KURS, 0, ['title' => 'Brotbackkurs am Hafen']));
        $home = self::changeSet($this->autosave('pg_01JFQ9H0ME0000000000000000', 0, ['title' => 'Backstube Möwe']));

        self::assertNotSame($kurs['id'], $home['id']);
        self::assertSame(1, $home['rev']);
    }

    public function testTwoEditorsOnOnePageGetSeparateEditingSets(): void
    {
        $benId = $this->createEditor($this->anna, 'ben@backstube-moewe.test', 'Roggen und Dinkel 42');
        $carlaId = $this->createEditor($this->anna, 'carla@backstube-moewe.test', 'Hefezopf am Sonntag');
        $ben = $this->logIn('127.0.0.2', 'ben@backstube-moewe.test', 'Roggen und Dinkel 42');
        $carla = $this->logIn('127.0.0.3', 'carla@backstube-moewe.test', 'Hefezopf am Sonntag');

        $bens = self::changeSet($this->autosave(self::KURS, 0, ['title' => 'Brotbackkurs am Hafen'], as: $ben));
        $carlas = self::changeSet($this->autosave(self::KURS, 0, ['raum' => 'Keller'], as: $carla));

        self::assertNotSame($bens['id'], $carlas['id']);
        self::assertSame(1, $carlas['rev'], "Ben's autosave did not move Carla's rev.");
        self::assertSame([['field' => 'title', 'before' => 'Brotbackkurs', 'after' => 'Brotbackkurs am Hafen']], self::changeSet($this->api('GET', 'pages/' . self::KURS, as: $ben))['changes']);
        self::assertSame([['field' => 'raum', 'before' => 'Backstube', 'after' => 'Keller']], self::changeSet($this->api('GET', 'pages/' . self::KURS, as: $carla))['changes']);
        self::assertNull(self::decode($this->api('GET', 'pages/' . self::KURS)['body'])['changeSet'], 'Anna sees neither.');
        $authors = array_map(static fn (string $file): mixed => self::decode((string) file_get_contents($file))['author'], glob("$this->site/content/.changes/pending/cs_*.json") ?: []);
        $expected = ["user:$benId", "user:$carlaId"];
        sort($authors);
        sort($expected);
        self::assertSame($expected, $authors, 'One set per editor, each named by its account.');

        self::assertSame(200, $this->api('POST', 'pages/' . self::KURS . '/change-set/publish', ['rev' => 1], as: $ben)['status']);
        $after = self::changeSet($this->api('GET', 'pages/' . self::KURS, as: $carla));
        self::assertSame($carlas['id'], $after['id'], "Ben's Publish left Carla's set hers.");
        self::assertSame([['field' => 'raum', 'before' => 'Backstube', 'after' => 'Keller']], $after['changes']);
    }

    /**
     * Anna opens the record, Ben publishes `$ben`, and only then Anna makes her first edit, on what her
     * tab still shows.
     *
     * @param list<array{0: string, 1: ?string, 2: mixed, 3?: string}> $ben each a field, its lang, its value after and the media file it is on
     * @param list<array{0: string, 1: ?string, 2: mixed, 3?: string}> $anna the same
     * @param list<string> $moved what conflicts, by field
     */
    #[DataProvider('editsOnAnOldTab')]
    public function testAnEditOnATabThatShowsAnOldValueConflictsInsteadOfReplacingAColleagues(string $record, array $ben, array $anna, array $moved): void
    {
        $this->createEditor($this->anna, 'ben@backstube-moewe.test', 'Roggen und Dinkel 42');
        $bens = $this->logIn('127.0.0.2', 'ben@backstube-moewe.test', 'Roggen und Dinkel 42');
        // The address is the one value that is no part of the file.
        $file = match (true) {
            str_starts_with($record, 'media/') => "$record/media.json",
            $ben[0][0] === '$path' => 'content/termine/backkurs/page.json',
            default => 'content/' . ($record === 'pages/' . self::KURS ? 'termine/brotbackkurs' : 'backstube') . '/page.json',
        };
        // What Anna's tab shows from here on.
        $edits = array_map(fn (array $edit): array => ['field' => $edit[0], 'after' => $edit[2]]
            + ($edit[1] === null ? [] : ['lang' => $edit[1]])
            + (isset($edit[3]) ? ['page' => $edit[3]] : [])
            + ['before' => $this->readAt($this->reads($this->anna['cookie'], $edit[3] ?? substr($record, strpos($record, '/') + 1)), ['field' => $edit[0], 'lang' => $edit[1]])], $anna);

        $on = isset($ben[0][3]) ? "media/{$ben[0][3]}" : $record;
        $saved = $this->api('PUT', "$on/change-set", ['rev' => 0, 'changes' => array_map(static fn (array $edit): array => ['field' => $edit[0], 'after' => $edit[2]] + ($edit[1] === null ? [] : ['lang' => $edit[1]]), $ben)], as: $bens);
        self::assertSame(200, $saved['status'], $saved['body']);
        self::assertSame(200, $this->api('POST', "$on/change-set/publish", ['rev' => 1], as: $bens)['status']);
        $live = $this->read($file);

        $first = $this->api('PUT', "$record/change-set", ['rev' => 0, 'changes' => $edits]);

        self::assertSame(200, $first['status'], $first['body']);
        $conflicts = self::changeSet($first)['moved'];
        self::assertIsArray($conflicts);
        self::assertSame($moved, array_column($conflicts, 'field'), 'Her first autosave already says so.');
        $refused = $this->api('POST', "$record/change-set/publish", ['rev' => 1]);
        self::assertSame([409, 'conflicted'], [$refused['status'], self::decode($refused['body'])['code'] ?? null], $refused['body']);
        self::assertSame($live, $this->read($file), "Ben's value stays until Anna decides.");

        // Once she saw both and keeps hers, it goes online.
        $resolved = $this->api('POST', "$record/change-set/resolve", ['rev' => 1, 'resolutions' => array_map(static fn (mixed $conflict): array => (array) $conflict + ['keep' => 'mine'], $conflicts)]);
        self::assertSame(200, $resolved['status'], $resolved['body']);
        self::assertSame([], self::changeSet($resolved)['moved']);
        $published = $this->api('POST', "$record/change-set/publish", ['rev' => 2]);
        self::assertSame(200, $published['status'], $published['body']);
    }

    /** @return iterable<string, array{string, list<array{0: string, 1: ?string, 2: mixed, 3?: string}>, list<array{0: string, 1: ?string, 2: mixed, 3?: string}>, list<string>}> */
    public static function editsOnAnOldTab(): iterable
    {
        [$kurs, $backstube, $photo] = ['pages/' . self::KURS, 'pages/' . self::BACKSTUBE, 'md_01JFQB00000000000000000000'];
        [$hero, $zeiten, $text] = ['se_01JFQA0HER0000000000000000', 'se_01JFQA0ZTS0000000000000000', 'se_01JFQA0TXT0000000000000000'];
        $section = static fn (string $id): array => ['id' => $id, 'type' => 'text', 'variant' => 'normal', 'tone' => 'hell', 'fields' => ['text' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Neu']]]]]]];
        $list = static fn (string $tage): array => [['id' => 'it_01JFQA0Z1T0000000000000000', 'fields' => ['tage' => $tage, 'zeit' => '7–18 Uhr']]];
        $bensTitle = [["inhalt/$hero/titel", null, 'Brot vom Deich']];

        yield 'a Field' => [$kurs, [['title', null, 'Brotbackkurs (ausgebucht)']], [['title', null, 'Brotbackkurs am Hafen']], ['title']];
        yield 'a Field inside a Section' => [$backstube, $bensTitle, [["inhalt/$hero/titel", null, 'Brot vom Watt']], ["inhalt/$hero/titel"]];
        yield 'a list item' => [$backstube, [["inhalt/$zeiten/zeiten", null, $list('Mo–Sa')]], [["inhalt/$zeiten/zeiten", null, $list('Di–Fr')]], ["inhalt/$zeiten/zeiten"]];
        yield 'a Translation' => [$kurs, [['title', 'en', ['value' => 'Bread class']]], [['title', 'en', ['value' => 'Baking class']]], ['title']];
        yield 'a hidden Section' => [$backstube, $bensTitle, [["inhalt/$hero", null, ['id' => $hero, 'type' => 'hero', 'variant' => 'geteilt', 'tone' => 'dunkel', 'hidden' => true, 'fields' => ['titel' => 'Brot vom Hafen', 'bild' => $photo]]]], ["inhalt/$hero"]];
        yield 'a deleted Section' => [$backstube, $bensTitle, [["inhalt/$hero", null, null]], ["inhalt/$hero"]];
        yield 'a moved Section' => [$backstube, [['inhalt/$order', null, [$text, $hero, $zeiten]]], [['inhalt/$order', null, [$zeiten, $hero, $text]]], ['inhalt/$order']];
        yield 'a Section added first while the colleague added one' => [
            $backstube,
            [['inhalt/se_01JFQBEN000000000000000000', null, $section('se_01JFQBEN000000000000000000')]],
            [['inhalt/se_01JFQANNA00000000000000000', null, $section('se_01JFQANNA00000000000000000')], ['inhalt/$order', null, ['se_01JFQANNA00000000000000000', $hero, $zeiten, $text]]],
            ['inhalt/$order'],
        ];
        yield 'the address' => [$kurs, [['$path', null, 'termine/backkurs']], [['$path', null, 'kontakt/brotbackkurs']], ['$path']];
        yield 'the English address' => [$kurs, [['$slug', 'en', ['value' => 'bread-class']]], [['$slug', 'en', ['value' => 'baking-class']]], ['$slug']];
        yield 'a deleted Page' => [$kurs, [['title', null, 'Brotbackkurs (ausgebucht)']], [['$page', null, null], ['$path', null, null]], ['$page']];
        yield 'a photo\'s description' => ["media/$photo", [['alt', null, 'Ein Roggenbrot']], [['alt', null, 'Ein Laib auf dem Holzbrett']], ['alt']];
        yield 'a photo\'s description, on the Page that shows it' => [$kurs, [['alt', null, 'Ein Roggenbrot', $photo]], [['raum', null, 'Keller'], ['alt', null, 'Ein Laib auf dem Holzbrett', $photo]], ['alt']];
        yield 'a deleted file' => ['media/md_01JFQD00000000000000000000', [['title', null, 'Preise 2027']], [['$media', null, null]], ['$media']];
    }

    public function testKeepingMyOrderKeepsTheSectionAColleagueAddedMeanwhile(): void
    {
        [$hero, $zeiten, $text] = ['se_01JFQA0HER0000000000000000', 'se_01JFQA0ZTS0000000000000000', 'se_01JFQA0TXT0000000000000000'];
        $neu = 'se_01JFQBEN000000000000000000';
        $route = 'pages/' . self::BACKSTUBE . '/change-set';
        $this->createEditor($this->anna, 'ben@backstube-moewe.test', 'Roggen und Dinkel 42');
        $ben = $this->logIn('127.0.0.2', 'ben@backstube-moewe.test', 'Roggen und Dinkel 42');
        self::assertSame(200, $this->autosave(self::BACKSTUBE, 0, ['inhalt/$order' => [$text, $hero, $zeiten]])['status']);
        $bens = $this->autosave(self::BACKSTUBE, 0, [
            "inhalt/$neu" => ['id' => $neu, 'type' => 'text', 'variant' => 'normal', 'tone' => 'hell', 'fields' => ['text' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Neu']]]]]]],
            'inhalt/$order' => [$zeiten, $neu, $hero, $text],
        ], as: $ben);
        self::assertSame(200, $bens['status'], $bens['body']);
        self::assertSame(200, $this->api('POST', "$route/publish", ['rev' => 1], as: $ben)['status']);

        $now = [$zeiten, $neu, $hero, $text];
        self::assertSame([['field' => 'inhalt/$order', 'now' => $now]], self::changeSet($this->api('GET', 'pages/' . self::BACKSTUBE))['moved']);
        $mine = $this->api('POST', "$route/resolve", ['rev' => 1, 'resolutions' => [['field' => 'inhalt/$order', 'keep' => 'mine', 'now' => $now]]]);
        self::assertSame(200, $mine['status'], $mine['body']);
        $published = $this->api('POST', "$route/publish", ['rev' => 2]);

        self::assertSame(200, $published['status'], $published['body']);
        $fields = self::decode($this->read('content/backstube/page.json'))['fields'];
        self::assertIsArray($fields);
        self::assertSame([$text, $hero, $zeiten, $neu], array_column((array) $fields['inhalt'], 'id'), "Anna's order, with Ben's Section after the one he put it after.");
    }

    public function testKeepingAPageAColleagueChangedDropsItsDeletionWhole(): void
    {
        $route = 'pages/' . self::KURS . '/change-set';
        $seen = $this->reads($this->anna['cookie'], self::KURS);
        $this->publishAsColleague(['title' => ['Brotbackkurs', 'Brotbackkurs (ausgebucht)']]);
        $deleting = $this->api('PUT', $route, ['rev' => 0, 'changes' => [
            ['field' => '$page', 'before' => $this->readAt($seen, ['field' => '$page']), 'after' => null],
            ['field' => '$path', 'before' => 'termine/brotbackkurs', 'after' => null],
        ]]);
        $moved = self::changeSet($deleting)['moved'];
        self::assertIsArray($moved);
        self::assertSame(['$page'], array_column($moved, 'field'));

        $kept = $this->api('POST', "$route/resolve", ['rev' => 1, 'resolutions' => array_map(static fn (mixed $move): array => (array) $move + ['keep' => 'theirs'], $moved)]);

        self::assertSame(200, $kept['status'], $kept['body']);
        self::assertNull(self::decode($kept['body'])['changeSet'], 'Nothing is left to publish.');
        self::assertNull($this->pendingFile());
    }

    public function testMovingAPageToWhereAColleagueMovedItAsksToo(): void
    {
        $route = 'pages/' . self::KURS . '/change-set';
        $move = ['field' => '$path', 'before' => 'termine/brotbackkurs', 'after' => 'termine/backkurs'];
        $this->createEditor($this->anna, 'ben@backstube-moewe.test', 'Roggen und Dinkel 42');
        $ben = $this->logIn('127.0.0.2', 'ben@backstube-moewe.test', 'Roggen und Dinkel 42');
        self::assertSame(200, $this->api('PUT', $route, ['rev' => 0, 'changes' => [$move]], as: $ben)['status']);
        self::assertSame(200, $this->api('POST', "$route/publish", ['rev' => 1], as: $ben)['status']);

        $saved = $this->api('PUT', $route, ['rev' => 0, 'changes' => [$move]]);

        self::assertSame(200, $saved['status'], $saved['body']);
        self::assertSame([['field' => '$path', 'now' => 'termine/backkurs']], self::changeSet($saved)['moved']);
        $resolved = $this->api('POST', "$route/resolve", ['rev' => 1, 'resolutions' => [['field' => '$path', 'keep' => 'mine', 'now' => 'termine/backkurs']]]);
        self::assertSame([200, null], [$resolved['status'], self::decode($resolved['body'])['changeSet']], 'It is there already.');
    }

    public function testAPanelThatNamesNoBeforeIsToldToReload(): void
    {
        $refused = $this->request('PUT', '/panel/api/pages/' . self::KURS . '/change-set', ['Cookie' => $this->anna['cookie'], 'X-Leporello-Csrf' => $this->anna['csrf'], 'Content-Type' => 'application/json'], '{"rev":0,"changes":[{"field":"title","after":"Brotbackkurs am Hafen"}]}');

        self::assertSame(400, $refused['status']);
        self::assertStringContainsString('Lade das Panel neu.', $refused['body']);
        self::assertNull($this->pendingFile());
    }

    public function testAnAutosaveWithAnOlderRevIsRefused(): void
    {
        $this->autosave(self::KURS, 0, ['title' => 'Brotbackkurs am Hafen']);
        $this->autosave(self::KURS, 1, ['title' => 'Brotbackkurs im Hafen']);
        $saved = $this->read(self::string($this->pendingFile()));

        $stale = $this->autosave(self::KURS, 1, ['title' => 'Brotbackkurs vom Handy']);
        $fresh = $this->autosave(self::KURS, 0, ['title' => 'Brotbackkurs aus einem neuen Tab']);

        foreach (['stale' => $stale, 'fresh' => $fresh] as $kind => $response) {
            self::assertSame(409, $response['status'], $kind);
            $set = self::changeSet($response);
            self::assertSame(2, $set['rev'], 'The refused tab gets what to reload.');
            self::assertSame([['field' => 'title', 'before' => 'Brotbackkurs', 'after' => 'Brotbackkurs im Hafen']], $set['changes']);
        }
        self::assertSame($saved, $this->read(self::string($this->pendingFile())), 'A refused autosave writes nothing.');
    }

    /** Every set counts its `rev` from 1, so a tab names the set too. */
    public function testATabFromBeforeAPublishNeverTouchesTheNextDraftAtTheSameRev(): void
    {
        $route = 'pages/' . self::KURS . '/change-set';
        $first = self::string(self::changeSet($this->autosave(self::KURS, 0, ['title' => 'Brotbackkurs am Hafen']))['id']);
        self::assertSame(200, $this->api('POST', "$route/publish", ['rev' => 1])['status']);
        $next = self::changeSet($this->autosave(self::KURS, 0, ['raum' => 'Keller']));
        self::assertSame(1, $next['rev']);
        $saved = $this->read(self::string($this->pendingFile()));
        $title = [['field' => 'title', 'after' => 'Aus dem alten Tab']];

        $old = [
            'autosave' => ['PUT', $route, ['changes' => $title]],
            'exit save' => ['PUT', $route, ['changes' => $title, 'inFlight' => [['field' => 'raum', 'after' => 'Keller']]]],
            'publish' => ['POST', "$route/publish", []],
            'schedule' => ['POST', "$route/schedule", ['start' => '2099-12-20T00:00', 'end' => null]],
            'resolve' => ['POST', "$route/resolve", ['resolutions' => []]],
        ];
        foreach ($old as $kind => [$method, $path, $body]) {
            $stale = $this->api($method, $path, ['changeSet' => $first, 'rev' => 1] + $body);
            self::assertSame([409, 'stale'], [$stale['status'], self::decode($stale['body'])['code'] ?? null], "$kind: {$stale['body']}");
            $nameless = $this->api($method, $path, ['changeSet' => null, 'rev' => 1] + $body);
            self::assertSame(400, $nameless['status'], "$kind: a rev without its set says too little.");
        }
        self::assertSame($saved, $this->read(self::string($this->pendingFile())));
        self::assertNull($this->logEntry(2));
    }

    public function testAFieldBackAtItsBeforeDropsOutAndAnEmptySetIsGone(): void
    {
        $this->autosave(self::KURS, 0, ['title' => 'Brotbackkurs am Hafen', 'plaetze' => 10]);

        $undone = $this->autosave(self::KURS, 1, ['title' => 'Brotbackkurs', 'plaetze' => 10]);

        self::assertSame([['field' => 'plaetze', 'before' => 12, 'after' => 10]], self::changeSet($undone)['changes']);

        $empty = $this->autosave(self::KURS, 2, ['plaetze' => 12]);

        self::assertSame(200, $empty['status'], $empty['body']);
        self::assertNull(self::decode($empty['body'])['changeSet']);
        self::assertNull($this->pendingFile());
        self::assertSame(200, $this->autosave(self::KURS, 0, ['plaetze' => 11])['status'], 'The next edit starts a new set.');
    }

    public function testALongArticleAutosaves(): void
    {
        $paragraph = ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => str_repeat('Sauerteig braucht Zeit. ', 40)]]];
        $article = ['type' => 'doc', 'content' => array_fill(0, 600, $paragraph)];
        self::assertGreaterThan(600_000, strlen((string) json_encode($article)));
        $text = 'inhalt/se_01JFQA0TXT0000000000000000/text';

        $saved = $this->autosave(self::BACKSTUBE, 0, [$text => $article]);
        self::assertSame(200, $saved['status'], substr($saved['body'], 0, 500));
        self::assertSame(200, $this->api('POST', 'pages/' . self::BACKSTUBE . '/change-set/publish', ['rev' => 1])['status']);

        $article['content'][] = $paragraph;
        $again = $this->autosave(self::BACKSTUBE, 0, [$text => $article]);
        self::assertSame(200, $again['status'], 'It goes out with the article it replaces: ' . substr($again['body'], 0, 500));
    }

    public function testAWriteThatBreaksTheSchemaIsRefusedWithEveryProblemAndItsPath(): void
    {
        $kurs = $this->autosave(self::KURS, 0, [
            'title' => str_repeat('Brot ', 15),
            'preis' => 'teuer',
            'kategorie' => 'workshop',
            'farbe' => 'rot',
        ]);
        $hero = 'inhalt/se_01JFQA0HER0000000000000000/titel';
        $backstube = $this->autosave(self::BACKSTUBE, 0, [$hero => null, 'inhalt/se_01JFQA0ZTS0000000000000000/$tone' => 'neon']);

        self::assertSame(422, $kurs['status'], $kurs['body']);
        self::assertEqualsCanonicalizing(['title', 'preis', 'kategorie', 'farbe'], self::problemFields($kurs), $kurs['body']);
        self::assertSame(422, $backstube['status'], $backstube['body']);
        self::assertEqualsCanonicalizing([$hero, 'inhalt/se_01JFQA0ZTS0000000000000000/$tone'], self::problemFields($backstube), $backstube['body']);
        foreach ([$kurs, $backstube] as $response) {
            foreach ((array) self::decode($response['body'])['problems'] as $problem) {
                self::assertIsArray($problem);
                self::assertIsString($problem['message']);
            }
        }
        self::assertNull($this->pendingFile(), 'Nothing is written.');
    }

    /** @return iterable<string, array{string}> */
    public static function badAddresses(): iterable
    {
        yield 'a path up' => ['pages/../../storage/setup.json'];
        yield 'an encoded path up' => ['pages/..%2F..%2Fstorage%2Fsetup.json'];
        yield 'an encoded slash after an ID' => ['pages/' . self::KURS . '%2F..'];
        yield 'an encoded dot' => ['pages/%2e%2e'];
        yield 'a lower-case ID' => ['pages/' . strtolower(self::KURS)];
        yield 'a slug for an ID' => ['pages/termine'];
        yield 'a null byte' => ['pages/' . self::KURS . '%00'];
        yield 'a backslash' => ['pages/..%5C..%5Cstorage'];
        yield 'an encoded path up outside pages' => ['..%2Fstorage%2Fsetup.json'];
    }

    #[DataProvider('badAddresses')]
    public function testAnIdOrSlugOutsideTheStrictPatternIsRefusedBeforeAnyFileAccess(string $address): void
    {
        // Without a session too: the address is refused before the session file is looked up.
        $anonymous = $this->get("/panel/api/$address");
        $signedIn = $this->api('GET', $address);
        $write = $this->api('PUT', "$address/change-set", ['rev' => 0, 'changes' => []]);

        foreach (['anonymous' => $anonymous, 'signed in' => $signedIn, 'write' => $write] as $kind => $response) {
            self::assertSame(400, $response['status'], "$kind: {$response['body']}");
            self::assertStringNotContainsString('setupSecret', $response['body']);
        }
        self::assertSame(401, $this->get('/panel/api/pages/' . self::KURS)['status'], 'A well-formed ID goes on to the session check.');
        self::assertSame(404, $this->api('GET', 'pages/pg_01JFQ9N0PE0000000000000000')['status']);
    }

    public function testAPanelEditingSetHoldsNoMediaChangesAndPendingMediaChangesDoNotTripTheEditor(): void
    {
        [$exitCode, $stdout] = $this->leporello(['media:import', __DIR__ . '/fixtures/media/foto.jpg']);
        self::assertSame(0, $exitCode, $stdout);
        $image = self::string(self::decode($stdout)['media']);
        $alt = static fn (string $id, string $status, string $author, array $extra = []): string => (string) json_encode([
            'id' => $id, 'status' => $status, 'format' => 2, 'author' => $author, ...$extra,
            'changes' => [['page' => $image, 'field' => 'alt', 'lang' => 'de', 'before' => null, 'after' => 'Ein Dinkelbrot']],
        ]);
        $pending = [
            // Anna's own, from the CLI or a later media panel, and one scheduled for Christmas.
            'cs_01JFQC0MED1A00000000000000' => $alt('cs_01JFQC0MED1A00000000000000', 'editing', "user:$this->accountId"),
            'cs_01JFQC0MED1A00000000000001' => $alt('cs_01JFQC0MED1A00000000000001', 'approved', 'user:ben', ['publishAt' => '2099-12-24T08:00:00Z']),
        ];
        foreach ($pending as $id => $json) {
            file_put_contents("$this->site/content/.changes/pending/$id.json", $json);
        }

        $page = $this->api('GET', 'pages/' . self::KURS);
        self::assertSame(200, $page['status'], $page['body']);
        self::assertNull(self::decode($page['body'])['changeSet'], 'A set on a media file is no editing set of the Page.');
        $saved = $this->autosave(self::KURS, 0, ['title' => 'Brotbackkurs am Hafen']);
        self::assertSame(200, $saved['status'], $saved['body']);
        self::assertSame(1, self::changeSet($saved)['rev']);

        foreach ([['GET', "pages/$image"], ['PUT', "pages/$image/change-set"], ['POST', "pages/$image/change-set/publish"]] as [$method, $path]) {
            $response = $this->api($method, $path, $method === 'GET' ? null : ['rev' => 0, 'changes' => [['field' => 'alt', 'after' => 'Brot']]]);
            self::assertSame(400, $response['status'], "$method $path: {$response['body']}");
            self::assertSame('Das ist keine Seiten-ID.', self::decode($response['body'])['error']);
        }

        $published = $this->api('POST', 'pages/' . self::KURS . '/change-set/publish', ['rev' => 1]);
        self::assertSame(200, $published['status'], $published['body']);
        self::assertSame([['page' => self::KURS, 'field' => 'title', 'before' => 'Brotbackkurs', 'after' => 'Brotbackkurs am Hafen']], $this->logEntry(2)['changes'] ?? null);
        foreach ($pending as $id => $json) {
            self::assertSame($json, $this->read("content/.changes/pending/$id.json"), 'The media Change sets wait untouched.');
        }
        $fields = self::decode($this->read("media/$image/media.json"))['fields'];
        self::assertIsArray($fields);
        self::assertNull($fields['alt']);
    }

    public function testCorsHeadersAppearOnlyForThePanelsOwnOrigin(): void
    {
        $own = 'https://backstube-moewe.test';

        $read = $this->api('GET', 'pages', headers: ['Origin' => $own]);
        $preflight = $this->request('OPTIONS', '/panel/api/pages/' . self::KURS . '/change-set', ['Origin' => $own, 'Access-Control-Request-Method' => 'PUT', 'Access-Control-Request-Headers' => 'content-type, x-leporello-csrf']);

        self::assertSame(200, $read['status']);
        self::assertSame($own, $read['headers']['access-control-allow-origin']);
        self::assertSame('true', $read['headers']['access-control-allow-credentials']);
        self::assertSame(204, $preflight['status']);
        self::assertSame($own, $preflight['headers']['access-control-allow-origin']);
        self::assertStringContainsString('PUT', $preflight['headers']['access-control-allow-methods']);
        self::assertStringContainsString('X-Leporello-Csrf', $preflight['headers']['access-control-allow-headers']);

        foreach (['https://evil.test', 'http://backstube-moewe.test', 'https://backstube-moewe.test.evil.test', 'https://backstube-moewe.test:8443', 'null', ''] as $origin) {
            $responses = [
                $this->api('GET', 'pages', headers: ['Origin' => $origin]),
                $this->request('OPTIONS', '/panel/api/pages', ['Origin' => $origin, 'Access-Control-Request-Method' => 'PUT']),
                $this->get('/panel/api/session', ['Origin' => $origin]),
            ];
            foreach ($responses as $response) {
                $cors = array_filter(array_keys($response['headers']), static fn (string $name) => str_starts_with($name, 'access-control-'));
                self::assertSame([], array_values($cors), "Origin: $origin");
            }
        }
    }

    public function testAfterAnotherPublishMovesTheHeadTheApiReportsWhichOfTheSetsFieldsChanged(): void
    {
        $this->autosave(self::KURS, 0, ['title' => 'Brotbackkurs am Hafen', 'plaetze' => 10]);

        $this->publishAsColleague(['title' => ['Brotbackkurs', 'Brotbackkurs (ausgebucht)'], 'raum' => ['Backstube', 'Laden']]);
        $set = self::changeSet($this->api('GET', 'pages/' . self::KURS));

        self::assertSame([0, 1], [$set['baseSeq'], $set['head']]);
        self::assertSame([['field' => 'title', 'now' => 'Brotbackkurs (ausgebucht)']], $set['moved'], 'Only the set\'s own Fields, and only those that changed.');
        self::assertSame(['field' => 'title', 'before' => 'Brotbackkurs', 'after' => 'Brotbackkurs am Hafen'], ((array) $set['changes'])[0], 'The before stays what the editor started from.');

        $publish = $this->api('POST', 'pages/' . self::KURS . '/change-set/publish', ['rev' => 1]);

        self::assertSame(409, $publish['status'], $publish['body']);
        self::assertSame('conflicted', self::decode($publish['body'])['result']);
        self::assertStringContainsString('"title": "Brotbackkurs (ausgebucht)",', $this->read('content/termine/brotbackkurs/page.json'), 'Nothing applies.');
        self::assertSame('conflicted', self::changeSet($this->api('GET', 'pages/' . self::KURS))['status'], 'The conflicted set is still the editor\'s to fix.');
        $kept = $this->autosave(self::KURS, 1, ['plaetze' => 10]);
        self::assertSame('editing', self::changeSet($kept)['status'], $kept['body']);
        self::assertSame(200, $this->api('POST', 'pages/' . self::KURS . '/change-set/publish', ['rev' => 2])['status']);
    }

    public function testPublishGoesThroughTheSamePublishAsTheCli(): void
    {
        $home = 'pg_01JFQ9H0ME0000000000000000';
        self::assertStringContainsString('Backstube Möwe – Brot &amp; Kuchen', $this->get('/')['body']);
        $this->autosave($home, 0, ['title' => 'Backstube Möwe am Hafen']);
        $this->autosave($home, 1, ['title' => 'Backstube Möwe im Hafen']);

        $stale = $this->api('POST', "pages/$home/change-set/publish", ['rev' => 1]);
        self::assertSame(409, $stale['status'], 'The editor publishes only the autosave they saw.');
        self::assertNull($this->logEntry(1));

        $publish = $this->api('POST', "pages/$home/change-set/publish", ['rev' => 2]);

        self::assertSame(200, $publish['status'], $publish['body']);
        self::assertSame(['live', 1], [self::decode($publish['body'])['result'], self::decode($publish['body'])['seq']]);
        self::assertStringContainsString('"title": "Backstube Möwe im Hafen"', $this->read('content/home/page.json'));
        $entry = $this->logEntry(1);
        self::assertIsArray($entry);
        self::assertSame("user:$this->accountId", $entry['author']);
        self::assertNull($this->pendingFile());
        self::assertNull(self::decode($this->api('GET', "pages/$home")['body'])['changeSet']);
        self::assertStringContainsString('Backstube Möwe im Hafen', $this->get('/')['body'], 'The live page changes at once.');
    }

    public function testAutosaveAndPublishNeedTheCsrfToken(): void
    {
        $headers = ['X-Leporello-Csrf' => 'falsch'];

        self::assertSame(403, $this->api('PUT', 'pages/' . self::KURS . '/change-set', ['rev' => 0, 'changes' => [['field' => 'title', 'after' => 'x']]], $headers)['status']);
        self::assertSame(403, $this->api('POST', 'pages/' . self::KURS . '/change-set/publish', ['rev' => 0], $headers)['status']);
        self::assertNull($this->pendingFile());
    }

    public function testReadingNeedsASession(): void
    {
        self::assertSame(401, $this->get('/panel/api/pages/' . self::KURS)['status']);
        self::assertSame(401, $this->get('/panel/api/schema')['status']);
    }

    /**
     * @param array<string, mixed> $after Field path => value after
     * @param ?array{cookie: string, csrf: string} $as
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function autosave(string $page, int $rev, array $after, ?array $as = null): array
    {
        $changes = array_map(static fn (string $field, mixed $value) => ['field' => $field, 'after' => $value], array_keys($after), $after);

        return $this->api('PUT', "pages/$page/change-set", ['rev' => $rev, 'changes' => $changes], as: $as);
    }

    public function testAFileOfAnotherKindInAnImageFieldIsRefusedInGerman(): void
    {
        $response = $this->autosave(self::KURS, 0, ['bild' => 'md_01JFQD00000000000000000000']);

        self::assertSame(422, $response['status'], $response['body']);
        self::assertSame([['field' => 'bild', 'code' => 'wrongKind', 'message' => 'Diese Art von Datei passt nicht in dieses Feld. Wähl eine andere aus der Mediathek oder lade eine hoch.']], self::decode($response['body'])['problems']);
    }

    public function testAConflictedSetGoesLiveOnlyOnceTheEditorSavesItAgain(): void
    {
        $this->autosave(self::KURS, 0, ['title' => 'Brotbackkurs am Hafen']);
        $this->publishAsColleague(['title' => ['Brotbackkurs', 'Brotbackkurs (ausgebucht)']]);
        self::assertSame(409, $this->api('POST', 'pages/' . self::KURS . '/change-set/publish', ['rev' => 1])['status']);
        $this->publishAsColleague(['title' => ['Brotbackkurs (ausgebucht)', 'Brotbackkurs']], 'cs_01JFQC011EGE00000000000001');

        $again = $this->api('POST', 'pages/' . self::KURS . '/change-set/publish', ['rev' => 1]);

        self::assertSame(409, $again['status'], 'Every before matches again, but a conflicted set never goes live: ' . $again['body']);
        self::assertSame('conflicted', self::changeSet($again)['status']);
        self::assertNull($this->logEntry(3));
        self::assertStringContainsString('"title": "Brotbackkurs",', $this->read('content/termine/brotbackkurs/page.json'));

        $saved = $this->autosave(self::KURS, 1, ['title' => 'Brotbackkurs am Hafen']);
        self::assertSame('editing', self::changeSet($saved)['status'], 'Saving it is the editor resolving it.');
        $publish = $this->api('POST', 'pages/' . self::KURS . '/change-set/publish', ['rev' => 2]);

        self::assertSame(200, $publish['status'], $publish['body']);
        self::assertStringContainsString('"title": "Brotbackkurs am Hafen",', $this->read('content/termine/brotbackkurs/page.json'));
    }

    public function testAnAutosaveThatOnlyReordersAnObjectsKeysChangesNothing(): void
    {
        $fields = self::decode($this->read('content/termine/brotbackkurs/page.json'))['fields'];
        self::assertIsArray($fields);
        $teaser = $fields['teaser'];

        $saved = $this->autosave(self::KURS, 0, ['teaser' => self::reversedKeys($teaser), 'plaetze' => 10]);

        self::assertSame(200, $saved['status'], $saved['body']);
        self::assertSame([['field' => 'plaetze', 'before' => 12, 'after' => 10]], self::changeSet($saved)['changes'], 'A Change set never holds a before equal to its after.');
    }

    public function testAnEditorTranslatesAFieldAndPublishStampsItsSource(): void
    {
        $english = ['value' => 'Bread baking by the harbour', 'source' => self::source('Brotbackkurs')];

        $saved = $this->api('PUT', 'pages/' . self::KURS . '/change-set', ['rev' => 0, 'changes' => [
            ['field' => 'title', 'after' => 'Brotbackkurs am Hafen'],
            ['field' => 'title', 'lang' => 'en', 'after' => $english],
        ]]);

        self::assertSame(200, $saved['status'], $saved['body']);
        self::assertSame([
            ['field' => 'title', 'before' => 'Brotbackkurs', 'after' => 'Brotbackkurs am Hafen'],
            ['field' => 'title', 'lang' => 'en', 'before' => null, 'after' => $english],
        ], self::changeSet($saved)['changes']);
        self::assertSame(200, $this->api('POST', 'pages/' . self::KURS . '/change-set/publish', ['rev' => 1])['status']);
        $live = ['value' => 'Bread baking by the harbour', 'source' => self::source('Brotbackkurs am Hafen')];
        self::assertSame(
            ['en' => ['title' => $live]],
            self::decode($this->read('content/termine/brotbackkurs/page.json'))['translations'],
            'The Translation is current with the German it went live with.',
        );

        $french = $this->api('PUT', 'pages/' . self::KURS . '/change-set', ['rev' => 0, 'changes' => [['field' => 'title', 'lang' => 'fr', 'after' => $english]]]);
        $broken = $this->api('PUT', 'pages/' . self::KURS . '/change-set', ['rev' => 0, 'changes' => [['field' => 'title', 'lang' => 'en', 'after' => ['value' => 'Bread', 'source' => 'kein-hash']]]]);
        $undone = $this->api('PUT', 'pages/' . self::KURS . '/change-set', ['rev' => 0, 'changes' => [['field' => 'title', 'lang' => 'en', 'after' => $live]]]);

        self::assertSame([422, ['fr']], [$french['status'], self::problemLangs($french)], $french['body']);
        self::assertSame([422, ['en']], [$broken['status'], self::problemLangs($broken)], $broken['body']);
        self::assertSame(200, $undone['status'], $undone['body']);
        self::assertNull(self::decode($undone['body'])['changeSet'], 'A Translation back at its before drops out.');
    }

    /** A decoded JSON value with every object's keys in reverse order. */
    private static function reversedKeys(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $value = array_map(self::reversedKeys(...), $value);

        return array_is_list($value) ? $value : array_reverse($value, true);
    }

    /** The source hash as the spec defines it, for the plain strings these tests hash. */
    private static function source(string $value): string
    {
        return substr(hash('sha256', (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)), 0, 16);
    }

    /**
     * A colleague's Change set on the Brotbackkurs, published from the CLI.
     *
     * @param array<string, array{mixed, mixed}> $changes Field => [before, after]
     */
    private function publishAsColleague(array $changes, string $id = 'cs_01JFQC011EGE00000000000000'): void
    {
        file_put_contents("$this->site/content/.changes/pending/$id.json", (string) json_encode([
            'id' => $id,
            'status' => 'approved',
            'format' => 2,
            'author' => 'user:ben',
            'changes' => array_map(static fn (string $field, array $values) => ['page' => self::KURS, 'field' => $field, 'before' => $values[0], 'after' => $values[1]], array_keys($changes), $changes),
        ]));
        [$exitCode, $stdout] = $this->leporello(['publish', $id]);
        self::assertSame(0, $exitCode, $stdout);
    }

    /** The one Change set file in `pending/`, from the Site's folder on, or null when there is none. */
    private function pendingFile(): ?string
    {
        $files = glob("$this->site/content/.changes/pending/cs_*.json") ?: [];
        self::assertLessThanOrEqual(1, count($files));

        return $files === [] ? null : substr($files[0], strlen("$this->site/"));
    }

    /**
     * The editing Change set a response carries, which must be there.
     *
     * @param array{status: int, headers: array<string, string>, body: string} $response
     * @return array<mixed>
     */
    private static function changeSet(array $response): array
    {
        $set = self::decode($response['body'])['changeSet'] ?? null;
        self::assertIsArray($set, $response['body']);

        return $set;
    }

    private static function string(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }

    /** @return ?array<mixed> */
    private function logEntry(int $seq): ?array
    {
        $file = sprintf('%s/content/.changes/log/%04d/%08d.json', $this->site, intdiv($seq, 1000), $seq);

        return is_file($file) ? self::decode((string) file_get_contents($file)) : null;
    }

    /**
     * @param array{status: int, headers: array<string, string>, body: string} $response
     * @return list<mixed>
     */
    private static function problemFields(array $response): array
    {
        $problems = self::decode($response['body'])['problems'];
        self::assertIsArray($problems);

        return array_map(static fn (mixed $problem) => is_array($problem) ? $problem['field'] : null, array_values($problems));
    }

    /**
     * @param array{status: int, headers: array<string, string>, body: string} $response
     * @return list<mixed>
     */
    private static function problemLangs(array $response): array
    {
        $problems = self::decode($response['body'])['problems'];
        self::assertIsArray($problems);

        return array_map(static fn (mixed $problem) => is_array($problem) ? $problem['lang'] ?? null : null, array_values($problems));
    }

    /** @return array{cookie: string, csrf: string} */
    private function logIn(string $from = '127.0.0.1', string $email = self::EMAIL, string $password = self::PASSWORD): array
    {
        $login = $this->finishLogin($this->request('POST', '/panel/api/login', ['Content-Type' => 'application/json'], (string) json_encode(['email' => $email, 'password' => $password]), $from), $email, $from);
        self::assertSame(200, $login['status'], $login['body']);
        if (preg_match('/\Aleporello_session=([^;]*)/', $login['headers']['set-cookie'], $match) !== 1) {
            self::fail('The login sets no session cookie.');
        }
        $csrf = self::decode($login['body'])['csrf'];
        self::assertIsString($csrf);

        return ['cookie' => 'leporello_session=' . $match[1], 'csrf' => $csrf];
    }

    /**
     * A request to the API as Anna, with her CSRF token on every write.
     *
     * @param array<string, string> $headers
     * @param ?array{cookie: string, csrf: string} $as
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function api(string $method, string $path, mixed $body = null, array $headers = [], ?array $as = null): array
    {
        $as ??= $this->anna;
        $headers = ['Cookie' => $as['cookie'], ...($method === 'GET' ? [] : ['X-Leporello-Csrf' => $as['csrf'], 'Content-Type' => 'application/json']), ...$headers];

        $body = $this->namingItsSet($as['cookie'], $path, $body);

        return $this->seeing($as['cookie'], $path, $this->request($method, "/panel/api/$path", $headers, $body === null ? '' : (string) json_encode($body, JSON_UNESCAPED_UNICODE)));
    }
}
