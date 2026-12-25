<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Seam 1: a Kit sample names the moment and the Pages its Section shows, so the Kit preview never goes
 * stale. `check` finds a sample that leaves one out or gets one wrong.
 */
final class KitSampleTest extends TestCase
{
    use FixtureSite;

    private const string TERMINE = 'site/sections/termine.sample.json';

    protected static function siteFixture(): string
    {
        return dirname(__DIR__) . '/starter';
    }

    public function testASampleOfASectionThatReadsTheClockOrListsPagesNeedsAMomentAndPages(): void
    {
        $this->changeSample('site/sections/oeffnungszeiten.sample.json', static function (\stdClass $sample): void {
            unset($sample->{'$now'});
        });
        $this->changeSample(self::TERMINE, static function (\stdClass $sample): void {
            unset($sample->{'$pages'});
        });

        [$exitCode, $stdout] = $this->leporello(['check']);

        self::assertSame(1, $exitCode, $stdout);
        self::assertSame([
            ['file' => 'site/sections/oeffnungszeiten.sample.json', 'message' => 'in the Kit preview as Öffnungszeiten · Tabelle · Hell: reads the clock, so the sample needs $now, the moment it shows the Section at, such as "2027-02-01T09:00"'],
            ['file' => self::TERMINE, 'message' => 'in the Kit preview as Termine · Liste · Hell: lists the Pages of termin, so the sample needs some in $pages, each as its page.json holds it'],
        ], self::decode($stdout)['render']);
    }

    public function testASectionInTheKitStandsOnAnEmptyPageWithTheSamplesPagesBelowIt(): void
    {
        file_put_contents("$this->site/site/sections/termine.php", <<<'PHP'
            <?php /** @var \Leporello\Render\PageView $page */ /** @var \Leporello\Render\Dates $dates */ $dates->year(); ?>
            <?php if (!$page->title()->isEmpty() || $page->parent() !== null) { throw new \RuntimeException('not on a Page'); } ?>
            <?php throw new \RuntimeException(implode(', ', array_map(static fn (\Leporello\Render\PageView $below): string => $below->title()->raw(), $page->children()))); ?>
            PHP);

        [, $stdout] = $this->leporello(['check']);

        $sample = self::decode($this->read(self::TERMINE));
        self::assertIsArray($sample['$pages']);
        $titles = array_map(static fn (mixed $page): string => is_array($page) && is_array($page['fields']) && is_string($page['fields']['title']) ? $page['fields']['title'] : '', $sample['$pages']);
        self::assertContains(['file' => self::TERMINE, 'message' => 'in the Kit preview as Termine · Liste · Hell: site/sections/termine.php:3: ' . implode(', ', $titles)], (array) self::decode($stdout)['render'], $stdout);
    }

    public function testASamplesPagesAreCheckedAgainstTheirTemplateAndItsMomentMustBeOne(): void
    {
        $this->changeSample(self::TERMINE, static function (\stdClass $sample): void {
            $pages = $sample->{'$pages'};
            self::assertIsArray($pages);
            self::assertInstanceOf(\stdClass::class, $pages[0]);
            self::assertInstanceOf(\stdClass::class, $pages[1]);
            self::assertInstanceOf(\stdClass::class, $pages[0]->fields);
            $pages[0]->fields->start = '20.2.2027';
            $pages[1]->template = 'konzert';
        });
        $this->changeSample('site/sections/aktuelles.sample.json', static function (\stdClass $sample): void {
            $sample->{'$now'} = '2026-02-30T10:00';
        });

        [$exitCode, $stdout] = $this->leporello(['check']);

        self::assertSame(1, $exitCode, $stdout);
        self::assertSame([
            ['file' => 'site/sections/aktuelles.sample.json', 'message' => '$now must be a date and time as YYYY-MM-DDTHH:MM'],
            ['file' => self::TERMINE, 'field' => '$pages/pg_01MACD8PK90000000000000004/start', 'message' => 'must be a date as YYYY-MM-DDTHH:MM, got "20.2.2027"'],
            ['file' => self::TERMINE, 'field' => '$pages/pg_01MACD8PK90000000000000005', 'message' => 'uses the Template konzert, which the Schema does not declare'],
        ], self::decode($stdout)['content']);
    }

    /** @param \Closure(\stdClass): void $change */
    private function changeSample(string $file, \Closure $change): void
    {
        $sample = json_decode($this->read($file));
        self::assertInstanceOf(\stdClass::class, $sample);
        $change($sample);
        file_put_contents("$this->site/$file", json_encode($sample, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }
}
