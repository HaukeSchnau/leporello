<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Seam 1: a form is declared in the Schema with its own builder, and a Section type or an Embed
 * places it. The dump carries both, and `check` names each broken rule by its path.
 */
final class FormSchemaTest extends TestCase
{
    use FixtureSite;

    protected static function siteFixture(): string
    {
        return dirname(__DIR__) . '/starter';
    }

    public function testTheStartersKontaktFormIsInTheDumpAndValidates(): void
    {
        [$exitCode, $stdout] = $this->leporello(['build']);
        self::assertSame(0, $exitCode, $stdout);

        $dump = self::decode($this->read('build/schema.json'));
        self::assertSame([
            'kontakt' => [
                'label' => 'Kontaktformular',
                'recipient' => 'hallo@backstube-moewe.test',
                'retentionDays' => 30,
                'fields' => [
                    ['name' => 'name', 'type' => 'text', 'label' => 'Name', 'required' => true, 'maxLength' => 80],
                    ['name' => 'email', 'type' => 'email', 'label' => 'E-Mail', 'help' => 'Dorthin geht unsere Antwort.', 'required' => true],
                    ['name' => 'telefon', 'type' => 'tel', 'label' => 'Telefon'],
                    ['name' => 'nachricht', 'type' => 'text', 'label' => 'Nachricht', 'required' => true, 'maxLength' => 2000, 'multiline' => true],
                ],
                'translations' => [
                    'en' => [
                        'labels' => ['name' => 'Name', 'email' => 'Email', 'telefon' => 'Phone', 'nachricht' => 'Message'],
                        'help' => ['email' => 'We reply to this address.'],
                    ],
                ],
            ],
        ], $dump['forms']);
        self::assertIsArray($dump['sectionTypes']);
        self::assertIsArray($dump['sectionTypes']['kontakt']);
        self::assertSame('kontakt', $dump['sectionTypes']['kontakt']['form']);
        self::assertArrayNotHasKey('form', is_array($dump['sectionTypes']['hero']) ? $dump['sectionTypes']['hero'] : [], 'Only a type that places a form names one.');
        self::assertStringContainsString('@property-read \Leporello\Render\Form $form', $this->read('build/classes.php'));

        [$exitCode, $stdout] = $this->leporello(['check'], self::REAL_PHPSTAN);
        self::assertSame(0, $exitCode, $stdout);
        $report = self::decode($stdout);
        self::assertSame([], $report['schema']);
        self::assertSame([], $report['phpstan'], 'The kontakt template prints $section->form, which its typed class declares.');
    }

    /**
     * Each mistake is a replacement in the starter's `site/schema.php`.
     *
     * @return iterable<string, array{array<string, string>, list<array{path: string, message: string}>}>
     */
    public static function mistakes(): iterable
    {
        yield 'a Section type placing an undeclared form' => [
            ["->form('kontakt')" => "->form('anfrage')"],
            [['path' => 'sectionTypes/kontakt', 'message' => 'places the form anfrage, which the Site does not declare']],
        ];
        yield 'a form without a mailbox' => [
            ["->recipient('hallo@backstube-moewe.test')" => "->recipient('hallo')"],
            [['path' => 'forms/kontakt', 'message' => 'needs the mailbox its submissions go to: call recipient() with an email address']],
        ];
        yield 'a form keeping nothing' => [
            ['->retention(30)' => '->retention(0)'],
            [['path' => 'forms/kontakt', 'message' => 'keeps submissions for at least a day: call retention() with a number of days']],
        ];
        yield 'words in a language the Site lacks, and for a Field and an option the form lacks' => [
            ["->translate('en', labels: ['name' => 'Name', 'email' => 'Email', 'telefon' => 'Phone', 'nachricht' => 'Message'], help: ['email' => 'We reply to this address.'])" => "->translate('fr', labels: ['nom' => 'Nom'], options: ['name' => ['a' => 'A']])"],
            [
                ['path' => 'forms/kontakt', 'message' => 'is translated into fr, which the Site is not'],
                ['path' => 'forms/kontakt', 'message' => 'translates nom into fr, which is not one of its Fields'],
                ['path' => 'forms/kontakt/name', 'message' => 'translates a into fr, which is not one of its options'],
            ],
        ];
        yield 'its own words in a language the Site lacks, and empty ones' => [
            ['->retention(30)' => "->retention(30)->thanks('Danke!', fr: 'Merci !')->button(' ', en: '')"],
            [
                ['path' => 'forms/kontakt', 'message' => 'thanks() has words in fr, which the Site does not translate into'],
                ['path' => 'forms/kontakt', 'message' => "button() has no words; leave it out for Leporello's own"],
                ['path' => 'forms/kontakt', 'message' => "button() has no words in en; leave it out for Leporello's own"],
            ],
        ];
        yield 'a Field no visitor fills in' => [
            ["Tel::make('telefon', 'Telefon')," => "Image::make('telefon', 'Foto'),"],
            [['path' => 'forms/kontakt/telefon', 'message' => 'is not a Field a visitor fills in: a form takes text, email, tel, select and toggle Fields']],
        ];
        yield 'a Field taking the honeypot\'s name' => [
            ["Tel::make('telefon', 'Telefon')," => "Tel::make('website', 'Telefon'),"],
            [
                ['path' => 'forms/kontakt', 'message' => 'translates telefon into en, which is not one of its Fields'],
                ['path' => 'forms/kontakt/website', 'message' => "is the name of the form's trap for spam robots; choose another name"],
            ],
        ];
        yield 'a Field taking the name of the Section\'s form' => [
            ["Text::make('hinweis', 'Hinweis')->multiline()->maxLength(200),\n            ),\n        SectionType::make('zitat'" => "Text::make('hinweis', 'Hinweis')->multiline()->maxLength(200),\n                Text::make('form', 'Formular'),\n            ),\n        SectionType::make('zitat'"],
            [['path' => 'sectionTypes/kontakt/form', 'message' => "is the name of the Section's form; choose another name"]],
        ];
    }

    /**
     * @param array<string, string> $replace
     * @param list<array{path: string, message: string}> $problems
     */
    #[DataProvider('mistakes')]
    public function testCheckNamesEachFormMistakeByItsPath(array $replace, array $problems): void
    {
        $schema = $this->read('site/schema.php');
        foreach ($replace as $search => $replacement) {
            self::assertStringContainsString($search, $schema);
            $schema = str_replace($search, $replacement, $schema);
        }
        file_put_contents("$this->site/site/schema.php", $schema);

        [$exitCode, $stdout, $stderr] = $this->leporello(['check']);

        self::assertSame('', $stderr);
        self::assertSame(1, $exitCode);
        self::assertSame(['config' => [], 'schema' => $problems], self::decode($stdout));
    }
}
