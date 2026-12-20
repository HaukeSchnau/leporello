<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Seam 1: `leporello check` against the fixture Site. */
final class CheckTest extends TestCase
{
    use FixtureSite;

    public function testTheFixtureSiteIsClean(): void
    {
        [$exitCode, $stdout, $stderr] = $this->leporello(['check']);

        self::assertSame('', $stderr);
        self::assertSame(['drift' => [], 'clockReads' => []], self::decode($stdout));
        self::assertSame(0, $exitCode);
    }

    /** @return iterable<string, array{string, string}> the template line, and the clock read `check` names */
    public static function clockReads(): iterable
    {
        yield 'time()' => ['<?= time() ?>', 'time()'];
        yield 'date()' => ['<?= date("Y") ?>', 'date()'];
        yield 'a fully qualified call' => ['<?= \strtotime("tomorrow") ?>', 'strtotime()'];
        yield 'a call in another case' => ['<?= MicroTime(true) ?>', 'microtime()'];
        yield 'new DateTimeImmutable' => ['<?= (new \DateTimeImmutable())->format("Y") ?>', 'new DateTimeImmutable'];
        yield 'a static DateTime constructor' => ['<?= DateTime::createFromFormat("H:i", "10:00")->format("c") ?>', 'DateTime::'];
        yield 'the request time' => ['<?= $_SERVER["REQUEST_TIME"] ?>', 'REQUEST_TIME'];
    }

    #[DataProvider('clockReads')]
    public function testCheckFlagsATemplateThatReadsTheClockWithoutTheDateHelpers(string $line, string $read): void
    {
        $template = $this->read('site/templates/seite.php');
        file_put_contents($this->site . '/site/templates/seite.php', "$template<p>\n$line\n</p>\n");

        [$exitCode, $stdout, $stderr] = $this->leporello(['check']);

        self::assertSame('', $stderr);
        self::assertSame(1, $exitCode);
        $output = self::decode($stdout);
        self::assertSame([], $output['drift']);
        $problems = $output['clockReads'];
        self::assertIsArray($problems);
        self::assertCount(1, $problems, $stdout);
        self::assertIsArray($problems[0]);
        self::assertSame(['path', 'line', 'message'], array_keys($problems[0]));
        self::assertSame('site/templates/seite.php', $problems[0]['path']);
        self::assertSame(substr_count($template, "\n") + 2, $problems[0]['line']);
        self::assertIsString($problems[0]['message']);
        self::assertStringContainsString($read, $problems[0]['message']);
        self::assertStringContainsString('$dates', $problems[0]['message']);
    }

    public function testCheckIgnoresNamesThatOnlyLookLikeClockReads(): void
    {
        $template = $this->site . '/site/templates/seite.php';
        file_put_contents($template, file_get_contents($template) . <<<'PHP'
            <?php
            // time() in a comment, and "date()" in a string
            echo $page->title->time ?? 'date()';
            $format = static fn (\DateTimeImmutable $at): string => $at->format('Y');
            echo $format($dates->now());
            ?>

            PHP);

        [$exitCode, $stdout] = $this->leporello(['check']);

        self::assertSame(['drift' => [], 'clockReads' => []], self::decode($stdout));
        self::assertSame(0, $exitCode);
    }
}
