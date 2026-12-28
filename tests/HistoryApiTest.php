<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/** Seam 2: the panel asks who changed what last, across the Site, and gets the Change log in a person's words. */
final class HistoryApiTest extends TestCase
{
    use Editors;
    use FirstAdmin;
    use PanelClient;
    use PublishedSets;
    use SecondFactorLogin;
    use TestImages;
    use Webspace {
        setUp as private setUpWebspace;
    }

    private const string BACKSTUBE = 'pg_01JFQ9ABSCHN1TTE0000000000';
    private const string KONTAKT = 'pg_01JFQ9K0NTAKT0000000000000';
    private const string TERMINE = 'pg_01JFQ9TERM0000000000000000';
    private const string HERO = 'se_01JFQA0HER0000000000000000';

    private string $annaId;

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->annaId = $this->createFirstAdmin(self::EMAIL, self::PASSWORD);
        $this->anna = $this->logIn();
    }

    public function testTheLastChangesSayWhoChangedWhatAndWhenTheNewestFirst(): void
    {
        $benId = $this->createEditor($this->anna, 'ben.otto@backstube-moewe.test', 'Roggen und Dinkel 42');
        self::assertSame(200, $this->api('PUT', 'account/name', ['name' => 'Anna Möwe'])['status']);
        $this->publishAsAnna(['title' => 'Brotbackkurs am Hafen', 'raum' => 'Keller']);
        $this->publishSet("user:$benId", [[self::KONTAKT, 'title', 'Kontakt', 'Kontakt und Anfahrt']]);

        $history = $this->history();

        self::assertSame([
            ['record' => self::KONTAKT, 'kind' => 'page', 'title' => 'Kontakt und Anfahrt', 'who' => ['id' => $benId, 'name' => 'ben.otto'], 'what' => 'Titel geändert'],
            ['record' => self::KURS, 'kind' => 'page', 'title' => 'Brotbackkurs am Hafen', 'who' => ['id' => $this->annaId, 'name' => 'Anna Möwe'], 'what' => 'Titel und Raum geändert'],
        ], array_map(static fn (array $entry): array => array_diff_key($entry, ['at' => true]), $history));
        self::assertSame($this->logEntry(1)['appliedAt'] ?? null, $history[1]['at']);
    }

    public function testWhatChangedIsSaidInTheWordsOfThePanel(): void
    {
        $section = ['id' => 'se_01JFQANEW00000000000000000', 'type' => 'hero', 'variant' => 'schlicht', 'tone' => 'hell', 'fields' => ['titel' => 'Neu', 'bild' => null]];
        $order = [self::HERO, 'se_01JFQA0ZTS0000000000000000', 'se_01JFQA0TXT0000000000000000'];
        $page = self::decode($this->read('content/backstube/page.json'));
        self::assertIsArray($page['fields']);
        self::assertIsArray($page['fields']['inhalt']);
        self::assertSame($order, array_column($page['fields']['inhalt'], 'id'), 'The fixture this test reads.');

        $this->publishSet('user:x', [[self::BACKSTUBE, 'inhalt/' . self::HERO . '/titel', 'Brot vom Hafen', 'Brot vom Deich']]);
        $this->publishSet('user:x', [[self::BACKSTUBE, "inhalt/{$section['id']}", null, $section]]);
        $this->publishSet('user:x', [[self::BACKSTUBE, "inhalt/{$section['id']}", $section, null]]);
        $this->publishSet('user:x', [[self::BACKSTUBE, 'inhalt/$order', $order, array_reverse($order)]]);
        $this->publishSet('user:x', [[self::BACKSTUBE, '$status', 'listed', 'draft']]);
        $this->publishSet('user:x', [[self::KONTAKT, '$path', 'kontakt', 'anfahrt']]);
        $this->publishSet('user:x', [[self::KURS, 'title', 'Brotbackkurs', 'A'], [self::KURS, 'raum', 'Backstube', 'B'], [self::KURS, 'plaetze', 12, 3], [self::KURS, 'untertitel', $this->live('untertitel'), 'C'], [self::KURS, 'ausgebucht', $this->live('ausgebucht'), $this->live('ausgebucht') !== true]]);

        self::assertSame([
            'Titel, Raum, Plätze und 2 weitere geändert',
            'Adresse geändert',
            'von der Website genommen',
            'Abschnitte umsortiert',
            'Abschnitt „Titelbild“ entfernt',
            'Abschnitt „Titelbild“ hinzugefügt',
            'Überschrift in „Titelbild“ geändert',
        ], array_column($this->history(), 'what'));
    }

    public function testAnEntryOfAListIsCalledByTheSchemasWord(): void
    {
        $file = $this->release() . '/site/schema.php';
        $schema = (string) file_get_contents($file);
        self::assertStringContainsString("Items::make('zeiten', 'Zeiten')->", $schema);
        file_put_contents($file, str_replace("Items::make('zeiten', 'Zeiten')->", "Items::make('zeiten', 'Zeiten')->entry('Zeit')->", $schema));
        $times = 'inhalt/se_01JFQA0ZTS0000000000000000/zeiten';
        $page = self::decode($this->read('content/backstube/page.json'));
        self::assertIsArray($page['fields']);
        self::assertIsArray($page['fields']['inhalt']);
        self::assertIsArray($page['fields']['inhalt'][1]);
        self::assertIsArray($page['fields']['inhalt'][1]['fields']);
        $before = $page['fields']['inhalt'][1]['fields']['zeiten'];
        self::assertIsArray($before);
        $more = array_map(static fn (int $i): array => ['id' => "it_01JFQANEW0000000000000000$i", 'fields' => ['tage' => 'Sa', 'zeit' => null]], [1, 2, 3]);

        $this->publishSet('user:x', [[self::BACKSTUBE, $times, $before, [...$before, $more[0]]]]);
        $this->publishSet('user:x', [[self::BACKSTUBE, $times, [...$before, $more[0]], [...$before, ...$more]]]);

        self::assertSame(['2 Einträge in „Zeiten“ hinzugefügt', '1 Zeit in „Zeiten“ hinzugefügt'], array_column($this->history(), 'what'));
    }

    public function testADeletedPageKeepsItsTitleAndSaysThatItIsGone(): void
    {
        $page = $this->pageAsJson(self::KURS_FILE);
        $this->publishSet('user:x', [[self::KURS, '$page', $page, null], [self::KURS, '$path', 'termine/brotbackkurs', null]], 'cs_01JFQDE1ETE000000000000000');

        self::assertSame(['Brotbackkurs', 'gelöscht', true], [$this->history()[0]['title'], $this->history()[0]['what'], $this->history()[0]['deleted'] ?? null]);

        self::assertSame(200, $this->api('POST', 'pages/' . self::KURS . '/revert', ['id' => 'cs_01JFQDE1ETE000000000000000'])['status']);

        self::assertSame(['zurückgeholt', 'gelöscht'], array_column($this->history(), 'what'));
        self::assertArrayNotHasKey('deleted', $this->history()[0]);
    }

    public function testAnOrderOfPagesIsOneEntryAboutTheirFolder(): void
    {
        self::assertSame(200, $this->api('POST', 'pages/order', ['under' => null, 'pages' => [self::TERMINE, self::KONTAKT, self::BACKSTUBE]])['status']);

        $history = $this->history();

        self::assertCount(1, $history);
        self::assertSame([null, 'several', 'Seiten', 'umsortiert'], [$history[0]['record'], $history[0]['kind'], $history[0]['title'], $history[0]['what']]);
    }

    public function testAPageThatAdoptTookIntoTheLogWholeIsNobodysNewsAndAHandEditOfAFieldIsOne(): void
    {
        $id = 'pg_01JFQ9ANFAHRT0000000000000';
        $this->publishSet('user:x', [
            [$id, '$page', null, ['format' => 2, 'id' => $id, 'template' => 'seite', 'status' => 'listed', 'fields' => ['title' => 'Anfahrt']]],
            [$id, '$path', null, 'anfahrt'],
        ]);
        $this->publishAsAnna(['raum' => 'Keller']);
        $before = array_column($this->history(), 'what');

        $this->editByHand('content/anfahrt/page.json', 'Anfahrt', 'So kommst du her');
        $this->editByHand(self::KURS_FILE, 'Keller', 'Dachboden');

        self::assertSame(['Raum geändert', ...$before], array_column($this->history(), 'what'), 'The log knows the Kurs Field by Field, so what changed there has a name.');
    }

    /** Someone changes a file on the server and records it, as an agent does. */
    private function editByHand(string $file, string $from, string $to): void
    {
        file_put_contents("$this->site/$file", str_replace("\"$from\"", "\"$to\"", (string) file_get_contents("$this->site/$file"), $count));
        self::assertSame(1, $count);
        self::assertSame(0, $this->leporello(['adopt'])[0]);
    }

    public function testAnImportAndTheRecordOfARedactionAreNobodysChange(): void
    {
        self::assertSame(0, $this->leporello(['adopt', '--all'])[0]);
        $this->publishAsAnna(['raum' => 'Geheimer Raum']);
        $this->publishSet('user:x', [[self::KURS, 'raum', 'Geheimer Raum', 'Keller']]);
        [$exitCode, $stdout] = $this->leporello(['redact', self::KURS, 'raum', 'Anfrage vom 3. Mai']);
        self::assertSame(0, $exitCode, $stdout);

        $answer = $this->api('GET', 'history');

        self::assertSame(['Raum geändert'], array_column($this->history(), 'what'), 'The change to the erased value left nothing that anyone could read.');
        self::assertStringNotContainsString('Geheimer Raum', $answer['body']);
        self::assertStringNotContainsString('Anfrage', $answer['body']);
    }

    public function testAnAssistantsChangeNamesThePersonWhoTookItAndSaysThatOneHelped(): void
    {
        $this->publishSet('mcp:tk_01JFQCTAKEN000000000000000', [[self::KURS, 'raum', 'Backstube', 'Keller']], more: ['approvedBy' => "user:$this->annaId"]);

        self::assertSame([['id' => $this->annaId, 'name' => 'anna'], 'Raum geändert (mit Assistent)'], [$this->history()[0]['who'], $this->history()[0]['what']]);
    }

    public function testFilesSentTogetherAreOneEntry(): void
    {
        mkdir("$this->site/fotos");
        file_put_contents("$this->site/fotos/eins.jpg", self::photo(40, 30));
        self::assertSame(0, $this->leporello(['media:import', 'fotos/eins.jpg'])[0]);
        file_put_contents("$this->site/fotos/zwei.jpg", self::photo(50, 30));
        file_put_contents("$this->site/fotos/drei.jpg", self::photo(60, 30));
        self::assertSame(0, $this->leporello(['media:import', 'fotos/zwei.jpg', 'fotos/drei.jpg'])[0]);

        [$two, $one] = $this->history();

        self::assertSame([null, 'several', '2 Dateien', ['id' => null, 'name' => 'Technik'], 'hochgeladen'], [$two['record'], $two['kind'], $two['title'], $two['who'], $two['what']]);
        self::assertSame(['image', 'eins', 'hochgeladen'], [$one['kind'], $one['title'], $one['what']]);
    }

    public function testTheListIsAsLongAsAskedFor(): void
    {
        foreach (['A', 'B', 'C'] as $i => $raum) {
            $this->publishSet('user:x', [[self::KURS, 'raum', ['Backstube', 'A', 'B'][$i], $raum]]);
        }

        self::assertCount(2, $this->history('?limit=2'));
        self::assertCount(3, $this->history());
        self::assertSame(400, $this->api('GET', 'history?limit=0')['status']);
        self::assertSame(401, $this->request('GET', '/panel/api/history')['status']);
    }

    /** @return list<array<mixed>> */
    private function history(string $query = ''): array
    {
        $answer = $this->api('GET', "history$query");
        self::assertSame(200, $answer['status'], $answer['body']);
        $history = self::decode($answer['body'])['history'];
        self::assertIsArray($history);

        return array_values(array_map(static function (mixed $entry): array {
            self::assertIsArray($entry);

            return $entry;
        }, $history));
    }
}
