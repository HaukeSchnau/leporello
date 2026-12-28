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
            ['record' => self::KONTAKT, 'kind' => 'page', 'title' => 'Kontakt und Anfahrt', 'who' => ['id' => $benId, 'name' => 'ben.otto@backstube-moewe.test'], 'what' => ['Titel: „Kontakt und Anfahrt“ statt „Kontakt“']],
            ['record' => self::KURS, 'kind' => 'page', 'title' => 'Brotbackkurs am Hafen', 'who' => ['id' => $this->annaId, 'name' => 'Anna Möwe'], 'what' => ['Titel: „Brotbackkurs am Hafen“ statt „Brotbackkurs“', 'Raum: „Keller“ statt „Backstube“']],
        ], array_map(static fn (array $entry): array => array_diff_key($entry, ['at' => true, 'seq' => true]), $history));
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

        $last = array_column($this->history(), 'what');
        self::assertIsArray($last[0]);
        self::assertSame(['Titel: „A“ statt „Brotbackkurs“', 'Raum: „B“ statt „Backstube“', 'Plätze: 3 statt 12'], array_slice($last[0], 0, 3));
        self::assertContains('Ausgebucht: an', $last[0]);
        self::assertSame([
            ['Adresse: /anfahrt/ statt /kontakt/'],
            ['Von der Website genommen'],
            ['Abschnitte „Unser Brot“ und „Öffnungszeiten“ verschoben'],
            ['Abschnitt „Neu“ entfernt'],
            ['Abschnitt „Neu“ hinzugefügt'],
            ['Überschrift im Abschnitt „Titelbild“: „Brot vom Deich“ statt „Brot vom Hafen“'],
        ], array_slice($last, 1));
    }

    /** @return iterable<string, array{string, string, mixed, mixed, list<string>, ?string}> the Page, the Field, null where a value is live and false where none is, the value after, the lines, and the language */
    private static function changes(): iterable
    {
        $text = static fn (string $text, string ...$marks): array => ['type' => 'text', 'text' => $text] + ($marks === [] ? [] : ['marks' => array_map(static fn (string $mark): array => str_contains($mark, ':') || str_contains($mark, '_') ? ['type' => 'link', 'attrs' => ['href' => $mark]] : ['type' => $mark], $marks)]);
        $block = static fn (string $type, array ...$inline): array => ['type' => $type] + ($type === 'heading' ? ['attrs' => ['level' => 2]] : []) + ['content' => $inline];
        $hint = static fn (string $says): array => ['type' => 'embed', 'attrs' => ['id' => 'em_01JFQA0H1NWE1S000000000000', 'type' => 'hinweis', 'fields' => ['text' => $says, 'ziel' => null]]];
        $doc = static fn (array ...$blocks): array => ['type' => 'doc', 'content' => $blocks];
        $prose = 'inhalt/se_01JFQA0TXT0000000000000000/text';
        $mond = 'Montags backen wir nur Brot.';
        $item = static fn (string $letter, string $tage, ?string $zeit): array => ['id' => "it_01JFQA0Z{$letter}T0000000000000000", 'fields' => ['tage' => $tage, 'zeit' => $zeit]];
        $zeiten = 'inhalt/se_01JFQA0ZTS0000000000000000/zeiten';

        yield 'a word in a long text, with those around it' => [self::KURS, 'untertitel', null, "Sauerteig von Grund auf\nmit Ben aus der Backstube", ['Untertitel: „Sauerteig von Grund auf mit Ben aus der Backstube“ statt „Sauerteig von Grund auf mit Anna aus der Backstube“'], null];
        yield 'a date' => [self::KURS, 'start', null, '2027-03-01T18:30', ['Beginn: 1. März 2027, 18:30 Uhr statt 14. Februar 2027, 10:00 Uhr'], null];
        yield 'a day that was not there' => [self::KURS, 'ende', null, '2027-02-15', ['Ende: 15. Februar 2027, vorher leer'], null];
        yield 'a time' => [self::KURS, 'einlass', null, null, ['Einlass: jetzt leer, vorher 09:45 Uhr'], null];
        yield 'an amount' => [self::KURS, 'preis', null, 52, ['Preis: 52 € statt 49,5 €'], null];
        yield 'an option' => [self::KURS, 'kategorie', null, 'fest', ['Kategorie: „Fest“ statt „Kurs“'], null];
        yield 'a link' => [self::KURS, 'anmeldung', null, self::KONTAKT, ['Anmeldung: Seite „Kontakt“ statt „kurse@example.org“'], null];
        yield 'a phone number' => [self::KURS, 'telefon', null, '+49 4298 1', ['Telefon: „+49 4298 1“ statt „+49 4298 123456“'], null];
        yield 'a Variant' => [self::BACKSTUBE, 'inhalt/' . self::HERO . '/$variant', null, 'schlicht', ['Darstellung im Abschnitt „Brot vom Hafen“: „Nur Text“ statt „Bild daneben“'], null];
        yield 'a Tone' => [self::BACKSTUBE, 'inhalt/' . self::HERO . '/$tone', null, 'hell', ['Hintergrund im Abschnitt „Brot vom Hafen“: „Hell“ statt „Dunkel“'], null];
        yield 'a word in a heading of a text' => [self::BACKSTUBE, $prose, null, $doc($block('heading', $text('Unser gutes Brot')), $hint($mond), $block('paragraph', $text('Mit '), $text('Sauerteig', 'bold'))), ['Überschrift: „Unser gutes Brot“ statt „Unser Brot“'], null];
        yield 'words under a heading' => [self::BACKSTUBE, $prose, null, $doc($block('heading', $text('Unser Brot')), $hint($mond), $block('paragraph', $text('Mit '), $text('Sauerteig', 'bold'), $text(' und sehr viel Zeit'))), ['Unter „Unser Brot“: „und sehr viel Zeit“ ergänzt'], null];
        yield 'how words look and where they lead' => [self::BACKSTUBE, $prose, null, $doc($block('heading', $text('Unser Brot')), $hint($mond), $block('paragraph', $text('Mit', self::KONTAKT), $text(' Sauerteig'))), ['Unter „Unser Brot“: „Mit“ führt jetzt zu Seite „Kontakt“', 'Unter „Unser Brot“: „Sauerteig“ ist nicht mehr fett'], null];
        yield 'an Embed in a text' => [self::BACKSTUBE, $prose, null, $doc($block('heading', $text('Unser Brot')), $hint('Montags ist zu.'), $block('paragraph', $text('Mit '), $text('Sauerteig', 'bold'))), ['Text bei Hinweis „Montags ist zu.“: „Montags ist zu.“ statt „Montags backen wir nur Brot.“'], null];
        yield 'an Embed that went' => [self::BACKSTUBE, $prose, null, $doc($block('heading', $text('Unser Brot')), $block('paragraph', $text('Mit '), $text('Sauerteig', 'bold'))), ['Unter „Unser Brot“: Hinweis „Montags backen wir nur Brot.“ entfernt'], null];
        yield 'an entry of a list' => [self::BACKSTUBE, $zeiten, null, [$item('1', 'Mo–Fr', '8–18 Uhr'), $item('2', 'So', null)], ['Uhrzeit bei „Mo–Fr“: „8–18 Uhr“ statt „7–18 Uhr“'], null];
        yield 'an entry that came, by its name' => [self::BACKSTUBE, $zeiten, null, [$item('1', 'Mo–Fr', '7–18 Uhr'), $item('2', 'So', null), $item('3', 'Feiertags', null)], ['„Feiertags“ in „Zeiten“ hinzugefügt'], null];
        yield 'an entry that moved' => [self::BACKSTUBE, $zeiten, null, [$item('2', 'So', null), $item('1', 'Mo–Fr', '7–18 Uhr')], ['„So“ in „Zeiten“ verschoben'], null];
        yield 'an order of Sections' => [self::BACKSTUBE, 'inhalt/$order', null, ['se_01JFQA0ZTS0000000000000000', self::HERO, 'se_01JFQA0TXT0000000000000000'], ['Abschnitt „Öffnungszeiten“ verschoben'], null];
        yield 'a Translation' => [self::KURS, 'title', false, ['value' => 'Bread course', 'source' => 'a1b2c3d4e5f60718'], ['Titel auf Englisch: „Bread course“, vorher leer'], 'en'];
        yield 'the name of an entry in another language' => [self::BACKSTUBE, "$zeiten/it_01JFQA0Z1T0000000000000000/tage", false, ['value' => 'Mon–Fri', 'source' => 'a1b2c3d4e5f60718'], ['Tage in „Zeiten“ auf Englisch: „Mon–Fri“, vorher leer'], 'en'];
    }

    public function testALineNamesThePlaceAsAPersonSeesItAndTheChangeItself(): void
    {
        $said = [];
        foreach (self::changes() as [$page, $field, $before, $after, $lines, $lang]) {
            $before = $before === false ? null : $this->valueAt($page, $field);
            $in = $lang === null ? [] : [$lang];
            $this->publishSet('user:x', [[$page, $field, $before, $after, ...$in]]);
            $this->publishSet('user:x', [[$page, $field, $after, $before, ...$in]]);
            array_unshift($said, $lines);
        }

        $history = array_column($this->history('?limit=100'), 'what');

        self::assertSame($said, array_values(array_filter($history, static fn (int $i): bool => $i % 2 === 1, ARRAY_FILTER_USE_KEY)));
    }

    /** The live value at a Field path, as a set names it. */
    private function valueAt(string $page, string $field): mixed
    {
        $fields = $this->pageAsJson($page === self::KURS ? self::KURS_FILE : 'content/backstube/page.json')->fields;
        self::assertInstanceOf(\stdClass::class, $fields);
        [$name, $section, $part] = [...explode('/', $field), null, null];
        $value = $fields->{(string) $name};
        if ($section === null) {
            return $value;
        }
        self::assertIsArray($value);
        if ($section === '$order') {
            return array_column($value, 'id');
        }
        $found = array_values(array_filter($value, static fn (mixed $one): bool => $one instanceof \stdClass && $one->id === $section))[0] ?? null;
        self::assertInstanceOf(\stdClass::class, $found);

        return str_starts_with((string) $part, '$') ? $found->{substr((string) $part, 1)} : $found->fields->{(string) $part};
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

        self::assertSame([['2 Einträge in „Zeiten“ hinzugefügt'], ['Zeit „Sa“ in „Zeiten“ hinzugefügt']], array_column($this->history(), 'what'));
    }

    public function testADeletedPageKeepsItsTitleAndSaysThatItIsGone(): void
    {
        $page = $this->pageAsJson(self::KURS_FILE);
        $this->publishSet('user:x', [[self::KURS, '$page', $page, null], [self::KURS, '$path', 'termine/brotbackkurs', null]], 'cs_01JFQDE1ETE000000000000000');

        self::assertSame(['Brotbackkurs', ['Gelöscht'], true], [$this->history()[0]['title'], $this->history()[0]['what'], $this->history()[0]['deleted'] ?? null]);

        self::assertSame(200, $this->api('POST', 'pages/' . self::KURS . '/revert', ['id' => 'cs_01JFQDE1ETE000000000000000'])['status']);

        self::assertSame([['Zurückgeholt'], ['Gelöscht']], array_column($this->history(), 'what'));
        self::assertArrayNotHasKey('deleted', $this->history()[0]);
    }

    public function testAnOrderOfPagesIsOneEntryAboutTheirFolder(): void
    {
        self::assertSame(200, $this->api('POST', 'pages/order', ['under' => null, 'pages' => [self::TERMINE, self::KONTAKT, self::BACKSTUBE]])['status']);

        $history = $this->history();

        self::assertCount(1, $history);
        self::assertSame([null, 'several', 'Seiten', ['Umsortiert']], [$history[0]['record'], $history[0]['kind'], $history[0]['title'], $history[0]['what']]);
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

        self::assertSame([['Raum: „Dachboden“ statt „Keller“'], ...$before], array_column($this->history(), 'what'), 'The log knows the Kurs Field by Field, so what changed there has a name.');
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

        self::assertSame([['Raum: „Keller“, vorher leer']], array_column($this->history(), 'what'), 'The change to the erased value left nothing that anyone could read.');
        self::assertStringNotContainsString('Geheimer Raum', $answer['body']);
        self::assertStringNotContainsString('Anfrage', $answer['body']);
    }

    public function testAnAssistantsChangeNamesThePersonWhoTookItAndSaysThatOneHelped(): void
    {
        $this->publishSet('mcp:tk_01JFQCTAKEN000000000000000', [[self::KURS, 'raum', 'Backstube', 'Keller']], more: ['approvedBy' => "user:$this->annaId"]);

        self::assertSame([['id' => $this->annaId, 'name' => 'anna@backstube-moewe.test'], ['Raum: „Keller“ statt „Backstube“'], true], [$this->history()[0]['who'], $this->history()[0]['what'], $this->history()[0]['helped'] ?? null]);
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

        self::assertSame([null, 'several', '2 Dateien', ['id' => null, 'name' => 'Website-Betreuung'], ['Hochgeladen']], [$two['record'], $two['kind'], $two['title'], $two['who'], $two['what']]);
        self::assertSame('image', $two['library'] ?? null, 'The panel leads to them.');
        self::assertSame(['image', 'eins', ['Hochgeladen']], [$one['kind'], $one['title'], $one['what']]);
    }

    public function testDescriptionsGivenTogetherAreToldByEachPhotoAndByThePageThatShowsIt(): void
    {
        [$hafen, $ofen] = [$this->import('hafen', 40), $this->import('ofen', 50)];
        $this->publishSet("user:$this->annaId", [[self::KURS, 'bild', $this->live('bild'), $hafen]]);
        $this->publishSet("user:$this->annaId", [[$hafen, 'alt', null, 'Der Hafen'], [$ofen, 'alt', null, 'Der Ofen']]);
        $lines = ['hafen' => 'Beschreibung: „Der Hafen“, vorher leer', 'ofen' => 'Beschreibung: „Der Ofen“, vorher leer', 'page' => 'Beschreibung beim Foto „hafen“: „Der Hafen“, vorher leer'];

        self::assertSame([null, '2 Fotos', ['Beschreibungen geändert']], [$this->history()[0]['record'], $this->history()[0]['title'], $this->history()[0]['what']]);
        self::assertSame([[$lines['hafen']], [$lines['ofen']], [$lines['page']]], [$this->newest("media/$hafen")['what'], $this->newest("media/$ofen")['what'], $this->newest('pages/' . self::KURS)['what']]);

        $undone = $this->api('POST', "media/$hafen/revert", ['id' => $this->newest("media/$hafen")['id'], 'alone' => true]);

        self::assertSame(200, $undone['status'], $undone['body']);
        self::assertSame([null, 'Der Ofen'], [$this->altOf($hafen), $this->altOf($ofen)], 'Undoing it at one photo leaves the other.');
        $first = fn (string $route): mixed => self::rows(self::body($this->api('GET', "$route/history"))['versions'])[1]['undo'] ?? null;
        self::assertSame(['done', 'can'], [$first("media/$hafen"), $this->newest("media/$ofen")['undo'] ?? null]);
        self::assertSame(409, $this->api('POST', "media/$hafen/revert", ['id' => self::rows(self::body($this->api('GET', "media/$hafen/history"))['versions'])[1]['id'], 'alone' => true])['status']);
        self::assertSame(200, $this->api('POST', "media/$ofen/revert", ['id' => $this->newest("media/$ofen")['id'], 'alone' => true])['status']);
        self::assertNull($this->altOf($ofen));
    }

    public function testRueckgaengigRightAfterDescribingSeveralPhotosTakesAllBack(): void
    {
        [$hafen, $ofen] = [$this->import('hafen', 40), $this->import('ofen', 50)];
        $id = $this->publishSet("user:$this->annaId", [[$hafen, 'alt', null, 'Der Hafen'], [$ofen, 'alt', null, 'Der Ofen']]);

        self::assertSame(200, $this->api('POST', "media/$hafen/revert", ['id' => $id])['status']);

        self::assertSame([null, null], [$this->altOf($hafen), $this->altOf($ofen)]);
    }

    public function testPhotosDescribedOnOnePageAreThatPagesNews(): void
    {
        [$hafen, $ofen] = [$this->import('hafen', 40), $this->import('ofen', 50)];
        $hero = 'inhalt/' . self::HERO . '/bild';
        $brot = 'md_01JFQB00000000000000000000';
        $this->publishSet("user:$this->annaId", [[self::BACKSTUBE, $hero, $brot, $hafen], [self::BACKSTUBE, 'inhalt/se_01JFQANEW00000000000000000', null, ['id' => 'se_01JFQANEW00000000000000000', 'type' => 'hero', 'variant' => 'schlicht', 'tone' => 'hell', 'fields' => ['titel' => 'Am Ofen', 'bild' => $ofen]]]]);
        $this->publishSet("user:$this->annaId", [[$hafen, 'alt', null, 'Der Hafen'], [$ofen, 'alt', null, 'Der Ofen']]);

        self::assertSame([self::BACKSTUBE, 'Über die Backstube', ['Beschreibung beim Foto „hafen“: „Der Hafen“, vorher leer', 'Beschreibung beim Foto „ofen“: „Der Ofen“, vorher leer']], [$this->history()[0]['record'], $this->history()[0]['title'], $this->history()[0]['what']]);
    }

    public function testTheStartPageGoesByWhatItIsForAsInEveryList(): void
    {
        $this->publishSet("user:$this->annaId", [['pg_01JFQ9H0ME0000000000000000', 'title', 'Backstube Möwe – Brot & Kuchen', 'Backstube am Hafen']]);

        self::assertSame('Startseite', $this->history()[0]['title']);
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

    public function testTheStartPageHasOneLineForEachPageAndPerson(): void
    {
        $benId = $this->createEditor($this->anna, 'ben.otto@backstube-moewe.test', 'Roggen und Dinkel 42');
        $this->publishSet("user:$benId", [[self::KONTAKT, 'title', 'Kontakt', 'Anfahrt']]);
        foreach (['A', 'B', 'C'] as $i => $raum) {
            $this->publishSet("user:$this->annaId", [[self::KURS, 'raum', ['Backstube', 'A', 'B'][$i], $raum]]);
        }

        $once = $this->history('?limit=2&once=1');

        self::assertSame([[4, ['Raum: „C“ statt „B“']], [1, ['Titel: „Anfahrt“ statt „Kontakt“']]], array_map(static fn (array $entry): array => [$entry['seq'], $entry['what']], $once), 'What Anna changed three times doesn\'t push Ben out.');
    }

    public function testTheWholeHistoryIsReadPageByPageByPersonAndByPage(): void
    {
        $benId = $this->createEditor($this->anna, 'ben.otto@backstube-moewe.test', 'Roggen und Dinkel 42');
        $this->publishSet("user:$benId", [[self::KONTAKT, 'title', 'Kontakt', 'Anfahrt']]);
        $this->publishSet("user:$this->annaId", [[self::KURS, 'raum', 'Backstube', 'A']]);
        $this->publishSet("user:$benId", [[self::KURS, 'raum', 'A', 'B']]);
        $this->publishSet('system:cli', [[self::KURS, 'raum', 'B', 'C']]);
        $seqs = fn (string $query): array => array_column($this->history($query), 'seq');

        self::assertSame([[4, 3], [2, 1]], [$seqs('?limit=2'), $seqs('?limit=2&before=3')]);
        self::assertSame([true, false], [$this->answer('?limit=2')['more'], $this->answer('?limit=2&before=3')['more']]);
        self::assertSame([3, 1], $seqs("?who=$benId"));
        self::assertSame([4, 3, 2], $seqs('?record=' . self::KURS));
        self::assertSame([3], $seqs("?who=$benId&record=" . self::KURS));
        self::assertSame([4], $seqs('?who=technik'));
        self::assertSame([['id' => 'technik', 'name' => 'Website-Betreuung'], ['id' => $this->annaId, 'name' => 'anna@backstube-moewe.test'], ['id' => $benId, 'name' => 'ben.otto@backstube-moewe.test']], $this->answer('')['people']);
        self::assertSame(400, $this->api('GET', 'history?before=x')['status']);
    }

    /** @return array<mixed> the newest entry of a record's own history */
    private function newest(string $route): array
    {
        return self::rows(self::body($this->api('GET', "$route/history"))['versions'])[0];
    }

    private function altOf(string $media): mixed
    {
        $fields = self::decode($this->read("media/$media/media.json"))['fields'];

        return is_array($fields) ? $fields['alt'] ?? null : null;
    }

    /** @param int<1, max> $width */
    private function import(string $name, int $width): string
    {
        file_put_contents("$this->site/$name.jpg", self::photo($width, 30));
        [$exitCode, $stdout] = $this->leporello(['media:import', "$name.jpg"]);
        self::assertSame(0, $exitCode, $stdout);
        $media = self::decode($stdout)['media'];
        self::assertIsString($media);

        return $media;
    }

    /** @return list<array<mixed>> */
    private static function rows(mixed $value): array
    {
        self::assertIsArray($value);

        return array_values(array_map(static function (mixed $row): array {
            self::assertIsArray($row);

            return $row;
        }, $value));
    }

    /** @return array<mixed> */
    private function answer(string $query): array
    {
        return self::decode($this->api('GET', "history$query")['body']);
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
