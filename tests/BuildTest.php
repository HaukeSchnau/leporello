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
        self::assertSame(['schema' => 'build/schema.json'], self::decode($stdout));

        $dump = self::decode($this->read('build/schema.json'));
        self::assertSame(
            ['format', 'sourceLanguage', 'languages', 'tones', 'sectionTypes', 'templates'],
            array_keys($dump),
        );
        self::assertSame(1, $dump['format']);
        self::assertSame('de', $dump['sourceLanguage']);
        self::assertSame(['de', 'en'], $dump['languages']);
        self::assertSame(['seite', 'termin'], array_keys(self::array($dump['templates'])));
        self::assertStringContainsString('"tones": {}', $this->read('build/schema.json'), 'an empty map stays a JSON object');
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

    public function testAPresetUsedTwiceDumpsAsTwoFullyConfiguredFields(): void
    {
        $this->leporello(['build']);

        self::assertSame(self::TITLE, self::array($this->template('seite')['fields'])[0]);
        self::assertSame(self::TITLE, self::array($this->template('termin')['fields'])[0]);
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
