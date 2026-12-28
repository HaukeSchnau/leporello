<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/** Seam 1: `leporello build` against the fixture Site. */
final class BuildTest extends TestCase
{
    use FixtureSite;

    private const array TITLE = ['name' => 'title', 'type' => 'text', 'label' => 'Titel', 'required' => true, 'translatable' => true, 'maxLength' => 70];

    public function testBuildWritesTheSchemaDump(): void
    {
        [$exitCode, $stdout, $stderr] = $this->leporello(['build']);

        self::assertSame('', $stderr);
        self::assertSame(0, $exitCode);
        $output = self::decode($stdout);
        self::assertSame(
            ['schema' => 'build/schema.json', 'classes' => 'build/classes.php', 'phpstan' => 'build/phpstan.neon', 'assets' => 'build/assets.php', 'tokens' => 'build/tokens.css'],
            array_slice($output, 0, 5),
        );

        $dump = self::decode($this->read('build/schema.json'));
        self::assertSame(
            ['format', 'sourceLanguage', 'languages', 'tones', 'sectionTypes', 'embeds', 'fieldTypes', 'templates', 'forms'],
            array_keys($dump),
        );
        self::assertSame(1, $dump['format']);
        self::assertSame('de', $dump['sourceLanguage']);
        self::assertSame(['de', 'en'], $dump['languages']);
        self::assertSame(['seite', 'termin', 'abschnitte', 'angebot', 'artikel'], array_keys(self::array($dump['templates'])));
    }

    public function testBuildWritesATypedClassForEveryTemplateSectionTypeAndEmbed(): void
    {
        $this->leporello(['build']);
        $classes = $this->read('build/classes.php');

        preg_match_all('/^final readonly class (\w+) extends/m', $classes, $found);
        self::assertSame([
            'ZeitraumValue', 'HeroSection', 'OeffnungszeitenSectionZeitenItem', 'OeffnungszeitenSection', 'TextSection', 'ZitatSection',
            'HinweisEmbed', 'BildEmbed', 'KnopfEmbed', 'DownloadEmbed', 'SeitePage', 'TerminPage', 'AbschnittePage', 'AngebotPage', 'ArtikelPage',
        ], $found[1]);
    }

    public function testARebuildWithoutASchemaChangeWritesIdenticalFiles(): void
    {
        $files = ['build/schema.json', 'build/classes.php', 'build/assets.php', 'build/phpstan.neon'];
        $this->leporello(['build']);
        $first = array_map($this->read(...), $files);

        [$exitCode] = $this->leporello(['build']);

        self::assertSame(0, $exitCode);
        self::assertSame($first, array_map($this->read(...), $files));
    }

    public function testTheDumpCarriesEveryRuleOfEachCoreFieldType(): void
    {
        $this->leporello(['build']);

        self::assertSame([
            'label' => 'Termin',
            'fields' => [
                self::TITLE,
                ['name' => 'untertitel', 'type' => 'text', 'label' => 'Untertitel', 'help' => 'Steht unter dem Titel.', 'translatable' => true, 'maxLength' => 200, 'multiline' => true],
                ['name' => 'raum', 'type' => 'text', 'label' => 'Raum'],
                [
                    'name' => 'teaser', 'type' => 'richtext', 'label' => 'Kurztext', 'translatable' => true,
                    'marks' => ['bold', 'italic', 'link'], 'nodes' => ['paragraph', 'heading', 'bulletList'], 'headingLevels' => [2, 3], 'maxLength' => 280,
                ],
                ['name' => 'bild', 'type' => 'image', 'label' => 'Bild', 'required' => true],
                ['name' => 'anmeldung', 'type' => 'link', 'label' => 'Anmeldung'],
                ['name' => 'start', 'type' => 'date', 'label' => 'Beginn', 'required' => true, 'withTime' => true],
                ['name' => 'ende', 'type' => 'date', 'label' => 'Ende'],
                ['name' => 'einlass', 'type' => 'time', 'label' => 'Einlass'],
                ['name' => 'preis', 'type' => 'number', 'label' => 'Preis', 'decimals' => 2, 'unit' => '€'],
                ['name' => 'plaetze', 'type' => 'number', 'label' => 'Plätze'],
                [
                    'name' => 'kategorie', 'type' => 'select', 'label' => 'Kategorie',
                    'options' => [['value' => 'kurs', 'label' => 'Kurs'], ['value' => 'fest', 'label' => 'Fest'], ['value' => 'markt', 'label' => 'Markt']],
                ],
                ['name' => 'ausgebucht', 'type' => 'toggle', 'label' => 'Ausgebucht'],
                ['name' => 'telefon', 'type' => 'tel', 'label' => 'Telefon'],
                ['name' => 'email', 'type' => 'email', 'label' => 'E-Mail'],
            ],
        ], $this->template('termin'));
    }

    public function testTheDumpSaysWhatATemplateIsForAndWhichLinkTakesAWebsiteAlone(): void
    {
        $schema = "$this->site/site/schema.php";
        file_put_contents($schema, str_replace(
            ["Template::make('termin', 'Termin')", "Link::make('anmeldung', 'Anmeldung')"],
            ["Template::make('termin', 'Termin')->description('Kurse und Feste')", "Link::make('anmeldung', 'Anmeldung')->website()"],
            (string) file_get_contents($schema),
        ));

        $this->leporello(['build']);

        $template = $this->template('termin');
        self::assertSame('Kurse und Feste', $template['description']);
        self::assertContains(['name' => 'anmeldung', 'type' => 'link', 'label' => 'Anmeldung', 'website' => true], self::array($template['fields']));
    }

