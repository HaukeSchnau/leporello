<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Seam 1: the step from format 2 back to 1, which a rollback to 0.1.0 runs, and the way forward again.
 * What 0.1.0 can read is written down here, since that release never changes any more.
 */
final class RollbackTest extends TestCase
{
    use CrashHarness;
    use DeclaresSiteFields;
    use FixtureSite {
        setUp as private setUpFixtureSite;
        tearDown as private tearDownFixtureSite;
    }

    private const string KONTAKT = 'pg_01JFQ9K0NTAKT0000000000000';
    private const string BACKSTUBE = 'pg_01JFQ9ABSCHN1TTE0000000000';
    private const string HOME = 'pg_01JFQ9H0ME0000000000000000';
    private const string KURS = 'pg_01JFQ9BR0T0000000000000000';

    /** The keys of a page.json that 0.1.0 reads. It refuses a Page with any other. */
    private const array KEYS = ['format', 'id', 'template', 'status', 'fields', 'translations'];

    protected function setUp(): void
    {
        $this->setUpFixtureSite();
        self::declareSiteFields($this->site);
        mkdir("$this->site/content/.changes/pending");
    }

    protected function tearDown(): void
    {
        $this->tearDownFixtureSite();
        $this->removeSnapshots();
    }

    public function testTheLogStaysReadableToTheFirstReleaseWhateverHappenedToASortedPage(): void
    {
        $this->publish(1, [[self::KONTAKT, '$sort', null, 1], [self::BACKSTUBE, '$sort', null, 2]]);
        $this->publish(2, [[self::BACKSTUBE, '$status', 'listed', 'draft']]);
        $kontakt = json_decode($this->read('content/kontakt/page.json'));
        $this->publish(3, [[self::KONTAKT, '$page', $kontakt, null], [self::KONTAKT, '$path', 'kontakt', null]]);
        $this->publish(4, [[self::KONTAKT, '$page', null, $kontakt], [self::KONTAKT, '$path', null, 'kontakt']]);
        self::assertSame(1, self::decode($this->read('content/kontakt/page.json'))['sort']);

        $this->migrate(1);

        $pages = $own = 0;
        foreach (glob("$this->site/content/.changes/log/*/*.json") ?: [] as $file) {
            foreach (self::list(self::decode((string) file_get_contents($file))['changes']) as $change) {
                self::assertIsArray($change);
                foreach ($change['field'] === '$page' ? ['before', 'after'] : [] as $side) {
                    self::assertSame([], array_diff(array_keys(self::list($change[$side] ?? [])), self::KEYS), basename($file) . " $side");
                    $pages++;
                }
                if (in_array($change['field'], ['$sort', '$status'], true)) {
                    self::assertSame('zxx', $change['lang'] ?? null, 'Without a language, 0.1.0 takes it for a broken Field path.');
                    $own++;
                }
            }
        }
        self::assertSame([14, 3], [$pages, $own]);

        $this->migrate();

        self::assertSame([1, 2], [$this->sort('kontakt'), $this->sort('backstube')], 'The order is back.');
        self::assertSame([], self::decode($this->leporello(['check'])[1])['drift']);
    }

    public function testADraftOfTheSiteFieldsBeforeTheirFileExistsIsSetAsideToo(): void
    {
        $this->write(1, ['status' => 'editing'], [[self::SITE, 'slogan', null, 'Brot & Meer']]);
        self::assertFileDoesNotExist("$this->site/" . self::SITE_FILE);

        self::assertCount(1, self::list($this->migrate(1)['setAside']));

        $this->migrate();
        self::assertSame([self::id(1)], array_keys($this->pending()));
    }

