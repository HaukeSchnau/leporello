<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Seam 1: `leporello check` and `build` name each broken Schema rule by its path in the Schema. */
final class SchemaCheckTest extends TestCase
{
    use FixtureSite;

    /**
     * Each mistake is a replacement in the fixture's `site/schema.php`.
     *
     * @return iterable<string, array{array<string, string>, list<array{path: string, message: string}>}>
     */
    public static function mistakes(): iterable
    {
        yield 'a preset used twice in one Template' => [
            ["Template::make('seite', 'Seite')->fields(\n            \$titel(),\n" => "Template::make('seite', 'Seite')->fields(\n            \$titel(),\n            \$titel(),\n"],
            [['path' => 'templates/seite/title', 'message' => 'is declared twice; each Field of the Template seite needs its own name']],
        ];
        yield 'a list without the word for its entry' => [
            ["Items::make('zeiten', 'Zeiten')->" => "Items::make('zeiten', 'Zeiten')->entry(' ')->"],
            [['path' => 'sectionTypes/oeffnungszeiten/zeiten', 'message' => "entry() needs the word for one item, as in entry('Person')"]],
        ];
        yield 'an image described by no text, and one that asks for alt text besides' => [
            ["maxLength(280),\n            Image::make('bild', 'Bild')->required()" => "maxLength(280),\n            Image::make('logo', 'Logo')->requireAlt()->describedBy('untertitel'),\n            Image::make('bild', 'Bild')->required()->describedBy('start')"],
            [
                ['path' => 'templates/termin/logo', 'message' => 'is described by untertitel, so it needs no alt text of its own: call required() on untertitel in place of requireAlt() here'],
                ['path' => 'templates/termin/bild', 'message' => 'is described by start, which is no text among the same Fields'],
            ],
        ];
        yield 'an undeclared Tone' => [
            ["->tones('hell')\n            ->fields(\n                RichText" => "->tones('hell', 'creme')\n            ->fields(\n                RichText"],
            [['path' => 'sectionTypes/text', 'message' => 'accepts the Tone creme, which the Site does not declare']],
        ];
        yield 'a sections Field allowing an undeclared type' => [
            ["->allow('hero', 'oeffnungszeiten', 'text')" => "->allow('hero', 'oeffnungszeiten', 'text', 'faq')"],
            [['path' => 'templates/abschnitte/inhalt', 'message' => 'allows the Section type faq, which the Kit does not have']],
        ];
        yield 'a sections Field starting with a type it does not allow' => [
            ["Sections::make('inhalt', 'Inhalt')->required()" => "Sections::make('inhalt', 'Inhalt')->startsWith('zitat')->required()"],
            [['path' => 'templates/abschnitte/inhalt', 'message' => 'starts with the Section type zitat, which it does not allow']],
        ];
        yield 'Pages with a zero limit and an unknown Template' => [
            ["Link::make('anmeldung', 'Anmeldung')" => "\\Leporello\\Schema\\Pages::make('ziele', 'Ziele')->of('fehlt')->max(0)"],
            [
                ['path' => 'templates/termin/ziele', 'message' => 'max() needs a positive number of Pages'],
                ['path' => 'templates/termin/ziele', 'message' => 'of() names no such Template: fehlt'],
            ],
        ];
        yield 'a Field name that cannot be a property of its typed class' => [
            ["Text::make('raum', 'Raum')" => "Text::make('raum-nr', 'Raum')"],
            [['path' => 'templates/termin/raum-nr', 'message' => 'is not a valid Field name: use letters and digits, starting with a lower-case letter']],
        ];
        yield 'more decimals than a number can hold' => [
            ["Number::make('preis', 'Preis')->unit('€')->decimals(2)" => "Number::make('preis', 'Preis')->unit('€')->decimals(101)"],
            [['path' => 'templates/termin/preis', 'message' => 'takes 1 to 10 decimals, got 101']],
        ];
        yield 'a default its Field does not take' => [
            ["Date::make('ende', 'Ende')" => "Date::make('ende', 'Ende')->default('heute')"],
            [['path' => 'templates/termin/ende', 'message' => 'its default must be a date as YYYY-MM-DD, got "heute"']],
        ];
        yield 'a default where no new Page starts with it' => [
            ["Text::make('zeit', 'Uhrzeit')" => "Text::make('zeit', 'Uhrzeit')->default('9 bis 18 Uhr')"],
            [['path' => 'sectionTypes/oeffnungszeiten/zeiten/zeit', 'message' => 'has a default, which only a Field of a Template can have: a new Page starts with it']],
        ];
        yield 'Pages under an address and listed by a text' => [
            ["Template::make('seite', 'Seite')" => "Template::make('seite', 'Seite')->under('/aktuelles/')->newestFirst('title')"],
            [
                ['path' => 'templates/seite', 'message' => 'lies under /aktuelles/, which is no path in content/, such as aktuelles'],
                ['path' => 'templates/seite', 'message' => 'is listed by title, which is not one of its date Fields'],
            ],
        ];
        yield 'an area with an icon the panel lacks, of a Page the Site has once' => [
            ["Template::make('angebot', 'Angebot')" => "Template::make('angebot', 'Angebot')->once()->area('Seiten', new: ' ', icon: 'rocket')"],
            [
                ['path' => 'templates/angebot', 'message' => "is an area without a name or without one for its button, as in area('Nachrichten', new: 'Neue Nachricht')"],
                ['path' => 'templates/angebot', 'message' => 'has the area icon rocket, but the panel draws news, calendar, people, book, star, tag, place, list'],
                ['path' => 'templates/angebot', 'message' => 'is an area, whose list goes by a date: call newestFirst() with one of its date Fields'],
                ['path' => 'templates/angebot', 'message' => 'is an area, a list of many Pages, but the Site has one of it at most'],
            ],
        ];
        yield 'a setting that is no Field of a Template' => [
            ["Image::make('bild', 'Bild'),\n            )," => "Image::make('bild', 'Bild')->setting(),\n            ),"],
            [['path' => 'sectionTypes/hero/bild', 'message' => 'is a setting, which only a Field of a Template can be: the panel shows it beside the address of a Page']],
        ];
        yield 'a group that other Fields interrupt' => [
            ["Time::make('einlass', 'Einlass')" => "Time::make('einlass', 'Einlass')->group('Zeiten')", "Toggle::make('ausgebucht', 'Ausgebucht')" => "Toggle::make('ausgebucht', 'Ausgebucht')->group('Zeiten')"],
            [['path' => 'templates/termin/ausgebucht', 'message' => 'is in the group Zeiten, which other Fields interrupt; put the Fields of a group one after the other']],
        ];
        yield 'an end of something that is no date' => [
            ["Tel::make('telefon', 'Telefon')" => "Tel::make('telefon', 'Telefon'), Date::make('frist', 'Frist')->after('telefon')"],
            [['path' => 'templates/termin/frist', 'message' => 'comes after telefon, which is no date above it among the same Fields']],
        ];
        yield 'a menu by a Field that is no toggle' => [
            ["Template::make('artikel', 'Artikel')" => "Template::make('artikel', 'Artikel')->menuField('title')"],
            [['path' => 'templates/artikel', 'message' => 'is in the menu by title, which is not one of its toggle Fields']],
        ];
        yield 'a card by a Field that is no toggle' => [
            ["Template::make('abschnitte', 'Seite mit Abschnitten')" => "Template::make('abschnitte', 'Seite mit Abschnitten')->cardField('title')"],
            [['path' => 'templates/abschnitte', 'message' => 'has a card by title, which is not one of its toggle Fields']],
        ];
        yield 'an invalid preset, used in every Template' => [
            ["\$titel = static fn () => Text::make('title', 'Titel')->required()->maxLength(70);" => "\$titel = static fn () => Select::make('title', 'Titel')->required();"],
            [
                ['path' => 'templates/seite/title', 'message' => 'has no options: call options() on it'],
                ['path' => 'templates/termin/title', 'message' => 'has no options: call options() on it'],
                ['path' => 'templates/abschnitte/title', 'message' => 'has no options: call options() on it'],
                ['path' => 'templates/angebot/title', 'message' => 'has no options: call options() on it'],
                ['path' => 'templates/artikel/title', 'message' => 'has no options: call options() on it'],
            ],
        ];
    }