    public function testAPresetUsedTwiceDumpsAsTwoFullyConfiguredFields(): void
    {
        $this->leporello(['build']);

        self::assertSame(self::TITLE, self::array($this->template('seite')['fields'])[0]);
        self::assertSame(self::TITLE, self::array($this->template('termin')['fields'])[0]);
    }

    public function testTheDumpListsTonesSectionTypesEmbedsAndSectionsFields(): void
    {
        $this->leporello(['build']);
        $dump = self::decode($this->read('build/schema.json'));

        self::assertSame([
            'hell' => ['label' => 'Hell', 'tokens' => ['bg' => '#fffaf1', 'fg' => '#1e3a4c', 'muted' => '#76665a', 'accent' => '#b46029', 'onAccent' => '#ffffff', 'line' => '#e5d8c4']],
            'dunkel' => ['label' => 'Dunkel', 'tokens' => ['bg' => '#1e3a4c', 'fg' => '#f4ead9', 'muted' => '#b9c8d2', 'accent' => '#e2a46b', 'onAccent' => '#1e3a4c', 'line' => '#3b566a']],
        ], $dump['tones']);

        self::assertSame([
            'hero' => [
                'label' => 'Titelbild',
                'description' => 'Begrüßung mit Bild',
                'variants' => ['geteilt' => 'Bild daneben', 'schlicht' => 'Nur Text'],
                'tones' => ['hell', 'dunkel'],
                'fields' => [
                    ['name' => 'titel', 'type' => 'text', 'label' => 'Überschrift', 'required' => true, 'translatable' => true, 'maxLength' => 70],
                    ['name' => 'bild', 'type' => 'image', 'label' => 'Bild'],
                ],
            ],
            'oeffnungszeiten' => [
                'label' => 'Öffnungszeiten',
                'variants' => ['tabelle' => 'Tabelle'],
                'tones' => ['hell', 'dunkel'],
                'fields' => [
                    ['name' => 'titel', 'type' => 'text', 'label' => 'Überschrift', 'translatable' => true],
                    ['name' => 'zeiten', 'type' => 'list', 'label' => 'Zeiten', 'fields' => [
                        ['name' => 'tage', 'type' => 'text', 'label' => 'Tage', 'required' => true, 'translatable' => true],
                        ['name' => 'zeit', 'type' => 'text', 'label' => 'Uhrzeit', 'help' => 'Leer heißt geschlossen.', 'translatable' => true],
                    ]],
                ],
            ],
            'text' => [
                'label' => 'Text',
                'variants' => ['normal' => 'Normal', 'zentriert' => 'Zentriert'],
                'tones' => ['hell'],
                'fields' => [
                    [
                        'name' => 'text', 'type' => 'richtext', 'label' => 'Text', 'required' => true, 'translatable' => true,
                        'marks' => ['bold', 'link'], 'nodes' => ['paragraph', 'heading'], 'headingLevels' => [2, 3], 'embeds' => ['hinweis'],
                    ],
                ],
            ],
            'zitat' => [
                'label' => 'Zitat',
                'variants' => ['gross' => 'Groß'],
                'tones' => ['hell'],
                'fields' => [['name' => 'text', 'type' => 'text', 'label' => 'Zitat', 'required' => true, 'translatable' => true, 'multiline' => true]],
            ],
        ], $dump['sectionTypes']);

        self::assertSame([
            'hinweis' => [
                'label' => 'Hinweis',
                'fields' => [
                    ['name' => 'text', 'type' => 'text', 'label' => 'Text', 'required' => true, 'translatable' => true],
                    ['name' => 'ziel', 'type' => 'link', 'label' => 'Mehr dazu'],
                ],
            ],
            'bild' => [
                'label' => 'Bild',
                'fields' => [
                    ['name' => 'bild', 'type' => 'image', 'label' => 'Bild', 'required' => true],
                    ['name' => 'alt', 'type' => 'text', 'label' => 'Alternativtext', 'required' => true, 'translatable' => true],
                ],
            ],
            'knopf' => [
                'label' => 'Knopf',
                'fields' => [
                    ['name' => 'text', 'type' => 'text', 'label' => 'Beschriftung', 'required' => true, 'translatable' => true],
                    ['name' => 'ziel', 'type' => 'link', 'label' => 'Führt zu', 'required' => true],
                ],
            ],
            'download' => [
                'label' => 'Download',
                'fields' => [
                    ['name' => 'text', 'type' => 'text', 'label' => 'Beschriftung', 'required' => true, 'translatable' => true],
                    ['name' => 'datei', 'type' => 'link', 'label' => 'Datei', 'required' => true],
                ],
            ],
        ], $dump['embeds']);

        self::assertSame(
            ['name' => 'inhalt', 'type' => 'sections', 'label' => 'Inhalt', 'required' => true, 'allow' => ['hero', 'oeffnungszeiten', 'text']],
            self::array($this->template('abschnitte')['fields'])[1],
        );
    }

    /** @return array<mixed> the Template's entry in the dump */
    private function template(string $name): array
    {
        return self::array(self::array(self::decode($this->read('build/schema.json'))['templates'])[$name]);
    }

    /** @return array<mixed> */
    private static function array(mixed $value): array
    {
        self::assertIsArray($value);

        return $value;
    }
}
