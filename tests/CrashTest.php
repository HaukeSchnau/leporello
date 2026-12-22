<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Seam 1: `leporello publish` killed with SIGKILL at every crash point, then any later Publish.
 * The bar is the change-log spike's crash sweep: every kill converges on the clean run's bytes.
 */
final class CrashTest extends TestCase
{
    use CrashHarness;
    use FixtureSite {
        setUp as copyFixture;
        tearDown as removeFixture;
    }

    private const string HOME = 'pg_01JFQ9H0ME0000000000000000';
    private const string KONTAKT = 'pg_01JFQ9K0NTAKT0000000000000';
    private const string UNKNOWN = 'cs_01JFZZZZZZZZZZZZZZZZZZZZZZ';
    private const string NOW = '2027-12-20T08:00:00Z';
    private const string FIRST_TITLE = 'Backstube Möwe – Brot & Kuchen';

    /**
     * Four Change sets, published in this order by the clean run. The second and fourth touch two
     * Pages, and the second schedules its revert. The third is stale, so it ends conflicted.
     *
     * @var list<array{string, list<array{string, string, string}>}>
     */
    private const array PLAN = [
        ['cs_01JFZ000000000000000000001', [[self::HOME, self::FIRST_TITLE, 'A']]],
        ['cs_01JFZ000000000000000000002', [[self::HOME, 'A', 'B'], [self::KONTAKT, 'Kontakt', 'B']]],
        ['cs_01JFZ000000000000000000003', [[self::HOME, self::FIRST_TITLE, 'C']]],
        ['cs_01JFZ000000000000000000004', [[self::KONTAKT, 'B', 'D'], [self::HOME, 'B', 'D']]],
    ];

    protected function setUp(): void
    {
        $this->copyFixture();
        foreach (['pending', 'log', 'tmp'] as $folder) {
            @mkdir($this->site . "/content/.changes/$folder");
        }
        foreach (self::PLAN as [$id, $changes]) {
            $this->writePending($id, $changes);
        }
    }

    protected function tearDown(): void
    {
        $this->removeFixture();
        $this->removeSnapshots();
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
        $initial = $this->snapshot();
        [$golden, $starts, $points, $results] = $this->cleanRun($php);
        self::assertSame(['live', 'live', 'conflicted', 'live'], $results);
        self::assertContains('revertWritten', $points[1]);
        self::assertArrayHasKey('.changes/pending/rv_01JFZ000000000000000000002.json', $golden);

        $killed = 0;
        foreach (self::PLAN as $k => [$id]) {
            foreach ($points[$k] as $n => $name) {
                $at = "publishing {$id} killed at crash point $n ($name)";
                $this->restore($starts[$k]);

                [$exitCode] = $this->leporello(['publish', $id], ['LEPORELLO_TEST_NOW' => self::NOW, 'LEPORELLO_TEST_CRASH_AT' => (string) $n], $php);
                self::assertSame(9, $exitCode, "$at: the process was not killed");
                $killed++;
                $this->assertOnlyTheHeadIsHalfApplied($initial, $at);

                [$exitCode, $stdout] = $this->leporello(['publish', self::UNKNOWN], ['LEPORELLO_TEST_NOW' => self::NOW], $php);
                self::assertSame(['result' => 'missing', 'id' => self::UNKNOWN], self::decode($stdout), $at);
                self::assertSame(1, $exitCode, $at);
                $this->assertRecovered($initial, $at);

                foreach (array_slice(self::PLAN, $k) as [$next]) {
                    $this->leporello(['publish', $next], ['LEPORELLO_TEST_NOW' => self::NOW], $php);
                }
                self::assertSame($golden, $this->tree(), "$at: the Site differs from the clean run");

                $this->leporello(['publish', self::UNKNOWN], ['LEPORELLO_TEST_NOW' => self::NOW], $php);
                self::assertSame($golden, $this->tree(), "$at: a second recovery changed the Site");
            }
        }
        self::assertGreaterThan(20, $killed);
    }

