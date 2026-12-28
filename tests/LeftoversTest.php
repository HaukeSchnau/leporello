<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Seam 2: `GET pages/<id>/leftovers`, where a value that a Publish replaced still stands. The days to come lie in 2091, so that they stay to come. */
final class LeftoversTest extends TestCase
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

    private const string PERSON = 'it_01JFQA0PERS0N0000000000000';
    private const string SITE = 'pg_0000000000000000000000S1TE';
    private const string DAY = '2091-05-21T10:00';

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
            '->templates(' => "->site(Items::make('orte', 'Orte')->fields(Text::make('name', 'Name'), Tel::make('telefon', 'Telefon')))\n    ->templates(\n"
                . "        Template::make('team', 'Team')->fields(\$titel(), Items::make('personen', 'Personen')->fields(Text::make('name', 'Name'), Text::make('rolle', 'Aufgabe'), Email::make('mail', 'E-Mail'))),\n"
                . "        Template::make('neuigkeit', 'Neuigkeit')->newestFirst('datum')->fields(\$titel(), Date::make('datum', 'Datum')->default('today'), RichText::make('text', 'Text')),",
        ]));
        foreach (['team', 'neuigkeit'] as $template) {
            file_put_contents($this->release() . "/site/templates/$template.php", '<h1><?= $page->title ?></h1>');
        }
        $this->startWebspace();
    }

    public function testADayThatMovedIsFoundWhereverItIsStillGivenAsItWas(): void
    {
        $this->publishAsAnna(['start' => self::DAY]);
        $texts = ['Bis zum 21.05.2091 anmelden.', 'Anmeldeschluss: Montag, 21. Mai 2091', 'Vom 20. bis 21. Mai 2091 ist geöffnet.', 'Until May 21, 2091.', 'Am 21.5.91 ist Schluss.'];
        $pages = [];
        foreach ($texts as $i => $text) {
            $pages[] = $this->writePage("seite-$i", 'artikel', 'listed', ['title' => "Seite $i", 'text' => self::doc('Etwas davor.', $text)]);
        }
        $this->writePage('weg', 'artikel', 'draft', ['title' => 'Weg', 'text' => self::doc('Bis zum 21.05.2091.')]);
        $this->writePage('jahr', 'artikel', 'listed', ['title' => 'Jahr', 'text' => self::doc('Bis zum 21.05.2092 und bis zum 28.05.2091. Zimmer 21.')]);

        $left = $this->left($this->publishAgain(['start' => '2091-05-28T10:00']));

        self::assertSame(['21. Mai 2091'], array_column($left, 'said'));
        self::assertSame($pages, array_column($left[0]['places'], 'page'));
        self::assertSame(['page' => $pages[0], 'field' => 'text', 'text' => ['Bis zum ', '21.05.2091', ' anmelden.']], $left[0]['places'][0]);
    }

    public function testTheOtherPlacesOnTheSamePageAreFoundToo(): void
    {
        $this->publishAsAnna(['start' => self::DAY, 'untertitel' => "Sauerteig\nAm 21. Mai 2091 geht es los"]);

        self::assertSame([['21. Mai 2091', [[self::KURS, 'untertitel']]]], $this->places($this->publishAgain(['start' => '2091-05-28T10:00'])));
    }

    public function testMyDraftThatPutsItRightIsNoPlaceAnyMore(): void
    {
        $this->publishAsAnna(['start' => self::DAY]);
        $page = $this->writePage('anfahrt', 'artikel', 'listed', ['title' => 'Anfahrt', 'text' => self::doc('Bis zum 21.05.2091.')]);
        $set = $this->publishAgain(['start' => '2091-05-28T10:00']);
        self::assertSame([['21. Mai 2091', [[$page, 'text']]]], $this->places($set));

        self::assertSame(200, $this->api('PUT', "pages/$page/change-set", ['rev' => 0, 'changes' => [['field' => 'text', 'after' => self::doc('Bis zum 28.05.2091.')]]])['status']);
        self::assertSame([], $this->places($set));
    }

    /** @param array<string, mixed> $after */
    #[DataProvider('quiet')]
    public function testItAsksNothingAboutWhatIsNoSingleThing(array $after): void
    {
        $this->publishAsAnna(['start' => self::DAY, 'untertitel' => 'Die Backstube ist am 21. Mai 2091 offen', 'telefon' => null]);
        $this->writePage('anfahrt', 'artikel', 'listed', ['title' => 'Anfahrt', 'text' => self::doc('Die Backstube öffnet um 10 Uhr, am 21. Mai 2091. Parken kostet 49,50 €.')]);

        self::assertSame([], $this->places($this->publishAgain($after)));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function quiet(): iterable
    {
        yield 'a word of a sentence' => [['untertitel' => 'Die Stube ist am 21. Mai 2091 offen']];
        yield 'another sentence that names another day' => [['untertitel' => 'Neue Öfen kommen im Winter, ab 3. Januar 2092']];
        yield 'a day that is gone and has none in its place' => [['untertitel' => 'Die Backstube ist offen']];
        yield 'the same day in another spelling' => [['untertitel' => 'Die Backstube ist am 21.5.2091 offen']];
        yield 'a price that something else costs as well' => [['preis' => 55]];
    }

    public function testATimeCountsWithItsDayAndAPriceWithWhatCostsIt(): void
    {
        $this->publishAsAnna(['start' => self::DAY]);
        $page = $this->writePage('anfahrt', 'artikel', 'listed', ['title' => 'Anfahrt', 'text' => self::doc('Am 21. Mai 2091 um 10 Uhr geht es los.')]);
        $this->writePage('laden', 'artikel', 'listed', ['title' => 'Laden', 'text' => self::doc('Der Laden öffnet um 10 Uhr.')]);
        $price = $this->writePage('preise', 'artikel', 'listed', ['title' => 'Preise', 'text' => self::doc('Der Brotbackkurs kostet 49,50 €.', 'Eine Torte kostet 49,50 €.')]);

        self::assertSame([['10 Uhr', [[$page, 'text']]]], $this->places($this->publishAgain(['start' => '2091-05-21T11:00'])));
        $left = $this->left($this->publishAgain(['preis' => 55]));
        self::assertSame([$price], array_column($left[0]['places'] ?? [], 'page'));
        self::assertSame('Der Brotbackkurs kostet ', $left[0]['places'][0]['text'][0] ?? null);
    }

    public function testWhatWasSaidBackThenStaysAsItWas(): void
    {
        $this->publishAsAnna(['start' => self::DAY, 'telefon' => '+49 4298 123456']);
        $news = $this->writePage('neu', 'neuigkeit', 'listed', ['title' => 'Neu', 'datum' => '2020-01-01', 'text' => self::doc('Am 21. Mai 2091 ist Kurs. Fragen? 04298 / 12 34 56')]);
        $page = $this->writePage('anfahrt', 'artikel', 'listed', ['title' => 'Anfahrt', 'text' => self::doc('Ruf an: 04298 123456')]);

        self::assertSame([['21. Mai 2091', [[$news, 'text']]]], $this->places($this->publishAgain(['start' => '2091-05-28T10:00'])), 'A day to come misleads, whoever wrote it when.');
        self::assertSame([['+49 4298 123456', [[$page, 'text']]]], $this->places($this->publishAgain(['telefon' => '+49 4298 777777'])));
    }

    public function testSomeonesOwnNewAddressLeavesTheSharedOneToTheOthers(): void
    {
        $person = static fn (string $name, string $role, string $mail): array => ['id' => self::PERSON, 'fields' => ['name' => $name, 'rolle' => $role, 'mail' => $mail]];
        $team = $this->writePage('team', 'team', 'listed', ['title' => 'Team', 'personen' => [$person('Frau Ines Wolter', 'Konditormeisterin', 'laden@backstube-moewe.test')]]);
        $same = $this->writePage('torten', 'team', 'listed', ['title' => 'Torten', 'personen' => [$person('Ines Wolter', 'Konditormeisterin', 'laden@backstube-moewe.test')]]);
        $this->writePage('laden', 'team', 'listed', ['title' => 'Laden', 'personen' => [$person('Ben Otto', 'Verkauf', 'laden@backstube-moewe.test')]]);
        $jury = $this->writePage('jury', 'team', 'listed', ['title' => 'Jury', 'personen' => [$person('Ines Wolter', 'Vorsitz', '')]]);
        $change = fn (string $name, string $mail): string => $this->publishOn($team, ['personen' => [$person($name, 'Konditormeisterin', $mail)]]);

        $mail = $change('Frau Ines Wolter', 'wolter@backstube-moewe.test');
        self::assertSame([['laden@backstube-moewe.test', [[$same, 'personen/' . self::PERSON . '/mail']]]], $this->places($mail, $team));
        $name = $change('Frau Ines Wolters', 'wolter@backstube-moewe.test');
        self::assertSame([['Ines Wolter', [[$jury, 'personen/' . self::PERSON . '/name'], [$same, 'personen/' . self::PERSON . '/name']]]], $this->places($name, $team), 'A name spelled anew is the same person\'s everywhere.');
        $change('Frau Ines Wolter', 'wolter@backstube-moewe.test');
        $other = $change('Ben Otto', 'wolter@backstube-moewe.test');
        self::assertSame([['Ines Wolter', [[$same, 'personen/' . self::PERSON . '/name']]]], $this->places($other, $team), 'Who hands on one job keeps the others.');
    }

    public function testANumberOfTheWholeSiteCountsEverywhere(): void
    {
        $page = $this->writePage('anfahrt', 'artikel', 'listed', ['title' => 'Anfahrt', 'text' => self::doc('Ruf an: 04298 / 9287-0')]);
        $place = ['id' => self::PERSON, 'fields' => ['name' => 'Laden', 'telefon' => '+49 4298 92870']];
        $this->publishOn(self::SITE, ['orte' => [$place]]);
        $place['fields']['telefon'] = '+49 4298 92871';
        $set = $this->publishOn(self::SITE, ['orte' => [$place]]);

        self::assertSame([['+49 4298 92870', [[$page, 'text']]]], $this->places($set, self::SITE));
    }

    public function testANewPageReplacesNothingAndOnlyWhoIsLoggedInAsks(): void
    {
        $created = $this->api('POST', 'pages', ['template' => 'artikel', 'path' => 'neu', 'fields' => ['title' => 'Neu', 'text' => self::doc('Am 21. Mai 2091.')]]);
        self::assertSame(201, $created['status'], $created['body']);
        $page = self::decode($created['body'])['id'] ?? null;
        self::assertIsString($page);
        $published = $this->api('POST', "pages/$page/change-set/publish", ['rev' => 1]);
        self::assertSame(200, $published['status'], $published['body']);
        $set = self::decode($published['body'])['id'] ?? null;
        self::assertIsString($set);

        self::assertSame([], $this->places($set, $page));
        self::assertSame(400, $this->api('GET', "pages/$page/leftovers")['status']);
        self::assertSame(401, $this->request('GET', "/panel/api/pages/$page/leftovers?set=$set")['status']);
    }

    /** @param array<string, mixed> $after */
    private function publishAgain(array $after): string
    {
        return $this->publishOn(self::KURS, $after);
    }

    /**
     * @param array<string, mixed> $after
     * @return string the Change set's ID
     */
    private function publishOn(string $page, array $after): string
    {
        $saved = $this->api('PUT', "pages/$page/change-set", ['rev' => 0, 'changes' => array_map(static fn (string $field, mixed $value): array => ['field' => $field, 'after' => $value], array_keys($after), $after)]);
        self::assertSame(200, $saved['status'], $saved['body']);
        $published = $this->api('POST', "pages/$page/change-set/publish", ['rev' => 1]);
        self::assertSame(200, $published['status'], $published['body']);
        $id = self::decode($published['body'])['id'] ?? null;
        self::assertIsString($id);

        return $id;
    }

    /** @return list<array{said: string, places: list<array{page: string, field: string, lang?: string, text: list<string>}>}> */
    private function left(string $set, string $page = self::KURS): array
    {
        $answer = $this->api('GET', "pages/$page/leftovers?set=$set");
        self::assertSame(200, $answer['status'], $answer['body']);

        /** @var array{left: list<array{said: string, places: list<array{page: string, field: string, lang?: string, text: list<string>}>}>} $body */
        $body = self::decode($answer['body']);

        return $body['left'];
    }

    /** @return list<array{string, list<array{string, string}>}> each value with the Page and the Field of every place */
    private function places(string $set, string $page = self::KURS): array
    {
        return array_map(static fn (array $one): array => [$one['said'], array_map(static fn (array $place): array => [$place['page'], $place['field']], $one['places'])], $this->left($set, $page));
    }
}
