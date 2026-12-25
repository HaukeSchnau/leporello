<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Seam 1: a Page's place among its siblings, `sort` in its page.json and `$sort` in a Change set. */
final class PageOrderTest extends TestCase
{
    use FixtureSite;

    private const string BACKSTUBE = 'pg_01JFQ9ABSCHN1TTE0000000000';
    private const string KONTAKT = 'pg_01JFQ9K0NTAKT0000000000000';
    private const string KURS = 'pg_01JFQ9BR0T0000000000000000';
    private const string FILE = 'content/kontakt/page.json';
    private const string KURS_FILE = 'content/termine/brotbackkurs/page.json';
    private const string FIRST = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y01';
    private const string SECOND = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y02';
    private const string THIRD = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y03';

    public function testAPlaceIsWrittenAfterTheStatusAndTakingItBackRestoresTheBytes(): void
    {
        $before = $this->read(self::FILE);

        $this->publish(self::FIRST, [self::sort(self::KONTAKT, null, 2)]);

        self::assertSame(str_replace("\"status\": \"listed\",\n", "\"status\": \"listed\",\n    \"sort\": 2,\n", $before), $this->read(self::FILE));
        self::assertSame([], $this->check()['drift']);

        $this->publish(self::SECOND, [self::sort(self::KONTAKT, 2, null)]);
        self::assertSame($before, $this->read(self::FILE));
    }

    public function testAPlaceThatMovedSinceConflicts(): void
    {
        $this->publish(self::FIRST, [self::sort(self::KONTAKT, null, 2)]);
        $page = $this->read(self::FILE);

        [$exitCode, $answer] = $this->publishes(self::SECOND, [self::sort(self::KONTAKT, null, 1)]);

        self::assertSame(1, $exitCode);
        self::assertSame(['result' => 'conflicted', 'id' => self::SECOND, 'conflicts' => [['page' => self::KONTAKT, 'field' => '$sort', 'now' => 2]]], $answer);
        self::assertSame($page, $this->read(self::FILE));
    }

    /** @return array<string, array{mixed}> */
    public static function noPlaces(): array
    {
        return ['zero' => [0], 'a text' => ['1'], 'a fraction' => [1.5]];
    }

    #[DataProvider('noPlaces')]
    public function testAPlaceIsAWholeNumberFromOne(mixed $sort): void
    {
        $page = $this->read(self::FILE);

        [$exitCode, $answer] = $this->publishes(self::FIRST, [self::sort(self::KONTAKT, null, $sort)]);

        self::assertSame(1, $exitCode);
        self::assertSame(['result' => 'invalid', 'id' => self::FIRST, 'problems' => [['page' => self::KONTAKT, 'field' => '$sort', 'message' => 'must be a whole number from 1, or null', 'code' => 'invalidValue']]], $answer);
        self::assertSame($page, $this->read(self::FILE));

        file_put_contents("$this->site/" . self::FILE, str_replace('"status": "listed",', '"status": "listed", "sort": ' . json_encode($sort) . ',', $page));
        self::assertContains(['file' => self::FILE, 'message' => self::FILE . ': sort must be a whole number from 1.'], self::list($this->check()['content']));
    }

    public function testAPlaceHasNoTranslation(): void
    {
        [$exitCode, $answer] = $this->publishes(self::FIRST, [['lang' => 'en'] + self::sort(self::KONTAKT, null, 1)]);

        self::assertSame([1, 'invalid'], [$exitCode, $answer['result']]);
    }

    public function testAnOrderCanBeScheduledWithAnEnd(): void
    {
        $before = $this->read(self::FILE);
        $this->pending(self::FIRST, [self::sort(self::KONTAKT, null, 1), self::sort(self::BACKSTUBE, null, 2)], ['status' => 'approved', 'publishAt' => '2027-12-20T00:00:00Z', 'revertAt' => '2028-01-02T00:00:00Z']);

        self::assertSame(0, $this->leporello(['due'], ['LEPORELLO_TEST_NOW' => '2027-12-20T00:00:00Z'])[0]);
        self::assertSame(1, self::decode($this->read(self::FILE))['sort']);

        self::assertSame(0, $this->leporello(['due'], ['LEPORELLO_TEST_NOW' => '2028-01-02T00:00:00Z'])[0]);
        self::assertSame($before, $this->read(self::FILE));
    }

    public function testAMoveToAnotherFolderEndsThePlaceAndItsRevertBringsItBack(): void
    {
        $this->publish(self::FIRST, [self::sort(self::KURS, null, 3)]);
        $before = $this->read(self::KURS_FILE);
        $move = ['page' => self::KURS, 'field' => '$path', 'before' => 'termine/brotbackkurs', 'after' => 'kontakt/brotbackkurs'];

        $this->pending(self::SECOND, [$move], ['status' => 'approved', 'publishAt' => '2027-12-20T00:00:00Z', 'revertAt' => '2028-01-02T00:00:00Z']);
        $this->leporello(['due'], ['LEPORELLO_TEST_NOW' => '2027-12-20T00:00:00Z']);

        self::assertArrayNotHasKey('sort', self::decode($this->read('content/kontakt/brotbackkurs/page.json')));
        self::assertSame([$move, self::sort(self::KURS, 3, null)], self::decode($this->read('content/.changes/log/0000/00000002.json'))['changes'], 'The log says so too.');
        self::assertSame([], $this->check()['drift']);

        $this->leporello(['due'], ['LEPORELLO_TEST_NOW' => '2028-01-02T00:00:00Z']);
        self::assertSame($before, $this->read(self::KURS_FILE));
    }