    public function testWithLinkDisabledTheCommitIsAnExclusiveCreate(): void
    {
        $before = $this->snapshot();
        [, , $withLink] = $this->leporello(['publish', self::PLAN[0][0]], ['LEPORELLO_TEST_TRACE' => '1']);
        $this->restore($before);
        [$exitCode, $stdout, $withoutLink] = $this->leporello(['publish', self::PLAN[0][0]], ['LEPORELLO_TEST_TRACE' => '1'], ['-d', 'disable_functions=link']);

        self::assertSame(0, $exitCode);
        self::assertSame(['result' => 'live', 'id' => self::PLAN[0][0], 'seq' => 1], self::decode($stdout));
        self::assertStringContainsString(' linked ', $withLink);
        self::assertStringNotContainsString(' created ', $withLink);
        self::assertStringContainsString(' created ', $withoutLink);
        self::assertStringNotContainsString(' linked ', $withoutLink);
    }

    public function testRecoveryDeletesAHeadEntryThatDoesNotParse(): void
    {
        $link = ['-d', 'disable_functions=link'];
        $created = $this->crashPointNamed('created', self::PLAN[0][0], $link);

        [$exitCode] = $this->leporello(['publish', self::PLAN[0][0]], ['LEPORELLO_TEST_CRASH_AT' => (string) $created], $link);

        self::assertSame(9, $exitCode);
        self::assertSame('', $this->read('content/.changes/log/0000/00000001.json'));

        [$exitCode, $stdout] = $this->leporello(['publish', self::UNKNOWN], [], $link);

        self::assertSame(1, $exitCode);
        self::assertSame(['result' => 'missing', 'id' => self::UNKNOWN], self::decode($stdout));
        self::assertFileDoesNotExist($this->site . '/content/.changes/log/0000/00000001.json');
        self::assertFileExists($this->site . '/content/.changes/pending/' . self::PLAN[0][0] . '.json');

        [$exitCode, $stdout] = $this->leporello(['publish', self::PLAN[0][0]], [], $link);

        self::assertSame(0, $exitCode);
        self::assertSame(['result' => 'live', 'id' => self::PLAN[0][0], 'seq' => 1], self::decode($stdout));
        self::assertSame(self::PLAN[0][0], self::decode($this->read('content/.changes/log/0000/00000001.json'))['id']);
    }

    public function testAdoptFinishesAHalfAppliedHeadInsteadOfRecordingItAsDrift(): void
    {
        $linked = $this->crashPointNamed('linked', self::PLAN[0][0], []);

        [$exitCode] = $this->leporello(['publish', self::PLAN[0][0]], ['LEPORELLO_TEST_CRASH_AT' => (string) $linked]);

        self::assertSame(9, $exitCode);
        self::assertSame(self::FIRST_TITLE, $this->titles($this->site)[self::HOME]);

        [$exitCode, $stdout] = $this->leporello(['adopt']);

        self::assertSame(0, $exitCode);
        self::assertSame(['result' => 'clean'], self::decode($stdout));
        self::assertSame('A', $this->titles($this->site)[self::HOME]);
        self::assertFileDoesNotExist($this->pendingPath(self::PLAN[0][0]));
        self::assertSame([1], array_column($this->log(), 'seq'));
    }

    public function testRecoveryKeepsAFieldEditedByHandSinceTheCrashAndAdoptRecordsIt(): void
    {
        $id = 'cs_01JFZ000000000000000000005';
        $this->writePending($id, [[self::HOME, self::FIRST_TITLE, 'A'], [self::KONTAKT, 'Kontakt', 'A']]);
        $this->killOnceLive($id);
        $kontakt = $this->site . '/content/kontakt/page.json';
        file_put_contents($kontakt, str_replace('"Kontakt"', '"Von Hand"', (string) file_get_contents($kontakt)));

        [$exitCode, $stdout] = $this->leporello(['adopt']);

        self::assertSame([0, 'live', 2], [$exitCode, self::decode($stdout)['result'], self::decode($stdout)['seq'] ?? null], $stdout);
        self::assertSame([self::HOME => 'A', self::KONTAKT => 'Von Hand'], $this->titles($this->site));
        self::assertSame([['page' => self::KONTAKT, 'field' => 'title', 'lang' => 'de', 'before' => 'A', 'after' => 'Von Hand']], $this->log()[1]['changes']);
        self::assertFileDoesNotExist($this->pendingPath($id));
        self::assertSame(['result' => 'clean'], self::decode($this->leporello(['adopt'])[1]));
    }

