<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Seam 1: `leporello migrate` moves Content from one format to the next as one Change set by
 * `system:migrate`. The release's migrations come from the folder `LEPORELLO_TEST_MIGRATIONS`
 * names, which stands in for a newer release. The bar is the release spike's migrate script.
 */
final class MigrateTest extends TestCase
{
    use CrashHarness;
    use FixtureSite {
        setUp as copyFixture;
        tearDown as removeFixture;
    }

    private const string NOW = '2027-12-20T08:00:00Z';
    private const string BACKSTUBE = 'pg_01JFQ9ABSCHN1TTE0000000000';
    private const string HERO = 'inhalt/se_01JFQA0HER0000000000000000';
    private const string HOURS = 'inhalt/se_01JFQA0ZTS0000000000000000';
    private const string EDIT = 'cs_01JFZ000000000000000000001';
    private const string LATER = 'cs_01JFZ000000000000000000002';
    private const string DRAFT = 'cs_01JFZ000000000000000000003';
    private const string AUTHOR = 'user:us_01JFZ0000000000000000ANNA';
    private const string FOTO = 'md_01JFQB00000000000000000000';
    private const array PAGES = ['backstube', 'home', 'kontakt', 'termine', 'termine/brotbackkurs'];
    private const array ENGLISH = ['value' => 'Bread from the harbour', 'source' => '0000000000000000'];

    protected function setUp(): void
    {
        $this->copyFixture();
        $this->releaseWithoutSteps();
        foreach (['pending', 'log', 'tmp'] as $folder) {
            @mkdir($this->site . "/content/.changes/$folder");
        }
    }

    protected function tearDown(): void
    {
        $this->removeFixture();
        $this->removeSnapshots();
    }

    public function testARenameRunsAsOneChangeSetAndPendingChangeSetsFollowIt(): void
    {
        $this->publishAnEditAtFormat1();
        $edit = $this->read('content/.changes/log/0000/00000001.json');
        $this->writeLaterAndDraft();

        [$exitCode, $stdout] = $this->migrate('rename');

        self::assertSame(0, $exitCode, $stdout);
        $answer = self::decode($stdout);
        self::assertSame(2, $answer['format']);
        self::assertIsArray($answer['steps']);
        self::assertCount(1, $answer['steps']);
        $step = $answer['steps'][0];
        self::assertIsArray($step);
        self::assertIsString($step['id']);
        self::assertMatchesRegularExpression('/\Amg_[0-9A-Z]{26}\z/', $step['id']);
        self::assertSame(['id' => $step['id'], 'seq' => 2, 'from' => 1, 'to' => 2, 'pages' => 5], $step);

        // Old log entries keep their format, byte for byte.
        self::assertSame($edit, $this->read('content/.changes/log/0000/00000001.json'));
        $entry = self::decode($this->read('content/.changes/log/0000/00000002.json'));
        self::assertSame(
            ['seq' => 2, 'id' => $step['id'], 'format' => 1, 'author' => 'system:migrate', 'createdAt' => self::NOW, 'appliedAt' => self::NOW, 'migration' => '0002-hero-ueberschrift', 'to' => 2],
            array_diff_key($entry, ['changes' => true]),
        );
        self::assertIsArray($entry['changes']);
        self::assertSame(array_fill(0, 5, '$page'), array_column($entry['changes'], 'field'));
        $before = self::decode((string) file_get_contents($this->snapshots[0] . '/content/backstube/page.json'));
        self::assertSame(['page' => self::BACKSTUBE, 'field' => '$page', 'before' => $before, 'after' => $this->page('backstube')], $entry['changes'][0]);

        foreach (self::PAGES as $page) {
            self::assertSame(2, $this->page($page)['format'], $page);
        }
        $backstube = $this->page('backstube');
        self::assertSame(['ueberschrift' => 'Brot vom Deich', 'bild' => 'md_01JFQB00000000000000000000'], self::at($backstube, 'fields', 'inhalt', 0, 'fields'));
        self::assertSame('Öffnungszeiten', self::at($backstube, 'fields', 'inhalt', 1, 'fields', 'titel'));
        self::assertSame([self::HERO . '/ueberschrift'], array_keys(self::list(self::at($backstube, 'translations', 'en'))));
        self::assertSame("{\n    \"format\": 2\n}\n", $this->read('content/.changes/format.json'));

        $later = $this->pending(self::LATER);
        self::assertSame(2, $later['format']);
        self::assertSame([self::HERO . '/ueberschrift', self::HOURS . '/titel'], array_column(self::list($later['changes']), 'field'));
        $draft = $this->pending(self::DRAFT);
        self::assertSame([2, 4, 1], [$draft['format'], $draft['rev'], $draft['baseSeq']]);
        self::assertSame([self::HERO . '/ueberschrift'], array_column(self::list($draft['changes']), 'field'));
        self::assertSame([], glob($this->site . '/content/.changes/pending/mg_*') ?: []);

        // The new release publishes the rewritten Change set, and the log replays to the Pages.
        $this->renameInSchema();
        [$exitCode, $stdout] = $this->leporello(['publish', self::LATER], $this->release('rename'));
        self::assertSame(['result' => 'live', 'id' => self::LATER, 'seq' => 3], self::decode($stdout));
        self::assertSame(0, $exitCode);
        self::assertSame('Brot von der Küste', self::at($this->page('backstube'), 'fields', 'inhalt', 0, 'fields', 'ueberschrift'));

        [$exitCode, $stdout] = $this->leporello(['check'], $this->release('rename'));
        // Every key of check is clean. The Translation followed its Field and is stale, since the
        // later Change set changed the German it was made from.
        self::assertSame([
            'config' => [], 'schema' => [], 'phpstan' => [], 'content' => [], 'drift' => [], 'render' => [], 'clockReads' => [], 'pending' => [],
            'stale' => [['file' => 'content/backstube/page.json', 'page' => self::BACKSTUBE, 'lang' => 'en', 'field' => self::HERO . '/ueberschrift']],
        ], self::decode($stdout), $stdout);
        self::assertSame(0, $exitCode);
    }