    public function testWhatTheOlderReleaseCannotPublishIsSetAsideWholeAndComesBack(): void
    {
        $this->publish(1, [[self::KONTAKT, '$sort', null, 3], [self::KURS, '$sort', null, 2]]);
        $this->schedule(2, [[self::SITE, 'slogan', null, 'Frohe Weihnachten']], '2027-12-20T00:00:00Z');
        $this->schedule(3, [[self::HOME, 'title', 'Backstube Möwe – Brot & Kuchen', 'Willkommen'], [self::BACKSTUBE, '$status', 'listed', 'draft']], '2028-02-01T00:00:00Z');
        $this->schedule(4, [[self::KONTAKT, '$sort', 3, 1]], '2028-02-01T00:00:00Z');
        $this->schedule(5, [[self::BACKSTUBE, 'title', 'Über die Backstube', 'Die Backstube']], '2027-12-20T00:00:00Z');
        $before = $this->pending();

        $answer = $this->migrate(1, '2027-12-10T00:00:00Z');

        self::assertSame([self::id(5)], array_keys($this->pending()));
        self::assertSame([
            [self::id(2), 'approved', '2027-12-20T00:00:00Z', [self::SITE . ' slogan']],
            [self::id(3), 'approved', '2028-02-01T00:00:00Z', [self::HOME . ' title', self::BACKSTUBE . ' $status']],
            [self::id(4), 'approved', '2028-02-01T00:00:00Z', [self::KONTAKT . ' $sort']],
        ], array_map(static fn (mixed $set): array => is_array($set) ? [$set['id'], $set['status'], $set['publishAt'], $set['changes']] : [], self::list($answer['setAside'])));

        $answer = $this->migrate(null, '2027-12-21T00:00:00Z');

        self::assertSame([], $answer['setAside']);
        $after = $this->pending();
        self::assertSame(['conflicted', []], [$after[self::id(2)]['status'], $after[self::id(2)]['conflicts']], 'Its time came meanwhile, so a person decides.');
        self::assertEquals([$before[self::id(3)], $before[self::id(4)]], [$after[self::id(3)], $after[self::id(4)]]);
        $this->leporello(['due'], ['LEPORELLO_TEST_NOW' => '2028-02-01T00:00:00Z']);
        self::assertSame([self::id(2)], array_keys($this->pending()));
        self::assertSame(['draft', 1], [self::decode($this->read('content/backstube/page.json'))['status'], $this->sort('kontakt')]);
    }

    public function testAScheduledSetThatCreatesOrDeletesASortedPageWaitsOutARollback(): void
    {
        $this->publish(1, [[self::KONTAKT, '$sort', null, 3]]);
        $kontakt = json_decode($this->read('content/kontakt/page.json'));
        $new = json_decode((string) json_encode(['id' => 'pg_01JFQ9NEV00000000000000000', 'sort' => 5] + (array) $kontakt));
        $this->schedule(2, [[self::KONTAKT, '$page', $kontakt, null], [self::KONTAKT, '$path', 'kontakt', null]], '2028-02-01T00:00:00Z');
        $this->schedule(3, [['pg_01JFQ9NEV00000000000000000', '$page', null, $new], ['pg_01JFQ9NEV00000000000000000', '$path', null, 'neu']], '2028-02-01T00:00:00Z');
        $before = $this->pending();

        self::assertCount(2, self::list($this->migrate(1)['setAside']));
        self::assertSame([], $this->migrate()['setAside']);

        self::assertEquals($before, $this->pending());
        $this->leporello(['due'], ['LEPORELLO_TEST_NOW' => '2028-02-01T00:00:00Z']);
        self::assertSame([], $this->pending(), 'Nobody edited the Pages, so nothing conflicts.');
        self::assertFileDoesNotExist("$this->site/content/kontakt/page.json");
        self::assertSame(5, $this->sort('neu'));
    }

    public function testAPageMovedToAnotherFolderMeanwhileHasNoPlaceThere(): void
    {
        $this->publish(1, [[self::KURS, '$sort', null, 2], [self::KONTAKT, '$sort', null, 1]]);
        $this->migrate(1);
        // What 0.1.0 writes when an editor moves the course.
        rename("$this->site/content/termine/brotbackkurs", "$this->site/content/kontakt/brotbackkurs");
        file_put_contents("$this->site/content/.changes/log/0000/00000003.json", json_encode(['seq' => 3, 'id' => self::id(2), 'format' => 1, 'author' => 'user:anna', 'appliedAt' => '2027-12-12T00:00:00Z', 'changes' => [['page' => self::KURS, 'field' => '$path', 'before' => 'termine/brotbackkurs', 'after' => 'kontakt/brotbackkurs']]]));

        $this->migrate();

        self::assertSame([null, 1], [$this->sort('kontakt/brotbackkurs'), $this->sort('kontakt')]);
    }

