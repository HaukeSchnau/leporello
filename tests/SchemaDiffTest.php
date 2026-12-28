<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Seam 1: `leporello schema:diff`. Each test builds the fixture Site's Schema, which is the Schema
 * Content was written against, then changes `site/schema.php` and asks what the change does.
 */
final class SchemaDiffTest extends TestCase
{
    use FixtureSite {
        setUp as setUpFixtureSite;
    }

    private const string BACKSTUBE = 'pg_01JFQ9ABSCHN1TTE0000000000';
    private const string BACKSTUBE_FILE = 'content/backstube/page.json';
    private const string HOME = 'pg_01JFQ9H0ME0000000000000000';
    private const string KONTAKT = 'pg_01JFQ9K0NTAKT0000000000000';
    private const string TERMINE = 'pg_01JFQ9TERM0000000000000000';
    private const string KURS = 'pg_01JFQ9BR0T0000000000000000';
    private const string KURS_FILE = 'content/termine/brotbackkurs/page.json';
    private const string HER = 'se_01JFQA0HER0000000000000000';
    private const string ZTS = 'se_01JFQA0ZTS0000000000000000';
    private const string TXT = 'se_01JFQA0TXT0000000000000000';
    private const string MO_FR = 'it_01JFQA0Z1T0000000000000000';
    private const string SO = 'it_01JFQA0Z2T0000000000000000';
    private const string HINWEIS = 'em_01JFQA0H1NWE1S000000000000';

    private const array NOTHING = ['orphaned' => [], 'missing' => [], 'stale' => [], 'orphanedTranslations' => [], 'pending' => []];

    protected function setUp(): void
    {
        $this->setUpFixtureSite();
        [$exitCode, $stdout] = $this->leporello(['build']);
        self::assertSame(0, $exitCode, $stdout);
    }

    public function testAnUnchangedSchemaChangesNothing(): void
    {
        $this->assertDiff([]);
    }

    public function testARequiredPagesFieldIsMissingOncePerPage(): void
    {
        $this->editSchema(["Link::make('anmeldung'" => "\\Leporello\\Schema\\Pages::make('ziele', 'Ziele')->required(), Link::make('anmeldung'"]);
        $this->assertDiff(['missing' => [
            ['schema' => 'templates/termin/ziele', 'pages' => [self::at(self::KURS_FILE, self::KURS, 'ziele')]],
        ]]);
    }

    public function testItListsEachOrphanedFieldWithEveryPageThatHoldsIt(): void
    {
        $this->editSchema([
            "Text::make('untertitel', 'Untertitel')->help('Steht unter dem Titel.')->multiline()->maxLength(200),\n" => '',
            "Text::make('titel', 'Überschrift')->required()->maxLength(70),\n" => '',
            "Text::make('zeit', 'Uhrzeit')->help('Leer heißt geschlossen.'),\n" => '',
            "Link::make('ziel', 'Mehr dazu'),\n" => '',
            '$titel(),' => "Text::make('name', 'Name')->required(),",
        ]);

        $this->assertDiff(['orphaned' => [
            ['schema' => 'templates/abschnitte/title', 'pages' => [self::at(self::BACKSTUBE_FILE, self::BACKSTUBE, 'title')]],
            ['schema' => 'sectionTypes/hero/titel', 'pages' => [self::at(self::BACKSTUBE_FILE, self::BACKSTUBE, 'inhalt/' . self::HER . '/titel')]],
            ['schema' => 'sectionTypes/oeffnungszeiten/zeiten/zeit', 'pages' => [
                self::at(self::BACKSTUBE_FILE, self::BACKSTUBE, 'inhalt/' . self::ZTS . '/zeiten/' . self::MO_FR . '/zeit'),
                self::at(self::BACKSTUBE_FILE, self::BACKSTUBE, 'inhalt/' . self::ZTS . '/zeiten/' . self::SO . '/zeit'),
            ]],
            ['schema' => 'embeds/hinweis/ziel', 'pages' => [self::at(self::BACKSTUBE_FILE, self::BACKSTUBE, 'inhalt/' . self::TXT . '/text/' . self::HINWEIS . '/ziel')]],
            ['schema' => 'templates/seite/title', 'pages' => [
                self::at('content/home/page.json', self::HOME, 'title'),
                self::at('content/kontakt/page.json', self::KONTAKT, 'title'),
                self::at('content/termine/page.json', self::TERMINE, 'title'),
            ]],
            ['schema' => 'templates/termin/title', 'pages' => [self::at(self::KURS_FILE, self::KURS, 'title')]],
            ['schema' => 'templates/termin/untertitel', 'pages' => [self::at(self::KURS_FILE, self::KURS, 'untertitel')]],
        ], 'missing' => [
            ['schema' => 'templates/abschnitte/name', 'pages' => [self::at(self::BACKSTUBE_FILE, self::BACKSTUBE, 'name')]],
            ['schema' => 'templates/seite/name', 'pages' => [
                self::at('content/home/page.json', self::HOME, 'name'),
                self::at('content/kontakt/page.json', self::KONTAKT, 'name'),
                self::at('content/termine/page.json', self::TERMINE, 'name'),
            ]],
            ['schema' => 'templates/termin/name', 'pages' => [self::at(self::KURS_FILE, self::KURS, 'name')]],
        ]]);
    }