    public function testASecondRunChangesNothing(): void
    {
        $this->publishAnEditAtFormat1();
        $this->writeLaterAndDraft();
        $this->migrate('rename');
        $migrated = $this->tree();

        [$exitCode, $stdout] = $this->migrate('rename');

        self::assertSame(0, $exitCode);
        self::assertSame(['format' => 2, 'steps' => [], 'setAside' => []], self::decode($stdout));
        self::assertSame($migrated, $this->tree());
    }

    /** @return array<string, array{list<string>}> */
    public static function commitModes(): array
    {
        return ['commit by link' => [[]], 'commit by fopen x, link disabled' => [['-d', 'disable_functions=link']]];
    }

    /** @param list<string> $php */
    #[DataProvider('commitModes')]
    public function testAKillAtEveryCrashPointConvergesOnTheCleanRun(array $php): void
    {
        $this->publishAnEditAtFormat1();
        $this->writeLaterAndDraft();
        $start = $this->snapshot();
        [, , $trace] = $this->leporello(['migrate'], $this->release('rename') + ['LEPORELLO_TEST_TRACE' => '1'], $php);
        $golden = self::normalized($this->tree());
        $points = self::crashPoints($trace);
        self::assertContains('formatWritten', $points);

        foreach ($points as $n => $name) {
            $at = "migrate killed at crash point $n ($name)";
            $this->restore($start);

            [$exitCode] = $this->leporello(['migrate'], $this->release('rename') + ['LEPORELLO_TEST_CRASH_AT' => (string) $n], $php);
            self::assertSame(9, $exitCode, "$at: the process was not killed");
            $this->assertFormatIsWrittenLast($at);

            // Any later lock holder rolls a committed step forward; migrate then finishes the rest.
            $this->leporello(['publish', 'cs_01JFZZZZZZZZZZZZZZZZZZZZZZ'], $this->release('rename'), $php);
            $this->assertFormatIsWrittenLast($at);
            $this->assertEachIdIsPendingOrLogged($at);
            [$exitCode, $stdout] = $this->leporello(['migrate'], $this->release('rename'), $php);
            self::assertSame(0, $exitCode, "$at: $stdout");
            self::assertSame($golden, self::normalized($this->tree()), "$at: the Site differs from the clean run");

            $this->leporello(['migrate'], $this->release('rename'), $php);
            self::assertSame($golden, self::normalized($this->tree()), "$at: a second run changed the Site");
        }
        self::assertGreaterThan(15, count($points));
    }

