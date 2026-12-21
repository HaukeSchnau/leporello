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
        self::assertSame(['schema', 'classes', 'phpstan', 'tokens', 'css', 'stylesheet'], array_keys($built));
        self::assertStringContainsString('--accent: #b46029;', $this->read('build/tokens.css'));
        self::assertIsString($built['css']);
        $css = $this->read($built['css']);
        foreach (['fraunces', 'work-sans'] as $font) {
            self::assertMatchesRegularExpression("~url\(\"?$font\.[0-9a-f]{16}\.woff2\"?\)~", $css, "$font is self-hosted from the bundle");
        }
    }

    public function testRemovingTheHerosAltTextFailsCheckWithItsPath(): void
    {
        $fields = self::decode($this->read('media/' . self::LAIBE . '/media.json'))['fields'];
        self::assertIsArray($fields);
        $alt = $fields['alt'];
        self::assertIsString($alt);
        $id = 'cs_01MAC74TRFA1TREM0VED000000';
        @mkdir("$this->site/content/.changes/pending");
        file_put_contents("$this->site/content/.changes/pending/$id.json", json_encode(
            ['id' => $id, 'status' => 'editing', 'format' => 1, 'author' => 'user:anna', 'changes' => [
                ['page' => self::LAIBE, 'field' => 'alt', 'lang' => 'de', 'before' => $alt, 'after' => null],
            ]],
            JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        ));
        [$exitCode, $stdout] = $this->leporello(['publish', $id]);
        self::assertSame(0, $exitCode, $stdout);

        [$exitCode, $stdout] = $this->leporello(['check']);

        self::assertSame(1, $exitCode, $stdout);
        $message = self::LAIBE . ' has no alt text, which this Field requires';
        self::assertSame([
            ['file' => 'content/home/page.json', 'page' => self::HOME, 'field' => 'inhalt/' . self::HERO . '/bild', 'message' => $message],
            ['file' => 'content/termine/brotbackkurs/page.json', 'page' => self::KURS, 'field' => 'inhalt/' . self::KURS_BILD . '/bild', 'message' => $message],
            ['file' => 'site/sections/hero.sample.json', 'field' => 'bild', 'message' => $message],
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
}
