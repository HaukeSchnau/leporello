<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/** Seam 1: `leporello check` renders every Page as a smoke test, and runs PHPStan on Section templates. */
final class RenderCheckTest extends TestCase
{
    use FixtureSite;

    private const string PAGE = 'pg_01JFQ9ABSCHN1TTE0000000000';
    private const string FILE = 'content/backstube/page.json';
    private const string ZTS = 'se_01JFQA0ZTS0000000000000000';

    public function testCheckReportsAThrowingSectionTemplateWithThePageAndTheSection(): void
    {
        file_put_contents("$this->site/site/sections/oeffnungszeiten.php", "<?php /** @var \\Site\\OeffnungszeitenSection \$section */ ?>\n<?php throw new RuntimeException('Die Zeiten fehlen.');\n");

        [$exitCode, $stdout, $stderr] = $this->leporello(['check']);

        self::assertSame('', $stderr);
        self::assertSame(1, $exitCode);
        self::assertSame([
            ['file' => self::FILE, 'page' => self::PAGE, 'field' => 'inhalt/' . self::ZTS, 'message' => 'site/sections/oeffnungszeiten.php:2: Die Zeiten fehlen.'],
            // Once per Section type, however many of its Variants and Tones throw.
            ['file' => 'site/sections/oeffnungszeiten.sample.json', 'message' => 'in the Kit preview as Öffnungszeiten · Tabelle · Hell: site/sections/oeffnungszeiten.php:2: Die Zeiten fehlen.'],
        ], self::decode($stdout)['render']);
    }

    public function testCheckRendersTheKitPreviewFromEachSectionTypesSampleContent(): void
    {
        file_put_contents("$this->site/site/sections/zitat.php", "<?php /** @var \\Site\\ZitatSection \$section */ ?>\n<?php if (\$section->tone === \\Site\\Tone::Hell) { throw new RuntimeException('Zu hell.'); } ?>\n");

        [$exitCode, $stdout] = $this->leporello(['check']);

        self::assertSame(1, $exitCode, $stdout);
        self::assertSame([
            ['file' => 'site/sections/zitat.sample.json', 'message' => 'in the Kit preview as Zitat · Groß · Hell: site/sections/zitat.php:2: Zu hell.'],
        ], self::decode($stdout)['render'], 'No Page holds a zitat Section, so only the Kit renders one.');
    }

    public function testCheckRendersDraftsAndEveryLanguageAPageExistsIn(): void
    {
        file_put_contents("$this->site/site/templates/seite.php", "<?php /** @var \\Site\\SeitePage \$page */ ?>\n<?php if (\$page->lang() === 'en') { throw new RuntimeException('No English yet.'); } ?>\n");
        $kontakt = "$this->site/content/kontakt/page.json";
        $page = self::decode((string) file_get_contents($kontakt));
        $page['status'] = 'draft';
        $page['translations'] = ['en' => ['title' => ['value' => 'Contact', 'source' => substr(hash('sha256', '"Kontakt"'), 0, 16)]]];
        file_put_contents($kontakt, json_encode($page, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");

        [$exitCode, $stdout] = $this->leporello(['check']);

        self::assertSame(1, $exitCode);
        self::assertSame([
            ['file' => 'content/kontakt/page.json', 'page' => 'pg_01JFQ9K0NTAKT0000000000000', 'lang' => 'en', 'message' => 'site/templates/seite.php:2: No English yet.'],
        ], self::decode($stdout)['render']);
    }

    public function testCheckRendersEachTemplateAsANewPageStarts(): void
    {
        // Every stored event has its date, and a new one doesn't have it yet.
        file_put_contents("$this->site/site/templates/termin.php", "<?php /** @var \\Site\\TerminPage \$page */ ?>\n<p><?= DateTimeImmutable::createFromFormat('Y-m-d\\TH:i', \$page->start->raw())->format('d.m.') ?></p>\n");

        [$exitCode, $stdout] = $this->leporello(['check']);

        self::assertSame(1, $exitCode, $stdout);
        self::assertSame([
            ['file' => 'site/templates/termin.php', 'message' => 'on a new Page: site/templates/termin.php:2: Call to a member function format() on false'],
        ], self::decode($stdout)['render']);
    }

    public function testCheckGivesTheNewPageItsDefaults(): void
    {
        $schema = "$this->site/site/schema.php";
        file_put_contents($schema, str_replace("Date::make('start', 'Beginn')->required()->withTime()", "Date::make('start', 'Beginn')->required()->withTime()->default('today')", (string) file_get_contents($schema)));
        file_put_contents("$this->site/site/templates/termin.php", "<?php /** @var \\Site\\TerminPage \$page */ ?>\n<p><?= explode('-', \$page->start->raw())[1] ?></p>\n");

        [$exitCode, $stdout] = $this->leporello(['check']);

        self::assertSame([], self::decode($stdout)['render']);
        self::assertSame(0, $exitCode, $stdout);
    }

    public function testCheckMakesNoNewPageOfATemplateWhoseOnePageIsThere(): void
    {
        $schema = "$this->site/site/schema.php";
        file_put_contents($schema, str_replace("Template::make('termin', 'Termin')->fields(", "Template::make('termin', 'Termin')->once()->fields(", (string) file_get_contents($schema)));
        file_put_contents("$this->site/site/templates/termin.php", "<?php if (\$page->start->isEmpty()) { throw new RuntimeException('Ohne Beginn.'); } ?>\n");

        [$exitCode, $stdout] = $this->leporello(['check']);

        self::assertSame([], self::decode($stdout)['render'], 'The panel offers no second one.');
        self::assertSame(0, $exitCode, $stdout);
    }

    public function testASectionTemplateReadingAFieldItsTypeLacksFailsPhpstan(): void
    {
        file_put_contents(
            "$this->site/site/sections/hero.php",
            "<?php /** @var \\Site\\HeroSection \$section */ ?>\n<h2><?= \$section->titel ?></h2>\n<p><?= \$section->untertitel->raw() ?></p>\n",
        );

        [$exitCode, $stdout] = $this->leporello(['check'], self::REAL_PHPSTAN);

        self::assertSame(1, $exitCode);
        $phpstan = self::decode($stdout)['phpstan'];
        self::assertIsArray($phpstan);
        self::assertContains(['path' => 'site/sections/hero.php', 'line' => 3, 'message' => 'Access to an undefined property Site\HeroSection::$untertitel.'], $phpstan);
        foreach ($phpstan as $problem) {
            self::assertIsArray($problem);
            self::assertSame(3, $problem['line'], 'The Field the Section type has reads without a problem.');
        }
    }
}