    /**
     * @param array<string, string> $replace
     * @param list<array{path: string, message: string}> $problems
     */
    #[DataProvider('mistakes')]
    public function testCheckNamesEachSchemaMistakeByItsPath(array $replace, array $problems): void
    {
        $this->editSchema($replace);

        [$exitCode, $stdout, $stderr] = $this->leporello(['check']);

        self::assertSame('', $stderr);
        self::assertSame(1, $exitCode);
        self::assertSame(['config' => [], 'schema' => $problems], self::decode($stdout), 'the other checks need a sound Schema, so they are left out');
    }

    public function testCheckListsEveryMistakeInOneRun(): void
    {
        $replace = [];
        $expected = [];
        foreach (self::mistakes() as [$edit, $problems]) {
            $replace += $edit;
            array_push($expected, ...$problems);
        }
        $this->editSchema($replace);

        [$exitCode, $stdout] = $this->leporello(['check']);

        self::assertSame(1, $exitCode);
        $found = self::decode($stdout)['schema'];
        self::assertIsArray($found);
        foreach ($expected as $problem) {
            self::assertContains($problem, $found, $stdout);
        }
    }

    public function testBuildRefusesASchemaWithMistakesAndWritesNothing(): void
    {
        $this->editSchema(["->allow('hero', 'oeffnungszeiten', 'text')" => "->allow('hero', 'faq')"]);

        [$exitCode, $stdout, $stderr] = $this->leporello(['build']);

        self::assertSame('', $stderr);
        self::assertSame(1, $exitCode);
        self::assertSame([
            'error' => 'The Schema has 1 problem. leporello check lists it.',
            'problems' => [['path' => 'templates/abschnitte/inhalt', 'message' => 'allows the Section type faq, which the Kit does not have']],
        ], self::decode($stdout));
        self::assertDirectoryDoesNotExist("$this->site/build");
    }

    /** @param array<string, string> $replace */
    private function editSchema(array $replace): void
    {
        $schema = $this->read('site/schema.php');
        foreach ($replace as $search => $replacement) {
            self::assertStringContainsString($search, $schema);
            $schema = str_replace($search, $replacement, $schema);
        }
        file_put_contents("$this->site/site/schema.php", $schema);
    }
}
