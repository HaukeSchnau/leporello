<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/** Seam 2: `GET search`, the panel's search in the text of Pages. It finds what visitors don't, and each hit names the Field to open. */
final class TeamSearchTest extends TestCase
{
    use Editors;
    use FirstAdmin;
    use PanelClient;
    use SearchPages;
    use SecondFactorLogin;
    use Webspace {
        setUp as private setUpWebspace;
        startServer as private startWebspace;
    }

    private const string BEN = 'ben@backstube-moewe.test';
    private const string SECTION = 'se_01JFQA0TEXT000000000000000';
    private const string ITEM = 'it_01JFQA0ZE1T000000000000000';
    private const string EMBED = 'em_01JFQA0H1NWE1S000000000000';

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->createFirstAdmin(self::EMAIL, self::PASSWORD);
        $this->anna = $this->logIn();
    }

    private function startServer(): void
    {
        $schema = $this->release() . '/site/schema.php';
        file_put_contents($schema, strtr((string) file_get_contents($schema), [
            "Text::make('raum', 'Raum')->translatable(false)," => "Text::make('raum', 'Raum')->translatable(false)->search(false), Items::make('ablauf', 'Ablauf')->perLanguage()->fields(Text::make('schritt', 'Schritt')),",
            "Template::make('angebot', 'Angebot')" => "Template::make('intern', 'Intern')->search(false)->fields(\$titel(), Text::make('notiz', 'Notiz')),\n        Template::make('angebot', 'Angebot')",
        ]));
        file_put_contents($this->release() . '/site/templates/intern.php', '<h1><?= $page->title ?></h1>');
        $this->startWebspace();
    }

    public function testAWordInATextIsFoundAtItsFieldWithTheWordsAroundIt(): void
    {
        $page = $this->writePage('anfahrt', 'artikel', 'listed', ['title' => 'Anfahrt', 'text' => self::doc('Parken ist schwierig.', 'Der Eingang liegt „am Fischmarkt“, gegenüber der Straßenbahn.')]);

        self::assertSame(['total' => 1, 'hits' => [
            ['page' => $page, 'field' => 'text', 'text' => ['Parken ist schwierig. Der Eingang liegt „am ', 'Fischmarkt', '“, gegenüber der Straßenbahn.']],
        ]], $this->find('fischmarkt'));
        self::assertSame(['Parken ist schwierig. Der ', 'Eingang', ' liegt „am ', 'Fischmarkt', '“, gegenüber der Straßenbahn.'], $this->find('Fischmarkt eingang')['hits'][0]['text']);
        self::assertSame([], $this->places('Fischmarkt Hafen'), 'Every word has to be there.');
        self::assertSame([], $this->places(' '));
    }

    public function testAWordIsFoundInItsFormsAndSpellingsAndInsideOthers(): void
    {
        $page = $this->writePage('haeuser', 'artikel', 'listed', ['title' => 'Bauen', 'text' => self::doc('Zwei Fachwerkhäuser in der Großen Straße, gebaut von Zimmerleuten.')]);

        foreach (['häuser', 'haeuser', 'fachwerkhaus', 'Strasse', 'grosse', 'gebaute', 'werkhäus', 'zimmer'] as $typed) {
            self::assertSame([[$page, 'text']], $this->places($typed), $typed);
        }
    }

    public function testAWordThatStartsAsTypedComesBeforeOneThatHoldsItInside(): void
    {
        $inside = $this->writePage('a', 'artikel', 'listed', ['title' => 'A', 'text' => self::doc('Unser Pflaumenmus.')]);
        $starts = $this->writePage('b', 'artikel', 'listed', ['title' => 'B', 'text' => self::doc('Das Musterbrot.')]);

        self::assertSame([[$starts, 'text'], [$inside, 'text']], $this->places('mus'));
    }

    public function testTheTeamFindsWhatVisitorsDoNot(): void
    {
        $section = fn (string $words, bool $hidden = false): array => ['id' => self::SECTION, 'type' => 'text', 'variant' => 'normal', 'tone' => 'hell', 'fields' => ['text' => self::doc($words)]] + ($hidden ? ['hidden' => true] : []);
        $unlisted = $this->writePage('still', 'artikel', 'unlisted', ['title' => 'Still', 'text' => self::doc('Das Quittenbrot.')]);
        $offline = $this->writePage('weg', 'artikel', 'draft', ['title' => 'Weg', 'text' => self::doc('Das Pflaumenbrot.')]);
        $hidden = $this->writePage('versteckt', 'abschnitte', 'listed', ['title' => 'Versteckt', 'inhalt' => [$section('Das Birnenbrot.', hidden: true)]]);
        $intern = $this->writePage('intern', 'intern', 'listed', ['title' => 'Intern', 'notiz' => 'Das Kirschbrot.']);

        self::assertSame([[$unlisted, 'text']], $this->places('Quittenbrot'));
        self::assertSame([[$offline, 'text']], $this->places('Pflaumenbrot'));
        self::assertSame([[$hidden, 'inhalt/' . self::SECTION . '/text']], $this->places('Birnenbrot'));
        self::assertSame([[$intern, 'notiz']], $this->places('Kirschbrot'));
        self::assertSame(200, $this->autosave(0, ['raum' => 'Gewölbekeller', 'telefon' => '+49 4651 777', 'email' => 'kurs@backstube-moewe.test'])['status']);
        self::assertSame([[self::KURS, 'raum']], $this->places('Gewölbekeller'), 'A Field the Site\'s search leaves out.');
        self::assertSame([[self::KURS, 'telefon']], $this->places('4651 777'));
        self::assertSame([[self::KURS, 'email']], $this->places('kurs@backstube'));
    }

    public function testMyDraftIsFoundAsIWroteItAndAColleaguesIsNot(): void
    {
        self::assertSame(200, $this->autosave(0, ['untertitel' => 'Mit Lernzeiten am Nachmittag'])['status']);
        $created = $this->api('POST', 'pages', ['template' => 'artikel', 'path' => 'neu', 'fields' => ['title' => 'Neu', 'text' => self::doc('Der Brotbaum.')]]);
        self::assertSame(201, $created['status'], $created['body']);
        $new = self::decode($created['body'])['id'] ?? null;

        self::assertSame([[self::KURS, 'untertitel']], $this->places('Lernzeiten'));
        self::assertSame([[$new, 'text']], $this->places('Brotbaum'));

        $this->createEditor($this->anna, self::BEN, 'Roggen und Dinkel 42');
        $this->anna = $this->logInAs(self::BEN, 'Roggen und Dinkel 42');
        self::assertSame([], $this->places('Lernzeiten'));
        self::assertSame([], $this->places('Brotbaum'));
    }

    public function testAHitNamesTheFieldTheTextIsEditedInAlsoInAListAndAnotherLanguage(): void
    {
        $page = $this->writePage('zeiten', 'abschnitte', 'listed', ['title' => 'Zeiten', 'inhalt' => [
            ['id' => self::SECTION, 'type' => 'oeffnungszeiten', 'variant' => 'tabelle', 'tone' => 'hell', 'fields' => ['titel' => 'Geöffnet', 'zeiten' => [['id' => self::ITEM, 'fields' => ['tage' => 'Donnerstag', 'zeit' => 'nachmittags']]]]],
        ]], ['en' => ['inhalt/' . self::SECTION . '/zeiten/' . self::ITEM . '/zeit' => 'afternoons']]);
        $embed = $this->writePage('hinweis', 'artikel', 'listed', ['title' => 'Hinweis', 'text' => ['type' => 'doc', 'content' => [['type' => 'embed', 'attrs' => ['id' => self::EMBED, 'type' => 'hinweis', 'fields' => ['text' => 'Betriebsferien']]]]]]);
        $own = $this->writePage('kurs', 'termin', 'listed', ['title' => 'Kurs', 'ablauf' => [['id' => self::ITEM, 'fields' => ['schritt' => 'Kneten']]]], ['en' => ['ablauf' => [['id' => self::ITEM, 'fields' => ['schritt' => 'Kneading']]]]]);

        self::assertSame([[$page, 'inhalt/' . self::SECTION . '/zeiten/' . self::ITEM . '/zeit']], $this->places('nachmittags'));
        self::assertSame([[$embed, 'text']], $this->places('Betriebsferien'), 'An Embed is edited in the text that holds it.');
        self::assertSame([[$page, 'inhalt/' . self::SECTION . '/zeiten/' . self::ITEM . '/zeit', 'en']], $this->places('afternoon'));
        self::assertSame([[$own, 'ablauf/$own/' . self::ITEM . '/schritt', 'en']], $this->places('kneading'));
        self::assertSame([[$own, 'ablauf/' . self::ITEM . '/schritt']], $this->places('Kneten'), 'One hit, though the English page shows German where it has no Translation.');
    }

    public function testOnlyWhoIsLoggedInSearchesAndNobodySendsABook(): void
    {
        self::assertSame(400, $this->api('GET', 'search')['status']);
        self::assertSame(400, $this->api('GET', 'search?q=' . str_repeat('brot', 60))['status']);
        self::assertSame(401, $this->request('GET', '/panel/api/search?q=Brot')['status']);
    }

    /** @return array{total: int, hits: list<array{page: string, field: string, lang?: string, text: list<string>}>} */
    private function find(string $query): array
    {
        $answer = $this->api('GET', 'search?q=' . rawurlencode($query));
        self::assertSame(200, $answer['status'], $answer['body']);

        /** @var array{total: int, hits: list<array{page: string, field: string, lang?: string, text: list<string>}>} */
        return self::decode($answer['body']);
    }

    /** @return list<list<string>> each hit's Page and Field, and its language when it isn't German */
    private function places(string $query): array
    {
        return array_map(static fn (array $hit): array => [$hit['page'], $hit['field'], ...(isset($hit['lang']) ? [$hit['lang']] : [])], $this->find($query)['hits']);
    }

    /** @return array{cookie: string, csrf: string} an editor has no second factor */
    private function logInAs(string $email, string $password): array
    {
        $login = $this->request('POST', '/panel/api/login', ['Content-Type' => 'application/json'], (string) json_encode(['email' => $email, 'password' => $password]));
        self::assertSame(200, $login['status'], $login['body']);
        $csrf = self::decode($login['body'])['csrf'] ?? null;
        self::assertIsString($csrf);

        return ['cookie' => explode(';', $login['headers']['set-cookie'])[0], 'csrf' => $csrf];
    }
}