    public function testAKillAtAnyCrashPointOfEitherStepLosesNoPendingChangeSet(): void
    {
        $this->publish(1, [[self::KONTAKT, '$sort', null, 3]]);
        $this->schedule(2, [[self::SITE, 'slogan', null, 'Frohe Weihnachten']], '2027-12-20T00:00:00Z');
        $this->schedule(3, [[self::KONTAKT, '$sort', 3, 1]], '2028-02-01T00:00:00Z');
        foreach (['1', '2'] as $to) {
            $start = $this->snapshot();
            [, , $trace] = $this->leporello(['migrate', $to], ['LEPORELLO_TEST_TRACE' => '1', 'LEPORELLO_TEST_NOW' => '2027-12-21T00:00:00Z']);
            $clean = $this->withoutStepIds();
            foreach (self::crashPoints($trace) as $n => $name) {
                $this->restore($start);
                self::assertSame(9, $this->leporello(['migrate', $to], ['LEPORELLO_TEST_CRASH_AT' => (string) $n, 'LEPORELLO_TEST_NOW' => '2027-12-21T00:00:00Z'])[0]);

                $this->migrate((int) $to, '2027-12-21T00:00:00Z');

                self::assertSame($clean, $this->withoutStepIds(), "migrate $to killed at crash point $n ($name)");
            }
        }
    }

    private static function id(int $n): string
    {
        return "cs_01JFZ00000000000000000000$n";
    }

    /** @param list<array{string, string, mixed, mixed}> $changes page, field, before and after */
    private function publish(int $n, array $changes): void
    {
        $this->write($n, ['status' => 'editing'], $changes);
        [$exitCode, $stdout] = $this->leporello(['publish', self::id($n)]);
        self::assertSame(0, $exitCode, $stdout);
    }

    /** @param list<array{string, string, mixed, mixed}> $changes page, field, before and after */
    private function schedule(int $n, array $changes, string $publishAt): void
    {
        $this->write($n, ['status' => 'approved', 'publishAt' => $publishAt], $changes);
    }

    /**
     * @param array<string, string> $more
     * @param list<array{string, string, mixed, mixed}> $changes
     */
    private function write(int $n, array $more, array $changes): void
    {
        file_put_contents("$this->site/content/.changes/pending/" . self::id($n) . '.json', json_encode(['id' => self::id($n), ...$more, 'format' => 2, 'author' => 'user:anna', 'changes' => array_map(
            static fn (array $change): array => ['page' => $change[0], 'field' => $change[1], 'before' => $change[2], 'after' => $change[3]],
            $changes,
        )], JSON_THROW_ON_ERROR));
    }

    /** @return array<string, array<mixed>> by ID */
    private function pending(): array
    {
        $sets = [];
        foreach (glob("$this->site/content/.changes/pending/*.json") ?: [] as $file) {
            $sets[basename($file, '.json')] = self::decode((string) file_get_contents($file));
        }

        return $sets;
    }

    private function sort(string $path): mixed
    {
        return self::decode($this->read("content/$path/page.json"))['sort'] ?? null;
    }

    /** @return array<mixed> its answer */
    private function migrate(?int $to = null, string $now = '2027-12-10T00:00:00Z'): array
    {
        [$exitCode, $stdout] = $this->leporello(['migrate', ...($to === null ? [] : [(string) $to])], ['LEPORELLO_TEST_NOW' => $now]);
        self::assertSame(0, $exitCode, $stdout);

        return self::decode($stdout);
    }

    /** @return array<string, string> the Content's files, without the ID that each run gives its step */
    private function withoutStepIds(): array
    {
        return array_map(static fn (string $bytes): string => (string) preg_replace('/mg_[0-9A-Z]{26}/', 'mg_X', $bytes), $this->tree());
    }

    /** @return array<mixed> */
    private static function list(mixed $value): array
    {
        self::assertIsArray($value);

        return $value;
    }
}