    public function testTheStepDownTakesEveryPlaceOutOfWhatIsPending(): void
    {
        $times = ['status' => 'approved', 'publishAt' => '2027-12-20T00:00:00Z', 'revertAt' => '2028-01-02T00:00:00Z'];
        $this->publish(self::FIRST, [self::sort(self::KURS, null, 3)]);
        $this->pending(self::SECOND, [['page' => self::KURS, 'field' => '$path', 'before' => 'termine/brotbackkurs', 'after' => 'kontakt/brotbackkurs']], $times);
        self::assertSame(0, $this->leporello(['due'], ['LEPORELLO_TEST_NOW' => '2027-12-20T00:00:00Z'])[0]);
        $this->pending(self::THIRD, [self::sort(self::KONTAKT, null, 1)], $times);

        [$exitCode, $stdout] = $this->leporello(['migrate', '1']);

        self::assertSame(0, $exitCode, $stdout);
        $end = 'rv_' . substr(self::SECOND, 3) . '.json';
        self::assertSame([$end], array_values(array_diff(scandir("$this->site/content/.changes/pending") ?: [], ['.', '..'])), 'An order alone has nothing left to do in a release without one.');
        self::assertSame([['page' => self::KURS, 'field' => '$path', 'before' => 'kontakt/brotbackkurs', 'after' => 'termine/brotbackkurs']], self::decode($this->read("content/.changes/pending/$end"))['changes']);
    }

    public function testANewSlugInTheSameFolderKeepsThePlace(): void
    {
        $this->publish(self::FIRST, [self::sort(self::KURS, null, 3)]);

        $this->publish(self::SECOND, [['page' => self::KURS, 'field' => '$path', 'before' => 'termine/brotbackkurs', 'after' => 'termine/backkurs']]);

        self::assertSame(3, self::decode($this->read('content/termine/backkurs/page.json'))['sort']);
    }

    public function testAPlaceChangedByHandIsDriftThatAdoptRecords(): void
    {
        $new = 'pg_01JFQ9NE000000000000000000';
        $this->publish(self::FIRST, [
            ['page' => $new, 'field' => '$page', 'before' => null, 'after' => ['format' => 2, 'id' => $new, 'template' => 'seite', 'status' => 'draft', 'fields' => ['title' => 'Neu']]],
            ['page' => $new, 'field' => '$path', 'before' => null, 'after' => 'neu'],
        ]);
        $this->publish(self::SECOND, [self::sort($new, null, 2), self::sort(self::KONTAKT, null, 1)]);
        self::assertSame([], $this->check()['drift'], 'The Page as it was created carries the place it got since.');

        file_put_contents("$this->site/" . self::FILE, str_replace('"sort": 1', '"sort": 7', $this->read(self::FILE)));

        self::assertSame([['$sort', 7, 1]], array_map(static fn (mixed $drift): array => is_array($drift) ? [$drift['field'], $drift['now'], $drift['after']] : [], self::list($this->check()['drift'])));
        self::assertSame(0, $this->leporello(['adopt'])[0]);
        self::assertSame([], $this->check()['drift']);
    }

    public function testRedactTakesNoPlaceForAField(): void
    {
        $this->publish(self::FIRST, [self::sort(self::KONTAKT, null, 2)]);

        [$exitCode, $stdout] = $this->leporello(['redact', self::KONTAKT, '$sort', 'Löschantrag']);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('$sort is not a Field', $stdout);
        // An erasure elsewhere on the Page reads past the place.
        $this->publish(self::SECOND, [['page' => self::KONTAKT, 'field' => 'title', 'before' => 'Kontakt', 'after' => 'Anfahrt']]);
        [$exitCode, $stdout] = $this->leporello(['redact', self::KONTAKT, 'title', 'Löschantrag']);
        self::assertSame(0, $exitCode, $stdout);
    }

    /** @return array{page: string, field: '$sort', before: mixed, after: mixed} */
    private static function sort(string $page, mixed $before, mixed $after): array
    {
        return ['page' => $page, 'field' => '$sort', 'before' => $before, 'after' => $after];
    }

    /**
     * @param list<array<string, mixed>> $changes
     * @param array<string, string> $more
     */
    private function pending(string $id, array $changes, array $more = ['status' => 'editing']): void
    {
        @mkdir("$this->site/content/.changes/pending");
        file_put_contents("$this->site/content/.changes/pending/$id.json", json_encode(['id' => $id, ...$more, 'format' => 2, 'author' => 'user:anna', 'changes' => $changes], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    /**
     * @param list<array<string, mixed>> $changes
     * @return array{int, array<mixed>} the exit code and the answer
     */
    private function publishes(string $id, array $changes): array
    {
        $this->pending($id, $changes);
        [$exitCode, $stdout, $stderr] = $this->leporello(['publish', $id]);
        self::assertSame('', $stderr);

        return [$exitCode, self::decode($stdout)];
    }

    /** @param list<array<string, mixed>> $changes */
    private function publish(string $id, array $changes): void
    {
        [$exitCode, $answer] = $this->publishes($id, $changes);
        self::assertSame(0, $exitCode, (string) json_encode($answer));
    }

    /** @return array<mixed> */
    private function check(): array
    {
        return self::decode($this->leporello(['check'])[1]);
    }

    /** @return list<mixed> */
    private static function list(mixed $value): array
    {
        self::assertIsArray($value);

        return array_values($value);
    }
}
