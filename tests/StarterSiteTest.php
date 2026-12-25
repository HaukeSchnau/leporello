<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/** Seam 1: the starter Site in `starter/`, which every client Site begins from, under `check` and `build`. */
final class StarterSiteTest extends TestCase
{
    use FixtureSite;

    private const string HOME = 'pg_01MAC74CGMC8CQ4X2HYD3WR07T';
    private const string HERO = 'se_01MAC74CGMYGMCGGXXPRSWMTQF';
    private const string KURS = 'pg_01MAC74CGM9KQD1MBMR9VNNMZP';
    private const string KURS_BILD = 'se_01MAC74TRF7R5RVMPMSHA6MB0H';
    private const string LAIBE = 'md_01MAC74429WBEPBJ7T7Z6N2BE8';
    private const string TERMINE = 'pg_01MACDHR2TK6HD5G510KVG53DK';
    private const string TERMINE_REIHE = 'se_01MACDHR30B3D3EZRP4D433J8S';
    private const string TERMINE_LAIBE = 'it_01MACDHR30Q9VC03Q8PK9DZXDA';
    private const string SAMPLE_LAIBE = 'it_01MACD8PK9QWS4QRKKJACBVN22';

    protected static function siteFixture(): string
    {
        return dirname(__DIR__) . '/starter';
    }

    public function testCheckFindsNoProblemInTheStarterSiteWithPhpstanRunning(): void
    {
        [$exitCode, $stdout, $stderr] = $this->leporello(['check'], self::REAL_PHPSTAN);

        self::assertSame('', $stderr);
        self::assertSame(
            ['config' => [], 'schema' => [], 'phpstan' => [], 'content' => [], 'drift' => [], 'render' => [], 'clockReads' => [], 'pending' => [], 'stale' => []],
            self::decode($stdout),
        );
        self::assertSame(0, $exitCode);
    }

    public function testBuildWritesTheDumpClassesAndTheDesignWithoutAProblem(): void
    {
        [$exitCode, $stdout, $stderr] = $this->leporello(['build']);

        self::assertSame('', $stderr);
        self::assertSame(0, $exitCode, $stdout);
        $built = self::decode($stdout);
        self::assertSame(['schema', 'classes', 'phpstan', 'assets', 'tokens', 'css', 'stylesheet', 'search'], array_keys($built));
        self::assertStringContainsString('--accent: #b46029;', $this->read('build/tokens.css'));
        self::assertIsString($built['css']);
        $css = $this->read($built['css']);
        foreach (['fraunces', 'work-sans'] as $font) {
            self::assertMatchesRegularExpression("~url\(\"?$font\.[0-9a-f]{16}\.woff2\"?\)~", $css, "$font is self-hosted from the bundle");
        }
    }