    public function testAPageEditedByHandAfterACrashMigratesWithTheEditAndAdoptRecordsIt(): void
    {
        $start = $this->snapshot();
        [, , $trace] = $this->leporello(['migrate'], $this->release('rename') + ['LEPORELLO_TEST_TRACE' => '1']);
        $linked = array_search('linked', self::crashPoints($trace), true);
        self::assertIsInt($linked);
        $this->restore($start);
        self::assertSame(9, $this->leporello(['migrate'], $this->release('rename') + ['LEPORELLO_TEST_CRASH_AT' => (string) $linked])[0]);
        file_put_contents("$this->site/content/backstube/page.json", str_replace('"Brot vom Hafen"', '"Von Hand"', $this->read('content/backstube/page.json')));

        [$exitCode, $stdout] = $this->migrate('rename');

        self::assertSame(0, $exitCode, $stdout);
        $page = $this->page('backstube');
        self::assertSame([2, 'Von Hand'], [$page['format'], self::at($page, 'fields', 'inhalt', 0, 'fields', 'ueberschrift')]);
        $this->renameInSchema();
        [$exitCode, $stdout] = $this->leporello(['adopt'], $this->release('rename'));
        self::assertSame([0, 'live'], [$exitCode, self::decode($stdout)['result'] ?? null], $stdout);
        self::assertSame($page, $this->page('backstube'));
    }

    public function testKillsFromOutsideAtRandomMomentsConverge(): void
    {
        $this->publishAnEditAtFormat1();
        $this->writeLaterAndDraft();
        $start = $this->snapshot();
        [, , $trace] = $this->leporello(['migrate'], $this->release('rename') + ['LEPORELLO_TEST_TRACE' => '1']);
        self::assertSame(2, preg_match_all('/^crash point \d+ (?:locked|unlocking) (\d+)$/m', $trace, $moments), $trace);
        $holdsLock = intdiv((int) $moments[1][1] - (int) $moments[1][0], 1000);
        $golden = self::normalized($this->tree());

        $midway = 0;
        for ($round = 0; $round < 25; $round++) {
            $this->restore($start);
            for ($kill = random_int(1, 3); $kill > 0; $kill--) {
                $midway += $this->killAfter(random_int(0, $holdsLock)) ? 1 : 0;
            }
            [$exitCode, $stdout] = $this->migrate('rename');
            self::assertSame(0, $exitCode, "round $round: $stdout");
            self::assertSame($golden, self::normalized($this->tree()), "round $round: the Site differs from the clean run");
        }
        // The kills must land inside the migration, not only after it ends.
        self::assertGreaterThan(0, $midway);
    }

    public function testAThrowingMigrationWritesNothing(): void
    {
        $this->publishAnEditAtFormat1();
        $this->writeLaterAndDraft();
        $before = $this->tree();

        [$exitCode, $stdout] = $this->migrate('throwing');

        self::assertSame(1, $exitCode);
        self::assertSame(['error' => 'The migration 0002-broken failed on pg_01JFQ9BR0T0000000000000000: the migration cannot read this Termin'], self::decode($stdout));
        self::assertSame($before, $this->tree());
        self::assertSame([], array_values(array_diff(scandir($this->site . '/content/.changes/tmp') ?: [], ['.', '..'])));
    }