    public function testASectionWhoseTypeLeavesTheKitAndAPageWhoseTemplateGoesAreOrphaned(): void
    {
        $this->writeTranslations(self::BACKSTUBE_FILE, ['inhalt/' . self::HER . '/titel' => 'Bread from the harbour']);
        // The Page's Translations go with it.
        $this->writeTranslations(self::KURS_FILE, ['untertitel' => 'Sourdough from scratch']);
        $this->editSchema([
            "->allow('hero', 'oeffnungszeiten', 'text')" => "->allow('oeffnungszeiten', 'text')",
            "SectionType::make('hero', 'Titelbild')" => "SectionType::make('banner', 'Titelbild')",
            "Template::make('termin', 'Termin')" => "Template::make('veranstaltung', 'Termin')",
        ]);

        $this->assertDiff(['orphaned' => [
            ['schema' => 'sectionTypes/hero', 'pages' => [self::at(self::BACKSTUBE_FILE, self::BACKSTUBE, 'inhalt/' . self::HER)]],
            ['schema' => 'templates/termin', 'pages' => [self::at(self::KURS_FILE, self::KURS, '$page')]],
        ], 'orphanedTranslations' => [
            ['schema' => 'sectionTypes/hero', 'message' => 'has nothing to translate: no Field of the Schema holds inhalt/' . self::HER, 'pages' => [
                self::at(self::BACKSTUBE_FILE, self::BACKSTUBE, 'inhalt/' . self::HER . '/titel', 'en'),
            ]],
        ]]);
    }

    public function testItListsEveryPageMissingAValueForANewlyRequiredField(): void
    {
        // Every Termin already has a Bild, and an already required Field left empty is check's to report.
        $this->writeField(self::KURS_FILE, 'title', null);
        $this->editSchema([
            "Text::make('zeit', 'Uhrzeit')->help('Leer heißt geschlossen.')" => "Text::make('zeit', 'Uhrzeit')->required()",
            "Text::make('titel', 'Überschrift'),\n" => "Text::make('titel', 'Überschrift')->required(),\n",
            "Number::make('plaetze', 'Plätze')," => "Number::make('plaetze', 'Plätze')->required(),",
            "Link::make('anmeldung', 'Anmeldung')," => "Link::make('anmeldung', 'Anmeldung'), Text::make('ort', 'Ort')->required(),",
        ]);

        $this->assertDiff(['missing' => [
            ['schema' => 'sectionTypes/oeffnungszeiten/zeiten/zeit', 'pages' => [
                self::at(self::BACKSTUBE_FILE, self::BACKSTUBE, 'inhalt/' . self::ZTS . '/zeiten/' . self::SO . '/zeit'),
            ]],
            ['schema' => 'templates/termin/ort', 'pages' => [self::at(self::KURS_FILE, self::KURS, 'ort')]],
        ]]);
    }

