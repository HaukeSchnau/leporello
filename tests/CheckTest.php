<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Seam 1: `leporello check` against the fixture Site. */
final class CheckTest extends TestCase
{
    use FixtureSite;

    private const string BAD = 'pg_01JFQ9BAD00000000000000000';
    private const string FILE = 'content/termine/kaputt/page.json';

    public function testTheFixtureSiteIsClean(): void
    {
        [$exitCode, $stdout, $stderr] = $this->leporello(['check']);

        self::assertSame('', $stderr);
        self::assertSame(['schema' => [], 'phpstan' => [], 'content' => [], 'drift' => [], 'clockReads' => [], 'stale' => []], self::decode($stdout));
        self::assertSame(0, $exitCode);
        self::assertFileExists($this->site . '/build/schema.json');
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
            $slot = new class { public function time(): string { return 'date()'; } };
            echo $slot->time();
            $format = static fn (\DateTimeImmutable $at): string => $at->format('Y');
            echo $format($dates->now());
            ?>

            PHP);

        [$exitCode, $stdout] = $this->leporello(['check']);

        self::assertSame(['schema' => [], 'phpstan' => [], 'content' => [], 'drift' => [], 'clockReads' => [], 'stale' => []], self::decode($stdout));
        self::assertSame(0, $exitCode);
    }

    public function testCheckNamesEveryPlantedBadValueByItsFieldPath(): void
    {
        $fields = [
            'title' => str_repeat('Brot', 18) . 'xxx',
            'untertitel' => '@BAD_UTF8@',
            'teaser' => ['type' => 'doc', 'content' => [
                ['type' => 'heading', 'attrs' => ['level' => 1], 'content' => [['type' => 'text', 'text' => 'Brot']]],
                ['type' => 'paragraph', 'content' => [
                    ['type' => 'text', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'javascript:alert(1)']]], 'text' => 'hier'],
                ]],
            ]],
            'bild' => '/media/brot.jpg',
            'anmeldung' => 'javascript:alert(1)',
            'start' => null,
            'ende' => '2027-02-30',
            'einlass' => null,
            'preis' => '49,50',
            'plaetze' => 12,
            'kategorie' => 'konzert',
            'ausgebucht' => 'ja',
            'telefon' => 0,
            'email' => 'kurse at example.org',
            'farbe' => 'rot',
        ];
        $json = json_encode(
            ['format' => 1, 'id' => self::BAD, 'template' => 'termin', 'status' => 'listed', 'fields' => $fields],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        );
        mkdir($this->site . '/content/termine/kaputt');
        // A lone continuation byte: never valid UTF-8.
        file_put_contents($this->site . '/' . self::FILE, str_replace('@BAD_UTF8@', "Sauerteig \x80", $json) . "\n");

        [$exitCode, $stdout, $stderr] = $this->leporello(['check']);

        self::assertSame('', $stderr);
        self::assertSame(1, $exitCode);
        self::assertSame([
            $this->problem('title', 'at most 70 characters, got 75'),
            $this->problem('untertitel', 'is not valid UTF-8'),
            $this->problem('raum', 'is missing; an empty value is stored as null'),
            $this->problem('teaser', 'content[0]: heading level 1 is not allowed; allowed: 2, 3'),
            $this->problem('teaser', 'content[1].content[0].marks[0]: only http, https, mailto and tel links, or a pg_ or md_ ID with an optional #fragment, are allowed, got "javascript:alert(1)"'),
            $this->problem('bild', 'must be a media ID (md_ and a ULID), got "/media/brot.jpg"'),
            $this->problem('anmeldung', 'only http, https, mailto and tel links, or a pg_ or md_ ID with an optional #fragment, are allowed, got "javascript:alert(1)"'),
            $this->problem('start', 'is required'),
            $this->problem('ende', 'must be a date as YYYY-MM-DD, got "2027-02-30"'),
            $this->problem('preis', 'must be a number, got "49,50"'),
            $this->problem('kategorie', 'must be one of kurs, fest, markt, got "konzert"'),
            $this->problem('ausgebucht', 'must be true or false, got "ja"'),
            $this->problem('telefon', 'must be a phone number, got 0'),
            $this->problem('email', 'must be an email address, got "kurse at example.org"'),
            $this->problem('farbe', 'is not a Field of the Template termin'),
        ], self::decode($stdout)['content']);
    }

    public function testAPageThatDoesNotParseIsReportedWhenTheLogHasEntries(): void
    {
        $id = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z';
        mkdir($this->site . '/content/.changes/pending');
        file_put_contents($this->site . "/content/.changes/pending/$id.json", json_encode([
            'id' => $id, 'status' => 'editing', 'format' => 1, 'author' => 'user:anna',
            'changes' => [['page' => 'pg_01JFQ9H0ME0000000000000000', 'field' => 'title', 'before' => 'Backstube Möwe – Brot & Kuchen', 'after' => 'Backstube Möwe']],
        ], JSON_THROW_ON_ERROR));
        self::assertSame(0, $this->leporello(['publish', $id])[0]);
        mkdir($this->site . '/content/termine/kaputt');
        file_put_contents($this->site . '/' . self::FILE, '{"format": 1,');

        [$exitCode, $stdout, $stderr] = $this->leporello(['check']);

        self::assertSame('', $stderr);
        self::assertSame(1, $exitCode);
        $output = self::decode($stdout);
        self::assertSame(['schema', 'phpstan', 'content', 'clockReads', 'stale'], array_keys($output), 'drift needs every Page to parse, so it is left out until the Content is fixed');
        self::assertIsArray($output['content']);
        self::assertCount(1, $output['content']);
        $problem = $output['content'][0];
        self::assertIsArray($problem);
        self::assertSame(self::FILE, $problem['file']);
        self::assertIsString($problem['message']);
        // PHP's own wording follows; newer versions add the location.
        self::assertStringStartsWith('is not valid JSON: Syntax error', $problem['message']);
    }

    /** @return array{file: string, page: string, field: string, message: string} */
    private function problem(string $field, string $message): array
    {
        return ['file' => self::FILE, 'page' => self::BAD, 'field' => $field, 'message' => $message];
    }
}