    public function testAMigrationWithoutADownCannotBeReversedAndWritesNothing(): void
    {
        // Format 3 goes back to 2, but 2 has no way back to 1.
        [$exitCode, $stdout] = $this->migrate('one-way-and-more');
        self::assertSame(0, $exitCode, $stdout);
        $before = $this->tree();

        [$exitCode, $stdout] = $this->leporello(['migrate', '1'], $this->release('one-way-and-more'));

        self::assertSame(1, $exitCode);
        self::assertSame(['error' => 'The migration 0002-same-pages-for-good cannot be reversed.'], self::decode($stdout));
        self::assertSame($before, $this->tree());
    }

    public function testMigratingDownAfterALaterEditKeepsTheEdit(): void
    {
        $initial = $this->tree();
        $this->migrate('rename');
        $this->renameInSchema();
        $this->writePending(self::EDIT, [[self::BACKSTUBE, self::HERO . '/ueberschrift', null, 'Brot vom Hafen', 'Neu nach der Migration']], ['format' => 2]);
        [, $stdout] = $this->leporello(['publish', self::EDIT], $this->release('rename'));
        self::assertSame('live', self::decode($stdout)['result']);

        [$exitCode, $stdout] = $this->leporello(['migrate', '1'], $this->release('rename'));

        self::assertSame(0, $exitCode, $stdout);
        $answer = self::decode($stdout);
        self::assertSame([1, 3, 2, 1], [$answer['format'], self::at($answer, 'steps', 0, 'seq'), self::at($answer, 'steps', 0, 'from'), self::at($answer, 'steps', 0, 'to')]);
        self::assertSame('Neu nach der Migration', self::at($this->page('backstube'), 'fields', 'inhalt', 0, 'fields', 'titel'));
        $expected = $initial;
        $expected['backstube/page.json'] = str_replace('"titel": "Brot vom Hafen"', '"titel": "Neu nach der Migration"', $initial['backstube/page.json']);
        self::assertSame($expected, array_intersect_key($this->tree(), $initial));
    }

    public function testWhileTheFormatIsBehindPublishAnswersFormatMismatch(): void
    {
        $this->writePending(self::EDIT, [[self::BACKSTUBE, self::HERO . '/titel', null, 'Brot vom Hafen', 'Brot vom Deich']]);
        $before = $this->tree();

        [$exitCode, $stdout] = $this->leporello(['publish', self::EDIT], $this->release('rename'));

        self::assertSame(1, $exitCode);
        self::assertSame(['result' => 'format-mismatch', 'id' => self::EDIT, 'needs' => 2, 'site' => 1, 'changeSet' => 1], self::decode($stdout));
        self::assertSame($before, $this->tree());

        // A Change set made at the old format, say in a stale tab, after the migration.
        $this->migrate('rename');
        $this->writePending(self::LATER, [[self::BACKSTUBE, self::HERO . '/titel', null, 'Brot vom Hafen', 'Brot vom Deich']]);
        $migrated = $this->tree();

        [$exitCode, $stdout] = $this->leporello(['publish', self::LATER], $this->release('rename'));

        self::assertSame(1, $exitCode);
        self::assertSame(['result' => 'format-mismatch', 'id' => self::LATER, 'needs' => 2, 'site' => 2, 'changeSet' => 1], self::decode($stdout));
        self::assertSame($migrated, $this->tree());
    }