    public function testRecoveryFinishesWhenAPageOfTheChangeSetWasDeletedByHand(): void
    {
        $id = 'cs_01JFZ000000000000000000005';
        $this->writePending($id, [[self::HOME, self::FIRST_TITLE, 'A'], [self::KONTAKT, 'Kontakt', 'A']]);
        $this->killOnceLive($id);
        self::removeTree($this->site . '/content/kontakt');

        [$exitCode, $stdout] = $this->leporello(['publish', self::UNKNOWN]);

        self::assertSame([1, 'missing'], [$exitCode, self::decode($stdout)['result']], $stdout);
        self::assertStringContainsString('"title": "A"', $this->read('content/home/page.json'));
        self::assertFileDoesNotExist($this->pendingPath($id));
    }

    public function testTheNextLockHolderDeletesTempFilesOlderThanADay(): void
    {
        $tmp = $this->site . '/content/.changes/tmp';
        mkdir("$tmp/lock-0123456789abcdef");
        foreach (['old.tmp', 'lock-0123456789abcdef/0123456789abcdef', 'fresh.tmp'] as $file) {
            file_put_contents("$tmp/$file", "{}\n");
        }
        $twoDaysAgo = time() - 2 * 86400;
        touch("$tmp/old.tmp", $twoDaysAgo);
        touch("$tmp/lock-0123456789abcdef", $twoDaysAgo);

        [$exitCode] = $this->leporello(['publish', self::UNKNOWN]);

        self::assertSame(1, $exitCode);
        self::assertSame(['fresh.tmp'], array_values(array_diff((array) scandir($tmp), ['.', '..'])));
    }

    public function testNothingInTheTempFolderIsReadAsContent(): void
    {
        $tmp = $this->site . '/content/.changes/tmp';
        $ghost = 'pg_01JFQ9GH0ST000000000000000';
        mkdir("$tmp/ghost");
        file_put_contents("$tmp/ghost/page.json", str_replace(self::KONTAKT, $ghost, $this->read('content/kontakt/page.json')));
        mkdir("$tmp/0000");
        file_put_contents("$tmp/0000/00000007.json", $this->read('content/.changes/pending/' . self::PLAN[0][0] . '.json'));
        $ghostSet = 'cs_01JFZ0000000000000000GH0ST';
        $this->writePending($ghostSet, [[$ghost, 'Kontakt', 'Boo']]);

        [$exitCode, $stdout] = $this->leporello(['publish', $ghostSet]);

        self::assertSame(1, $exitCode);
        self::assertSame('conflicted', self::decode($stdout)['result']);
        self::assertSame([['page' => $ghost, 'field' => 'title', 'now' => null, 'reason' => 'noPage']], self::decode($stdout)['conflicts']);

        [$exitCode, $stdout] = $this->leporello(['publish', self::PLAN[0][0]]);

        self::assertSame(0, $exitCode);
        self::assertSame(['result' => 'live', 'id' => self::PLAN[0][0], 'seq' => 1], self::decode($stdout));
    }

    /**
     * Publishes the plan with no crash, keeping the Site as it was before each Publish.
     *
     * @param list<string> $php
     * @return array{array<string, string>, list<string>, list<array<int, string>>, list<mixed>} the final
     *     tree, the snapshot before each Publish, the crash points each Publish passes by number, and the results
     */
    private function cleanRun(array $php): array
    {
        $starts = [];
        $points = [];
        $results = [];
        foreach (self::PLAN as [$id]) {
            $starts[] = $this->snapshot();
            [, $stdout, $stderr] = $this->leporello(['publish', $id], ['LEPORELLO_TEST_NOW' => self::NOW, 'LEPORELLO_TEST_TRACE' => '1'], $php);
            $points[] = self::crashPoints($stderr);
            $results[] = self::decode($stdout)['result'] ?? null;
        }

        return [$this->tree(), $starts, $points, $results];
    }