    public function testATypeChangeMakesTheFieldsTranslationsStaleAndARemovedFieldOrphansThem(): void
    {
        $this->writeTranslations(self::BACKSTUBE_FILE, [
            'title' => 'About the bakery',
            'inhalt/' . self::HER . '/titel' => 'Bread from the harbour',
            'inhalt/' . self::ZTS . '/titel' => 'Opening hours',
            'inhalt/' . self::ZTS . '/zeiten/' . self::MO_FR . '/tage' => 'Mon–Fri',
            'inhalt/' . self::ZTS . '/zeiten/' . self::MO_FR . '/zeit' => '7am–6pm',
        ]);
        $this->writeTranslations(self::KURS_FILE, ['untertitel' => 'Sourdough from scratch']);
        $this->editSchema([
            "Text::make('titel', 'Überschrift')->required()->maxLength(70)," => "RichText::make('titel', 'Überschrift')->required()->nodes('paragraph'),",
            "Text::make('tage', 'Tage')->required()," => "Select::make('tage', 'Tage')->options(werktags: 'Werktags'),",
            "Text::make('titel', 'Überschrift'),\n" => "Text::make('titel', 'Überschrift')->translatable(false),\n",
            "Text::make('untertitel', 'Untertitel')->help('Steht unter dem Titel.')->multiline()->maxLength(200),\n" => '',
        ]);

        $this->assertDiff([
            'orphaned' => [['schema' => 'templates/termin/untertitel', 'pages' => [self::at(self::KURS_FILE, self::KURS, 'untertitel')]]],
            'stale' => [
                ['schema' => 'sectionTypes/hero/titel', 'from' => 'text', 'to' => 'richtext', 'pages' => [
                    self::at(self::BACKSTUBE_FILE, self::BACKSTUBE, 'inhalt/' . self::HER . '/titel', 'en'),
                ]],
            ],
            'orphanedTranslations' => [
                ['schema' => 'sectionTypes/oeffnungszeiten/titel', 'message' => 'is not translatable', 'pages' => [
                    self::at(self::BACKSTUBE_FILE, self::BACKSTUBE, 'inhalt/' . self::ZTS . '/titel', 'en'),
                ]],
                ['schema' => 'sectionTypes/oeffnungszeiten/zeiten/tage', 'message' => 'is not translatable', 'pages' => [
                    self::at(self::BACKSTUBE_FILE, self::BACKSTUBE, 'inhalt/' . self::ZTS . '/zeiten/' . self::MO_FR . '/tage', 'en'),
                ]],
                ['schema' => 'templates/termin/untertitel', 'message' => 'is not a Field of the Template termin', 'pages' => [
                    self::at(self::KURS_FILE, self::KURS, 'untertitel', 'en'),
                ]],
            ],
        ]);
    }