    public function testRemovingTheHerosAltTextIsRefusedAndAHandEditFailsCheckWithItsPath(): void
    {
        $fields = self::decode($this->read('media/' . self::LAIBE . '/media.json'))['fields'];
        self::assertIsArray($fields);
        $alt = $fields['alt'];
        self::assertIsString($alt);
        $id = 'cs_01MAC74TRFA1TREM0VED000000';
        @mkdir("$this->site/content/.changes/pending");
        file_put_contents("$this->site/content/.changes/pending/$id.json", json_encode(
            ['id' => $id, 'status' => 'editing', 'format' => 2, 'author' => 'user:anna', 'changes' => [
                ['page' => self::LAIBE, 'field' => 'alt', 'lang' => 'de', 'before' => $alt, 'after' => null],
            ]],
            JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        ));
        [$exitCode, $stdout] = $this->leporello(['publish', $id]);

        // Publish refuses, naming each place that requires the alt text: a Section, and an item of a Section's list.
        self::assertSame(1, $exitCode, $stdout);
        self::assertSame([['page' => self::LAIBE, 'field' => 'alt', 'message' => 'is required where 3 places show this file', 'code' => 'altRequired', 'uses' => [
            ['page' => self::KURS, 'field' => 'inhalt/' . self::KURS_BILD . '/bild'],
            ['page' => self::HOME, 'field' => 'inhalt/' . self::HERO . '/bild'],
            ['page' => self::TERMINE, 'field' => 'inhalt/' . self::TERMINE_REIHE . '/bilder/' . self::TERMINE_LAIBE . '/bild'],
        ]]], self::decode($stdout)['problems']);

        // A hand edit gets past Publish, and check names every place.
        $record = self::decode($this->read('media/' . self::LAIBE . '/media.json'));
        self::assertIsArray($record['fields']);
        $record['fields']['alt'] = null;
        file_put_contents("$this->site/media/" . self::LAIBE . '/media.json', json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        [$exitCode, $stdout] = $this->leporello(['check']);

        self::assertSame(1, $exitCode, $stdout);
        $message = self::LAIBE . ' has no alt text, which this Field requires';
        self::assertSame([
            ['file' => 'content/home/page.json', 'page' => self::HOME, 'field' => 'inhalt/' . self::HERO . '/bild', 'message' => $message],
            ['file' => 'content/termine/brotbackkurs/page.json', 'page' => self::KURS, 'field' => 'inhalt/' . self::KURS_BILD . '/bild', 'message' => $message],
            ['file' => 'content/termine/page.json', 'page' => self::TERMINE, 'field' => 'inhalt/' . self::TERMINE_REIHE . '/bilder/' . self::TERMINE_LAIBE . '/bild', 'message' => $message],
            ['file' => 'site/sections/hero.sample.json', 'field' => 'bild', 'message' => $message],
            ['file' => 'site/sections/bildreihe.sample.json', 'field' => 'bilder/' . self::SAMPLE_LAIBE . '/bild', 'message' => $message],
        ], self::decode($stdout)['content']);
    }

    public function testCheckListsEveryProblemOfTheKitsSampleContentWithItsFileAndField(): void
    {
        unlink("$this->site/site/sections/faq.sample.json");
        $sample = "$this->site/site/sections/text.sample.json";
        $text = json_decode((string) file_get_contents($sample));
        self::assertInstanceOf(\stdClass::class, $text);
        $text->titel = str_repeat('Sauerteig ', 8);
        file_put_contents($sample, json_encode($text, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        file_put_contents("$this->site/site/sections/bild.sample.json", '{"bild": ');

        [$exitCode, $stdout] = $this->leporello(['check']);

        self::assertSame(1, $exitCode, $stdout);
        $content = self::decode($stdout)['content'];
        self::assertIsArray($content);
        self::assertIsArray($content[1]);
        // PHP 8.6 adds where the syntax breaks to json_decode's message.
        self::assertIsString($content[1]['message']);
        self::assertStringStartsWith('is not valid JSON: Syntax error', $content[1]['message']);
        $content[1]['message'] = 'is not valid JSON: Syntax error';
        self::assertSame([
            ['file' => 'site/sections/text.sample.json', 'field' => 'titel', 'message' => 'at most 70 characters, got 80'],
            ['file' => 'site/sections/bild.sample.json', 'message' => 'is not valid JSON: Syntax error'],
            ['file' => 'site/sections/faq.sample.json', 'message' => 'is missing; it holds the Fields of a faq Section for the Kit preview'],
        ], $content);
    }

    public function testCheckHoldsAZeitraumToItsShapeAndToTheStartersOwnValidation(): void
    {
        $home = self::decode($this->read('content/home/page.json'));
        $oeffnungszeiten = $this->section($home, 'oeffnungszeiten');
        $values = [
            ['von' => '2026-12-26', 'bis' => '2026-12-24', 'message' => 'ends before it starts'],
            ['von' => '2027-02-30', 'bis' => '2027-03-01', 'message' => 'von: 2027-02-30 is not a day of the calendar'],
            ['von' => '20.2.2027', 'bis' => '2027-02-21', 'message' => 'von: must match ^\\d{4}-\\d{2}-\\d{2}$, got "20.2.2027"'],
        ];
        $expected = [];
        foreach ($values as $i => ['von' => $von, 'bis' => $bis, 'message' => $message]) {
            $item = $this->item($home, $oeffnungszeiten, 'sonderzeiten', $i);
            $this->setItemField($home, $oeffnungszeiten, 'sonderzeiten', $i, 'zeitraum', ['von' => $von, 'bis' => $bis]);
            $expected[] = ['file' => 'content/home/page.json', 'page' => self::HOME, 'field' => "inhalt/$oeffnungszeiten/sonderzeiten/$item/zeitraum", 'message' => $message];
        }
        file_put_contents("$this->site/content/home/page.json", json_encode($home, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");

        [$exitCode, $stdout] = $this->leporello(['check']);

        self::assertSame(1, $exitCode, $stdout);
        self::assertSame($expected, self::decode($stdout)['content']);
    }

    /** The Site's zone is Europe/Berlin: 22:59 UTC on 26 December is 23:59 there, the last minute of Weihnachten. */
    public function testAZeitraumPrintsThroughItsRenderHelperAndLeavesThePageAfterItsLastDay(): void
    {
        $home = self::decode($this->read('content/home/page.json'));
        $field = 'inhalt/' . $this->section($home, 'oeffnungszeiten') . '/sonderzeiten/' . $this->item($home, $this->section($home, 'oeffnungszeiten'), 'sonderzeiten', 0) . '/zeitraum';

        self::assertSame(0, $this->leporello(['build'])[0]);
        [$exitCode, $stdout] = $this->leporello(['export'], ['LEPORELLO_TEST_NOW' => '2026-12-26T22:59:00Z']);

        self::assertSame(0, $exitCode, $stdout);
        $html = $this->read('public/index.html');
        self::assertStringContainsString("<span data-field=\"$field\">24.–26. Dezember 2026</span>", $html);
        self::assertStringContainsString('>31. Dezember 2026</span>', $html, 'A single day prints once.');
        self::assertStringContainsString('>1.–14. Februar 2027</span>', $html);
        self::assertSame('2026-12-26T23:00:00Z', self::decode($this->read('public/.export.json'))['wakeUp'], 'The end of Weihnachten is the next wake-up.');

        $this->setItemField($home, $this->section($home, 'oeffnungszeiten'), 'sonderzeiten', 2, 'zeitraum', ['von' => '2026-12-30', 'bis' => '2027-01-06']);
        file_put_contents("$this->site/content/home/page.json", json_encode($home, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
        [$exitCode, $stdout] = $this->leporello(['export'], ['LEPORELLO_TEST_NOW' => '2026-12-26T23:00:00Z']);

        self::assertSame(0, $exitCode, $stdout);
        $html = $this->read('public/index.html');
        self::assertStringNotContainsString($field, $html);
        self::assertStringNotContainsString('Weihnachten', $html);
        self::assertStringContainsString('>Silvester</strong>', $html);
        self::assertStringContainsString('>30. Dezember 2026 – 6. Januar 2027</span>', $html, 'A range across years names both.');
    }

    public function testCheckFlagsASampleThatNamesAMediaFileMissingFromTheLibrary(): void
    {
        $missing = 'md_01MAC74TRF0000000000000000';
        $sample = "$this->site/site/sections/bildreihe.sample.json";
        $bildreihe = json_decode((string) file_get_contents($sample));
        self::assertInstanceOf(\stdClass::class, $bildreihe);
        self::assertIsArray($bildreihe->bilder);
        self::assertInstanceOf(\stdClass::class, $bildreihe->bilder[1]);
        $item = $bildreihe->bilder[1]->id;
        self::assertIsString($item);
        $fields = $bildreihe->bilder[1]->fields;
        self::assertInstanceOf(\stdClass::class, $fields);
        $fields->bild = $missing;
        file_put_contents($sample, json_encode($bildreihe, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        [$exitCode, $stdout] = $this->leporello(['check']);

        self::assertSame(1, $exitCode, $stdout);
        self::assertSame(
            [['file' => 'site/sections/bildreihe.sample.json', 'field' => "bilder/$item/bild", 'message' => "references $missing, which is not in the media library"]],
            self::decode($stdout)['content'],
        );
    }

    /**
     * @param array<mixed> $page
     * @return string the ID of the Page's first Section of $type
     */
    private function section(array $page, string $type): string
    {
        self::assertIsArray($page['fields']);
        self::assertIsArray($page['fields']['inhalt']);
        foreach ($page['fields']['inhalt'] as $section) {
            self::assertIsArray($section);
            if ($section['type'] === $type) {
                self::assertIsString($section['id']);

                return $section['id'];
            }
        }
        self::fail("The Page has no $type Section.");
    }

    /**
     * @param array<mixed> $page
     * @return string the ID of the item at $index in the list $list of the Section $section
     */
    private function item(array $page, string $section, string $list, int $index): string
    {
        $id = $this->itemValue($page, $section, $list, $index)['id'];
        self::assertIsString($id);

        return $id;
    }

    /** @param array<mixed> $page */
    private function setItemField(array &$page, string $section, string $list, int $index, string $field, mixed $value): void
    {
        self::assertIsArray($page['fields']);
        self::assertIsArray($page['fields']['inhalt']);
        foreach ($page['fields']['inhalt'] as $i => $entry) {
            self::assertIsArray($entry);
            if ($entry['id'] === $section) {
                self::assertIsArray($entry['fields']);
                self::assertIsArray($entry['fields'][$list]);
                self::assertIsArray($entry['fields'][$list][$index]);
                self::assertIsArray($entry['fields'][$list][$index]['fields']);
                $entry['fields'][$list][$index]['fields'][$field] = $value;
                $page['fields']['inhalt'][$i] = $entry;
            }
        }
    }

    /**
     * @param array<mixed> $page
     * @return array<mixed>
     */
    private function itemValue(array $page, string $section, string $list, int $index): array
    {
        self::assertIsArray($page['fields']);
        self::assertIsArray($page['fields']['inhalt']);
        foreach ($page['fields']['inhalt'] as $entry) {
            self::assertIsArray($entry);
            if ($entry['id'] === $section) {
                self::assertIsArray($entry['fields']);
                self::assertIsArray($entry['fields'][$list]);
                self::assertIsArray($entry['fields'][$list][$index]);

                return $entry['fields'][$list][$index];
            }
        }
        self::fail("The Page has no Section $section.");
    }
}