    /** @param list<string> $php */
    private function crashPointNamed(string $name, string $id, array $php): int
    {
        $before = $this->snapshot();
        [, , $stderr] = $this->leporello(['publish', $id], ['LEPORELLO_TEST_TRACE' => '1'], $php);
        $this->restore($before);
        $n = array_search($name, self::crashPoints($stderr), true);
        self::assertIsInt($n, "Publish passes no crash point named $name");

        return $n;
    }

    /**
     * Before recovery: every entry below the head is fully applied and finished, and the head's
     * Fields each hold its `before` or its `after`, all of them `after` once its pending file is gone.
     */
    private function assertOnlyTheHeadIsHalfApplied(string $initial, string $at): void
    {
        $log = $this->log(headMayBeTorn: true);
        $state = $this->titles($initial);
        $head = array_pop($log);
        foreach ($log as $entry) {
            self::assertFileDoesNotExist($this->pendingPath($entry['id']), "$at: seq {$entry['seq']} below the head is unfinished");
            foreach ($entry['changes'] as $change) {
                $state[$change['page']] = $change['after'];
            }
        }
        $now = $this->titles($this->site);
        if ($head === null) {
            self::assertSame($state, $now, $at);

            return;
        }
        $finished = !is_file($this->pendingPath($head['id']));
        foreach ($head['changes'] as $change) {
            self::assertContains($now[$change['page']], $finished ? [$change['after']] : [$change['before'], $change['after']], $at);
            unset($now[$change['page']], $state[$change['page']]);
        }
        self::assertSame($state, $now, "$at: a Page the head does not touch differs from the log below it");
    }

    /** After recovery: each ID is pending or in the log, never both, and the Pages are the log replayed. */
    private function assertRecovered(string $initial, string $at): void
    {
        $state = $this->titles($initial);
        foreach ($this->log() as $entry) {
            self::assertFileDoesNotExist($this->pendingPath($entry['id']), "$at: {$entry['id']} is pending and in the log");
            foreach ($entry['changes'] as $change) {
                $state[$change['page']] = $change['after'];
            }
        }
        self::assertSame($state, $this->titles($this->site), $at);
    }

    /**
     * @param bool $headMayBeTorn whether to skip a head entry that is not JSON, which a kill during a
     *     create by `fopen` leaves until recovery deletes it
     * @return list<array{seq: int, id: string, changes: list<array{page: string, before: string, after: string}>}>
     */
    private function log(bool $headMayBeTorn = false): array
    {
        $files = glob($this->site . '/content/.changes/log/*/*.json') ?: [];
        sort($files);
        if ($headMayBeTorn && $files !== [] && json_decode((string) file_get_contents((string) end($files))) === null) {
            array_pop($files);
        }
        $log = [];
        foreach ($files as $file) {
            /** @var array{seq: int, id: string, changes: list<array{page: string, before: string, after: string}>} $entry */
            $entry = self::decode((string) file_get_contents($file));
            $log[] = $entry;
        }

        return $log;
    }

    /** @return array<string, mixed> each Page's title by Page ID */
    private function titles(string $site): array
    {
        $titles = [];
        foreach (['home', 'kontakt'] as $slug) {
            $page = self::decode((string) file_get_contents("$site/content/$slug/page.json"));
            self::assertIsString($page['id']);
            self::assertIsArray($page['fields']);
            $titles[$page['id']] = $page['fields']['title'];
        }
        ksort($titles);

        return $titles;
    }

    private function pendingPath(string $id): string
    {
        return $this->site . "/content/.changes/pending/$id.json";
    }

    /**
     * Written without the lock, as the panel and the MCP server create pending Change sets.
     *
     * @param list<array{string, string, string}> $changes page, before, after of each title
     */
    private function writePending(string $id, array $changes): void
    {
        $changeSet = [
            'id' => $id,
            'status' => 'approved',
            'format' => 1,
            'author' => 'user:anna',
            ...($id === self::PLAN[1][0] ? ['revertAt' => '2028-01-02T00:00:00Z'] : []),
            'changes' => array_map(
                static fn (array $change) => ['page' => $change[0], 'field' => 'title', 'before' => $change[1], 'after' => $change[2]],
                $changes,
            ),
        ];
        file_put_contents($this->pendingPath($id), json_encode($changeSet, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    }
}
