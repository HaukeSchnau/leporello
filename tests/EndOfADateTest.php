<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/** Seam 1: a date that ends what another begins never lies before it, for `check` and Publish. */
final class EndOfADateTest extends TestCase
{
    use FixtureSite {
        setUp as private setUpSite;
    }

    private const string KURS = 'pg_01JFQ9BR0T0000000000000000';
    private const string FILE = 'content/termine/brotbackkurs/page.json';

    protected function setUp(): void
    {
        $this->setUpSite();
        $schema = "$this->site/site/schema.php";
        $php = (string) file_get_contents($schema);
        file_put_contents($schema, str_replace(
            "Date::make('start', 'Beginn')->required()->withTime(),\n            Date::make('ende', 'Ende'),",
            "Date::make('start', 'Beginn')->required()->withTime(optional: true),\n            Date::make('ende', 'Ende')->withTime(optional: true)->after('start'),",
            $php,
            $count,
        ));
        self::assertSame(1, $count);
    }

    public function testADayWithoutATimeLastsAllDay(): void
    {
        foreach ([
            ['2027-02-14T10:00', '2027-02-14T12:00', true],
            ['2027-02-14T10:00', '2027-02-14T10:00', true],
            ['2027-02-14T10:00', '2027-02-14', true],
            ['2027-02-14', '2027-02-14T09:00', true],
            ['2027-02-14', '2027-02-16', true],
            ['2027-02-14T10:00', null, true],
            ['2027-02-14T10:00', '2027-02-14T09:59', false],
            ['2027-02-14T10:00', '1800-02-14T18:00', false],
            ['2027-02-14', '2027-02-13', false],
        ] as [$start, $end, $isFine]) {
            $this->kurs($start, $end);
            $expected = $isFine ? [] : [['field' => 'ende', 'message' => "lies before start, which is $start"]];
            self::assertSame($expected, $this->contentProblems(), "$start to " . ($end ?? 'nothing'));
        }
    }

    public function testAStartThatMovesPastItsEndDoesNotGoOnline(): void
    {
        $this->kurs('2027-02-14T10:00', '2027-02-14T12:00');

        $answer = $this->publish('start', '2027-02-14T10:00', '2027-02-15T10:00');

        self::assertSame('invalid', $answer['result']);
        self::assertStringContainsString('lies before start', (string) json_encode($answer));
        self::assertSame('live', $this->publish('start', '2027-02-14T10:00', '2027-02-14T11:00')['result']);
    }

    private function kurs(string $start, ?string $end): void
    {
        $page = json_decode($this->read(self::FILE), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($page);
        self::assertIsArray($page['fields']);
        $page['fields'] = ['start' => $start, 'ende' => $end] + $page['fields'];
        file_put_contents("$this->site/" . self::FILE, json_encode($page, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
    }

    /** @return list<array{field: mixed, message: mixed}> what `check` says of the Content */
    private function contentProblems(): array
    {
        $found = self::decode($this->leporello(['check'], ['LEPORELLO_TEST_PHPSTAN' => 'skip'])[1])['content'] ?? null;
        self::assertIsArray($found);

        return array_map(static function (mixed $problem): array {
            self::assertIsArray($problem);

            return ['field' => $problem['field'] ?? null, 'message' => $problem['message'] ?? null];
        }, array_values($found));
    }

    /** @return array<mixed> what `leporello publish` answers for one change */
    private function publish(string $field, string $before, string $after): array
    {
        $id = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z';
        @mkdir("$this->site/content/.changes/pending", 0777, true);
        file_put_contents("$this->site/content/.changes/pending/$id.json", json_encode([
            'id' => $id, 'status' => 'approved', 'format' => 2, 'author' => 'user:ben',
            'changes' => [['page' => self::KURS, 'field' => $field, 'before' => $before, 'after' => $after]],
        ], JSON_THROW_ON_ERROR));

        return self::decode($this->leporello(['publish', $id])[1]);
    }
}