    public function testDroppingALanguageOrphansEveryTranslationIntoItMediaFilesIncluded(): void
    {
        [$exitCode, $stdout] = $this->leporello(['media:import', __DIR__ . '/fixtures/media/foto.jpg']);
        self::assertSame(0, $exitCode, $stdout);
        $media = self::decode($stdout)['media'];
        self::assertIsString($media);
        $record = self::decode($this->read("media/$media/media.json"));
        $record['translations'] = ['en' => ['alt' => ['value' => 'Bread', 'source' => '0123456789abcdef']]];
        file_put_contents("$this->site/media/$media/media.json", json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        $this->writeTranslations(self::BACKSTUBE_FILE, ['title' => 'About the bakery', '$slug' => 'bakery']);
        $this->editSchema(["->languages('de', 'en')" => "->languages('de')"]);

        $this->assertDiff(['orphanedTranslations' => [
            ['schema' => 'languages', 'message' => 'the Site no longer translates into en', 'pages' => [
                self::at(self::BACKSTUBE_FILE, self::BACKSTUBE, 'title', 'en'),
                self::at(self::BACKSTUBE_FILE, self::BACKSTUBE, '$slug', 'en'),
                self::at("media/$media/media.json", $media, 'alt', 'en'),
            ]],
        ]]);
    }

    public function testItWritesNothing(): void
    {
        $this->writeTranslations(self::BACKSTUBE_FILE, ['title' => 'About the bakery']);
        @mkdir("$this->site/content/.changes/pending");
        file_put_contents("$this->site/content/.changes/pending/cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z.json", json_encode([
            'id' => 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z', 'status' => 'editing', 'format' => 2, 'author' => 'user:anna',
            'changes' => [['page' => self::KURS, 'field' => 'untertitel', 'before' => 'Sauerteig von Grund auf\nmit Anna aus der Backstube', 'after' => null]],
        ]));
        $this->editSchema(["Text::make('untertitel', 'Untertitel')->help('Steht unter dem Titel.')->multiline()->maxLength(200),\n" => '']);
        foreach (['log', 'tmp'] as $folder) {
            is_dir("$this->site/content/.changes/$folder") && self::removeTree("$this->site/content/.changes/$folder");
        }
        $before = $this->tree();

        [$exitCode, $stdout, $stderr] = $this->leporello(['schema:diff']);

        self::assertSame(0, $exitCode, $stdout . $stderr);
        self::assertSame('', $stderr);
        self::assertNotSame(self::NOTHING, self::decode($stdout));
        self::assertSame($before, $this->tree());
        self::assertSame([], array_intersect(['log', 'tmp'], scandir("$this->site/content/.changes") ?: []), 'No folder either.');
    }

    public function testWithoutABuiltSchemaThereIsNothingToCompareWith(): void
    {
        unlink("$this->site/build/schema.json");

        [$exitCode, $stdout] = $this->leporello(['schema:diff']);

        self::assertSame(1, $exitCode);
        self::assertSame(
            ['error' => 'build/schema.json is missing. schema:diff compares the Schema with the one of the last leporello build: build before you change the Schema.'],
            self::decode($stdout),
        );
    }

    public function testASchemaWithProblemsHasNoDiff(): void
    {
        $this->editSchema(["->tones('hell')\n            ->fields(\n                RichText" => "->tones('grell')\n            ->fields(\n                RichText"]);

        [$exitCode, $stdout] = $this->leporello(['schema:diff']);

        self::assertSame(1, $exitCode);
        self::assertSame(['schema' => [['path' => 'sectionTypes/text', 'message' => 'accepts the Tone grell, which the Site does not declare']]], self::decode($stdout));
    }

    /** @param array<string, mixed> $expected the lists that are not empty */
    private function assertDiff(array $expected): void
    {
        [$exitCode, $stdout, $stderr] = $this->leporello(['schema:diff']);

        self::assertSame('', $stderr);
        self::assertSame(array_replace(self::NOTHING, $expected), self::decode($stdout));
        self::assertSame(0, $exitCode);
    }

    /** @return array<string, string> */
    private static function at(string $file, string $page, string $field, ?string $lang = null): array
    {
        return ['file' => $file, 'page' => $page] + ($lang === null ? [] : ['lang' => $lang]) + ['field' => $field];
    }

    /** @param array<string, string> $replacements each must occur in the Schema */
    private function editSchema(array $replacements): void
    {
        $schema = $this->read('site/schema.php');
        foreach ($replacements as $from => $to) {
            self::assertStringContainsString($from, $schema);
            $schema = str_replace($from, $to, $schema);
        }
        file_put_contents("$this->site/site/schema.php", $schema);
    }

    private function writeField(string $file, string $field, mixed $value): void
    {
        $page = self::decode($this->read($file));
        self::assertIsArray($page['fields']);
        $page['fields'][$field] = $value;
        file_put_contents("$this->site/$file", json_encode($page, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    }

    /** @param array<string, string> $english English values by Translation path, each made from some German */
    private function writeTranslations(string $file, array $english): void
    {
        $page = self::decode($this->read($file));
        $page['translations'] = ['en' => array_map(static fn (string $value) => ['value' => $value, 'source' => '0123456789abcdef'], $english)];
        file_put_contents("$this->site/$file", json_encode($page, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    }

    /** @return array<string, string> every file in the Site by path, as its SHA-256 */
    private function tree(): array
    {
        $files = [];
        $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->site, \FilesystemIterator::SKIP_DOTS));
        foreach ($entries as $entry) {
            \assert($entry instanceof \SplFileInfo);
            $files[substr($entry->getPathname(), strlen($this->site))] = (string) hash_file('sha256', $entry->getPathname());
        }
        ksort($files);

        return $files;
    }
}