    public function testPendingMediaChangesKeepTheirFieldsThroughAPageMigration(): void
    {
        $this->writePending(self::LATER, [
            [self::BACKSTUBE, 'title', null, 'Über die Backstube', 'Unsere Backstube'],
            [self::FOTO, 'title', null, null, 'Brot vom Hafen'],
            [self::FOTO, 'alt', 'en', null, ['value' => 'Bread from the harbour', 'source' => '0000000000000000']],
        ], ['publishAt' => '2028-01-02T00:00:00Z']);
        $this->writePending(self::DRAFT, [[self::FOTO, '$file', null, 'foto.jpg', 'foto-neu.jpg']], ['status' => 'editing', 'rev' => 1, 'baseSeq' => 0, 'author' => self::AUTHOR, 'createdAt' => self::NOW]);

        [$exitCode, $stdout] = $this->migrate('title');

        self::assertSame(0, $exitCode, $stdout);
        self::assertSame('Über die Backstube', self::at($this->page('backstube'), 'fields', 'name'));
        $later = $this->pending(self::LATER);
        self::assertSame(2, $later['format']);
        self::assertSame(
            [[self::BACKSTUBE, 'name'], [self::FOTO, 'title'], [self::FOTO, 'alt']],
            array_map(static fn (mixed $change) => [self::at($change, 'page'), self::at($change, 'field')], self::list($later['changes'])),
        );
        $draft = $this->pending(self::DRAFT);
        self::assertSame([2, 2], [$draft['format'], $draft['rev']]);
        self::assertSame([['page' => self::FOTO, 'field' => '$file', 'before' => 'foto.jpg', 'after' => 'foto-neu.jpg']], $draft['changes']);
    }

    /** An edit to the hero's `titel` and its English Translation, live as seq 1 before any migration. */
    private function publishAnEditAtFormat1(): void
    {
        $this->writePending(self::EDIT, [
            [self::BACKSTUBE, self::HERO . '/titel', null, 'Brot vom Hafen', 'Brot vom Deich'],
            [self::BACKSTUBE, self::HERO . '/titel', 'en', null, self::ENGLISH],
        ]);
        [$exitCode, $stdout] = $this->leporello(['publish', self::EDIT], ['LEPORELLO_TEST_NOW' => self::NOW]);
        self::assertSame(0, $exitCode, $stdout);
        $this->snapshot();
    }

    /** A scheduled Change set to the hero's and the opening hours' `titel`, and an editor's draft. */
    private function writeLaterAndDraft(): void
    {
        $this->writePending(self::LATER, [
            [self::BACKSTUBE, self::HERO . '/titel', null, 'Brot vom Deich', 'Brot von der Küste'],
            [self::BACKSTUBE, self::HOURS . '/titel', null, 'Öffnungszeiten', 'Wann wir backen'],
        ], ['publishAt' => '2028-01-02T00:00:00Z']);
        $this->writePending(self::DRAFT, [
            [self::BACKSTUBE, self::HERO . '/titel', null, 'Brot vom Deich', 'Brot vom Strand'],
        ], ['status' => 'editing', 'rev' => 3, 'baseSeq' => 1, 'author' => self::AUTHOR, 'createdAt' => self::NOW]);
    }

    /** @return array{int, string, string} */
    private function migrate(string $migrations): array
    {
        return $this->leporello(['migrate'], $this->release($migrations));
    }

    /** @return array<string, string> the environment of a release that ships the migrations in tests/fixtures/migrations/$name */
    private function release(string $name): array
    {
        return ['LEPORELLO_TEST_MIGRATIONS' => __DIR__ . "/fixtures/migrations/$name", 'LEPORELLO_TEST_NOW' => self::NOW];
    }

    /** The new release's Schema, which calls the hero's `titel` `ueberschrift`, its hero template, which reads it, and the hero's sample. */
    private function renameInSchema(): void
    {
        $schema = $this->read('site/schema.php');
        $renamed = str_replace("Text::make('titel', 'Überschrift')->required()", "Text::make('ueberschrift', 'Überschrift')->required()", $schema);
        self::assertNotSame($schema, $renamed);
        file_put_contents($this->site . '/site/schema.php', $renamed);
        $hero = $this->site . '/site/sections/hero.php';
        file_put_contents($hero, str_replace('$section->titel', '$section->ueberschrift', (string) file_get_contents($hero)));
        $sample = $this->site . '/site/sections/hero.sample.json';
        file_put_contents($sample, str_replace('"titel"', '"ueberschrift"', (string) file_get_contents($sample)));
    }

