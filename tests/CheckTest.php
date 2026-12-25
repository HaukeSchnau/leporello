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
        [$exitCode, $stdout, $stderr] = $this->leporello(['check'], self::REAL_PHPSTAN);

        self::assertSame('', $stderr);
        self::assertSame(['config' => [], 'schema' => [], 'phpstan' => [], 'content' => [], 'drift' => [], 'render' => [], 'clockReads' => [], 'pending' => [], 'stale' => []], self::decode($stdout));
        self::assertSame(0, $exitCode);
        self::assertFileExists($this->site . '/build/schema.json');
    }

    public function testCheckReportsThePendingFilesThatDueSkips(): void
    {
        $pending = $this->site . '/content/.changes/pending';
        @mkdir($pending);
        $set = static fn (string $id, string $publishAt): string => json_encode([
            'id' => $id, 'status' => 'approved', 'format' => 2, 'author' => 'user:anna', 'publishAt' => $publishAt,
            'changes' => [['page' => 'pg_01JFQ9K0NTAKT0000000000000', 'field' => 'title', 'before' => 'Kontakt', 'after' => 'Neu']],
        ], JSON_THROW_ON_ERROR);
        file_put_contents("$pending/cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z.json", '{"id": "cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z", "status": ');
        file_put_contents("$pending/cs_01JFQ8M3XK7T9V2B5N4R6W8Y1A.json", $set('cs_01JFQ8M3XK7T9V2B5N4R6W8Y1A', 'morgen früh'));
        file_put_contents("$pending/cs_01JFQ8M3XK7T9V2B5N4R6W8Y2B.json", $set('cs_01JFQ8M3XK7T9V2B5N4R6W8Y2B', '2027-02-30T08:00:00Z'));
        file_put_contents("$pending/cs_01JFQ8M3XK7T9V2B5N4R6W8Y3C.json", $set('cs_01JFQ8M3XK7T9V2B5N4R6W8Y3C', '2027-12-24T08:00:00Z'));

        [$dueExit, $due] = $this->leporello(['due'], ['LEPORELLO_TEST_NOW' => '2027-12-01T00:00:00Z']);
        [$exitCode, $stdout] = $this->leporello(['check'], self::REAL_PHPSTAN);

        self::assertSame(0, $dueExit);
        self::assertSame(['applied' => [], 'nextWakeUp' => '2027-12-24T08:00:00Z'], self::decode($due), 'due skips them quietly.');
        self::assertSame(1, $exitCode);
        $problems = self::decode($stdout)['pending'];
        self::assertIsArray($problems);
        self::assertSame(
            [
                'content/.changes/pending/cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z.json',
                'content/.changes/pending/cs_01JFQ8M3XK7T9V2B5N4R6W8Y1A.json',
                'content/.changes/pending/cs_01JFQ8M3XK7T9V2B5N4R6W8Y2B.json',
            ],
            array_column($problems, 'file'),
            $stdout,
        );
        $messages = array_column($problems, 'message');
        self::assertIsString($messages[0]);
        self::assertStringContainsString('not valid JSON', $messages[0]);
        self::assertSame([
            'publishAt morgen früh is not a time such as 2027-12-20T00:00:00Z',
            'publishAt 2027-02-30T08:00:00Z is not a time such as 2027-12-20T00:00:00Z',
        ], array_slice($messages, 1));
    }

    public function testCheckReportsApprovedSetsThatDueCannotPublish(): void
    {
        $pending = $this->site . '/content/.changes/pending';
        @mkdir($pending, 0777, true);
        $set = static fn (string $id, string $after): string => json_encode([
            'id' => $id, 'status' => 'approved', 'format' => 2, 'author' => 'user:anna', 'publishAt' => '2027-12-24T07:00:00Z',
            'changes' => [['page' => 'pg_01JFQ9K0NTAKT0000000000000', 'field' => 'title', 'before' => 'Kontakt', 'after' => $after]],
        ], JSON_THROW_ON_ERROR);
        file_put_contents("$pending/cs_01JFQ8M3XK7T9V2B5N4R6W8Y4D.json", $set('cs_01JFQ8M3XK7T9V2B5N4R6W8Y4D', str_repeat('x', 71)));

        [$dueExit] = $this->leporello(['due'], ['LEPORELLO_TEST_NOW' => '2027-12-24T08:00:00Z']);
        [$exitCode, $stdout] = $this->leporello(['check'], ['LEPORELLO_TEST_NOW' => '2027-12-24T08:00:00Z', 'LEPORELLO_TEST_PHPSTAN' => 'skip']);

        self::assertSame([1, 1], [$dueExit, $exitCode], $stdout);
        self::assertSame([[
            'file' => 'content/.changes/pending/cs_01JFQ8M3XK7T9V2B5N4R6W8Y4D.json',
            'code' => 'overdue',
            'message' => 'was due at 2027-12-24T07:00:00Z, but due cannot publish it: title at most 70 characters, got 71',
        ]], self::decode($stdout)['pending']);

        file_put_contents("$pending/cs_01JFQ8M3XK7T9V2B5N4R6W8Y4D.json", $set('cs_01JFQ8M3XK7T9V2B5N4R6W8Y4D', 'Schreib uns'));
        [$exitCode, $stdout] = $this->leporello(['check'], ['LEPORELLO_TEST_NOW' => '2027-12-24T08:00:00Z', 'LEPORELLO_TEST_PHPSTAN' => 'skip']);
        self::assertSame([0, []], [$exitCode, self::decode($stdout)['pending']], 'A set due can still publish is no problem, though no one ran due yet.');
    }

    /** @return iterable<string, array{string, string}> the template line, and the clock read `check` names */
    public static function clockReads(): iterable
    {
        yield 'time()' => ['<?= time() ?>', 'time()'];
        yield 'date()' => ['<?= date("Y") ?>', 'date()'];
        yield 'a fully qualified call' => ['<?= \strtotime("tomorrow") ?>', 'strtotime()'];
        yield 'a call in another case' => ['<?= MicroTime(true) ?>', 'microtime()'];
        yield 'new DateTimeImmutable' => ['<?= (new \DateTimeImmutable())->format("Y") ?>', 'new DateTimeImmutable'];
        yield 'new DateTimeImmutable for a day counted from now' => ['<?= (new \DateTimeImmutable("tomorrow"))->format("Y") ?>', 'new DateTimeImmutable'];
        yield 'new DateTime for a time of today' => ['<?= (new \DateTime("10:00"))->format("c") ?>', 'new DateTime'];
        yield 'new DateTimeImmutable for now, spelled out' => ['<?= (new \DateTimeImmutable(null ?? "now"))->format("Y") ?>', 'new DateTimeImmutable'];
        yield 'new DateTimeImmutable for now, by name' => ['<?= (new \DateTimeImmutable(datetime: "now"))->format("Y") ?>', 'new DateTimeImmutable'];
        yield 'new DateTimeImmutable for now, in brackets' => ['<?= (new \DateTimeImmutable(("now")))->format("Y") ?>', 'new DateTimeImmutable'];
        yield 'new DateTimeImmutable for now, in a stored zone' => ['<?= (new \DateTimeImmutable("now", new \DateTimeZone($page->title->raw())))->format("Y") ?>', 'new DateTimeImmutable'];
        yield 'new DateTimeImmutable in a zone only' => ['<?= (new \DateTimeImmutable(timezone: new \DateTimeZone("UTC")))->format("Y") ?>', 'new DateTimeImmutable'];
        yield 'a static DateTime constructor' => ['<?= DateTime::createFromFormat("H:i", "10:00")->format("c") ?>', 'DateTime::'];
        yield 'the request time' => ['<?= $_SERVER["REQUEST_TIME"] ?>', 'REQUEST_TIME'];
    }

    #[DataProvider('clockReads')]
    public function testCheckFlagsATemplateThatReadsTheClockWithoutTheDateHelpers(string $line, string $read): void
    {
        $template = $this->read('site/templates/seite.php');
        file_put_contents($this->site . '/site/templates/seite.php', "$template<p>\n$line\n</p>\n");

        [$exitCode, $stdout, $stderr] = $this->leporello(['check'], self::REAL_PHPSTAN);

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
            // A moment the Content holds is no clock read.
            echo $format(new \DateTimeImmutable($page->title->raw() === '' ? '2027-02-14' : '2027-02-15'));
            echo $format(new DateTimeImmutable('2027-02-14 10:00', new \DateTimeZone('UTC')));
            ?>

            PHP);

        [$exitCode, $stdout] = $this->leporello(['check'], self::REAL_PHPSTAN);

        self::assertSame(['config' => [], 'schema' => [], 'phpstan' => [], 'content' => [], 'drift' => [], 'render' => [], 'clockReads' => [], 'pending' => [], 'stale' => []], self::decode($stdout));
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
            'plaetze' => 9_007_199_254_740_993,
            'kategorie' => 'konzert',
            'ausgebucht' => 'ja',
            'telefon' => 0,
            'email' => 'kurse at example.org',
            'farbe' => 'rot',
        ];
        $json = json_encode(
            ['format' => 2, 'id' => self::BAD, 'template' => 'termin', 'status' => 'listed', 'fields' => $fields],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        );
        mkdir($this->site . '/content/termine/kaputt');
        // A lone continuation byte: never valid UTF-8.
        file_put_contents($this->site . '/' . self::FILE, str_replace('@BAD_UTF8@', "Sauerteig \x80", $json) . "\n");

        [$exitCode, $stdout, $stderr] = $this->leporello(['check'], self::REAL_PHPSTAN);

        self::assertSame('', $stderr);
        self::assertSame(1, $exitCode);
        self::assertSame([
            $this->problem('title', 'at most 70 characters, got 75'),
            $this->problem('untertitel', 'is not valid UTF-8'),
            $this->problem('teaser', 'content[0]: heading level 1 is not allowed; allowed: 2, 3'),
            $this->problem('teaser', 'content[1].content[0].marks[0]: only http, https, mailto and tel links, or a pg_ or md_ ID with an optional #fragment, are allowed, got "javascript:alert(1)"'),
            $this->problem('bild', 'must be a media ID (md_ and a ULID), got "/media/brot.jpg"'),
            $this->problem('anmeldung', 'only http, https, mailto and tel links, or a pg_ or md_ ID with an optional #fragment, are allowed, got "javascript:alert(1)"'),
            $this->problem('start', 'is required'),
            $this->problem('ende', 'must be a date as YYYY-MM-DD, got "2027-02-30"'),
            $this->problem('preis', 'must be a number, got "49,50"'),
            $this->problem('plaetze', 'is too large, got 9007199254740993'),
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
            'id' => $id, 'status' => 'editing', 'format' => 2, 'author' => 'user:anna',
            'changes' => [['page' => 'pg_01JFQ9H0ME0000000000000000', 'field' => 'title', 'before' => 'Backstube Möwe – Brot & Kuchen', 'after' => 'Backstube Möwe']],
        ], JSON_THROW_ON_ERROR));
        self::assertSame(0, $this->leporello(['publish', $id])[0]);
        mkdir($this->site . '/content/termine/kaputt');
        file_put_contents($this->site . '/' . self::FILE, '{"format": 2,');

        [$exitCode, $stdout, $stderr] = $this->leporello(['check'], self::REAL_PHPSTAN);

        self::assertSame('', $stderr);
        self::assertSame(1, $exitCode);
        $output = self::decode($stdout);
        self::assertSame(['config', 'schema', 'phpstan', 'content', 'render', 'clockReads', 'pending', 'stale'], array_keys($output), 'drift needs every Page to parse, so it is left out until the Content is fixed');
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