    /** Runs `migrate` and kills it $microseconds after it took the lock, since how long PHP takes to start depends on the machine. Reports whether it died between taking the lock and finishing. */
    private function killAfter(int $microseconds): bool
    {
        $trace = $this->site . '.trace';
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/bin/leporello', 'migrate'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', $trace, 'w']],
            $pipes,
            $this->site,
            $this->release('rename') + ['LEPORELLO_TEST_TRACE' => '1'] + getenv(),
        );
        self::assertIsResource($process);
        while (!str_contains((string) file_get_contents($trace), ' locked ') && proc_get_status($process)['running']) {
            usleep(500);
        }
        usleep($microseconds);
        proc_terminate($process, 9);
        proc_close($process);
        $points = self::crashPoints((string) file_get_contents($trace));
        unlink($trace);

        return in_array('locked', $points, true) && !in_array('unlocking', $points, true);
    }

    /** format.json says 2 only once every Page and every pending Change set is at format 2. */
    private function assertFormatIsWrittenLast(string $at): void
    {
        if (self::decode($this->read('content/.changes/format.json'))['format'] !== 2) {
            return;
        }
        foreach (self::PAGES as $page) {
            self::assertSame(2, $this->page($page)['format'], "$at: format.json says 2 before $page is migrated");
        }
        foreach ([self::LATER, self::DRAFT] as $id) {
            self::assertSame(2, $this->pending($id)['format'], "$at: format.json says 2 before $id is rewritten");
        }
    }

    private function assertEachIdIsPendingOrLogged(string $at): void
    {
        foreach (glob($this->site . '/content/.changes/log/*/*.json') ?: [] as $file) {
            $id = self::decode((string) file_get_contents($file))['id'];
            self::assertIsString($id);
            self::assertFileDoesNotExist($this->site . "/content/.changes/pending/$id.json", "$at: $id is pending and in the log");
        }
    }

    /**
     * The tree with each migration's ID replaced, since a run cut short before its commit mints a new one.
     *
     * @param array<string, string> $tree
     * @return array<string, string>
     */
    private static function normalized(array $tree): array
    {
        return array_map(static fn (string $bytes) => (string) preg_replace('/mg_[0-9A-Z]{26}/', 'mg_X', $bytes), $tree);
    }

    /** @return array<mixed> */
    private function page(string $path): array
    {
        return self::decode($this->read("content/$path/page.json"));
    }

    /** The value at a path of keys into decoded JSON. */
    private static function at(mixed $value, int|string ...$keys): mixed
    {
        foreach ($keys as $key) {
            self::assertIsArray($value);
            self::assertArrayHasKey($key, $value);
            $value = $value[$key];
        }

        return $value;
    }

    /** @return array<mixed> */
    private static function list(mixed $value): array
    {
        self::assertIsArray($value);

        return $value;
    }

    /** @return array<mixed> */
    private function pending(string $id): array
    {
        return self::decode($this->read("content/.changes/pending/$id.json"));
    }

    /**
     * @param list<array{string, string, ?string, mixed, mixed}> $changes page, field, lang, before, after
     * @param array<string, mixed> $set keys that replace or add to an approved set's
     */
    private function writePending(string $id, array $changes, array $set = []): void
    {
        $set += ['id' => $id, 'status' => 'approved', 'format' => 1, 'author' => self::AUTHOR];
        $set['changes'] = array_map(
            static fn (array $change) => ['page' => $change[0], 'field' => $change[1]] + ($change[2] === null ? [] : ['lang' => $change[2]]) + ['before' => $change[3], 'after' => $change[4]],
            $changes,
        );
        file_put_contents(
            $this->site . "/content/.changes/pending/$id.json",
            json_encode($set, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n",
        );
    }
}
