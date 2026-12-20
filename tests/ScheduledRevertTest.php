<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/** Seam 1: a Change set with `revertAt` schedules its `rv_` twin at Publish, and `leporello due` applies what is due. */
final class ScheduledRevertTest extends TestCase
{
    use FixtureSite;

    private const string HOME = 'pg_01JFQ9H0ME0000000000000000';
    private const string KONTAKT = 'pg_01JFQ9K0NTAKT0000000000000';
    private const string CHRISTMAS = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z';
    private const string REVERT = 'rv_01JFQ8M3XK7T9V2B5N4R6W8Y0Z';
    private const string LATER = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y1A';
    private const string HOME_TITLE = 'Backstube Möwe – Brot & Kuchen';
    private const string PUBLISHED_AT = '2027-12-20T00:00:04Z';
    private const string REVERT_AT = '2028-01-02T00:00:00Z';

    public function testPublishingASetWithRevertAtWritesItsInverseAsAnApprovedRvSet(): void
    {
        $this->writePending(self::CHRISTMAS, self::christmas(), ['revertAt' => self::REVERT_AT]);

        [$exitCode, $stdout] = $this->leporello(['publish', self::CHRISTMAS], ['LEPORELLO_TEST_NOW' => self::PUBLISHED_AT]);

        self::assertSame(['result' => 'live', 'id' => self::CHRISTMAS, 'seq' => 1], self::decode($stdout));
        self::assertSame(0, $exitCode);
        self::assertSame([self::REVERT . '.json'], $this->pending());
        self::assertSame(<<<'JSON'
            {
                "id": "rv_01JFQ8M3XK7T9V2B5N4R6W8Y0Z",
                "status": "approved",
                "format": 1,
                "author": "schedule",
                "createdAt": "2027-12-20T00:00:04Z",
                "publishAt": "2028-01-02T00:00:00Z",
                "reverts": "cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z",
                "changes": [
                    {
                        "page": "pg_01JFQ9H0ME0000000000000000",
                        "field": "title",
                        "lang": "de",
                        "before": "Weihnachten: 8–12 Uhr",
                        "after": "Backstube Möwe – Brot & Kuchen"
                    },
                    {
                        "page": "pg_01JFQ9K0NTAKT0000000000000",
                        "field": "title",
                        "before": "Kontakt über die Feiertage",
                        "after": "Kontakt"
                    }
                ]
            }

            JSON, $this->read('content/.changes/pending/' . self::REVERT . '.json'));
    }

    public function testASetWithoutRevertAtSchedulesNothing(): void
    {
        $this->writePending(self::CHRISTMAS, self::christmas());

        $this->leporello(['publish', self::CHRISTMAS]);

        self::assertSame([], $this->pending());
    }

    public function testRecoveryAfterACrashDoesNotWriteTheRevertASecondTime(): void
    {
        $this->writePending(self::CHRISTMAS, self::christmas(), ['revertAt' => self::REVERT_AT]);
        $written = $this->crashPointAfter('revertWritten', self::CHRISTMAS);

        [$exitCode] = $this->leporello(['publish', self::CHRISTMAS], ['LEPORELLO_TEST_NOW' => self::PUBLISHED_AT, 'LEPORELLO_TEST_CRASH_AT' => (string) $written]);

        self::assertSame(9, $exitCode);
        self::assertSame([self::CHRISTMAS . '.json', self::REVERT . '.json'], $this->pending());
        $revert = $this->read('content/.changes/pending/' . self::REVERT . '.json');

        // A later clock would show in createdAt if recovery wrote the revert again.
        [$exitCode, $stdout] = $this->leporello(['publish', self::CHRISTMAS], ['LEPORELLO_TEST_NOW' => '2027-12-21T09:00:00Z']);

        self::assertSame(['result' => 'already', 'id' => self::CHRISTMAS, 'seq' => 1], self::decode($stdout));
        self::assertSame(0, $exitCode);
        self::assertSame([self::REVERT . '.json'], $this->pending());
        self::assertSame($revert, $this->read('content/.changes/pending/' . self::REVERT . '.json'));
    }

    public function testRecoveryBeforeTheRevertIsWrittenWritesItOnce(): void
    {
        $this->writePending(self::CHRISTMAS, self::christmas(), ['revertAt' => self::REVERT_AT]);
        $applied = $this->crashPointAfter('applied', self::CHRISTMAS);

        [$exitCode] = $this->leporello(['publish', self::CHRISTMAS], ['LEPORELLO_TEST_NOW' => self::PUBLISHED_AT, 'LEPORELLO_TEST_CRASH_AT' => (string) $applied]);

        self::assertSame(9, $exitCode);
        self::assertSame([self::CHRISTMAS . '.json'], $this->pending());

        $this->leporello(['publish', self::LATER], ['LEPORELLO_TEST_NOW' => self::PUBLISHED_AT]);

        self::assertSame([self::REVERT . '.json'], $this->pending());
        self::assertSame(self::REVERT_AT, self::decode($this->read('content/.changes/pending/' . self::REVERT . '.json'))['publishAt']);
    }

    public function testACancelledRevertStaysCancelled(): void
    {
        $this->writePending(self::CHRISTMAS, self::christmas(), ['revertAt' => self::REVERT_AT]);
        $this->leporello(['publish', self::CHRISTMAS]);
        unlink($this->site . '/content/.changes/pending/' . self::REVERT . '.json');

        $this->leporello(['publish', self::CHRISTMAS]);
        [, $stdout] = $this->leporello(['due'], ['LEPORELLO_TEST_NOW' => '2028-01-02T00:00:01Z']);

        self::assertSame([], $this->pending());
        self::assertSame(['applied' => [], 'nextPublishAt' => null], self::decode($stdout));
        self::assertSame('Weihnachten: 8–12 Uhr', $this->titleOf('home'));
    }

    public function testPublishingTheRevertRestoresTheBytesAndOnlyItsEntrySaysReverted(): void
    {
        $original = $this->pages();
        $this->writePending(self::CHRISTMAS, self::christmas(), ['revertAt' => self::REVERT_AT]);
        $this->leporello(['publish', self::CHRISTMAS]);

        [$exitCode, $stdout] = $this->leporello(['publish', self::REVERT]);

        self::assertSame(['result' => 'live', 'id' => self::REVERT, 'seq' => 2], self::decode($stdout));
        self::assertSame(0, $exitCode);
        self::assertSame($original, $this->pages());
        self::assertSame([], $this->pending());
        $first = self::decode($this->read('content/.changes/log/0000/00000001.json'));
        $second = self::decode($this->read('content/.changes/log/0000/00000002.json'));
        self::assertArrayNotHasKey('reverts', $first);
        self::assertSame(self::REVERT_AT, $first['revertAt']);
        self::assertSame(self::CHRISTMAS, $second['reverts']);
        self::assertSame('schedule', $second['author']);
        self::assertSame([], $this->filesMentioning('reverted'));
    }

    public function testDueAppliesTheRevertAtItsTimeAndNotASecondBefore(): void
    {
        $original = $this->pages();
        $this->writePending(self::CHRISTMAS, self::christmas(), ['revertAt' => self::REVERT_AT]);
        $this->leporello(['publish', self::CHRISTMAS], ['LEPORELLO_TEST_NOW' => self::PUBLISHED_AT]);

        [$exitCode, $stdout] = $this->leporello(['due'], ['LEPORELLO_TEST_NOW' => '2028-01-01T23:59:59Z']);

        self::assertSame(0, $exitCode);
        self::assertSame(['applied' => [], 'nextPublishAt' => self::REVERT_AT], self::decode($stdout));
        self::assertSame([self::REVERT . '.json'], $this->pending());

        [$exitCode, $stdout] = $this->leporello(['due'], ['LEPORELLO_TEST_NOW' => self::REVERT_AT]);

        self::assertSame(0, $exitCode);
        self::assertSame(['applied' => [['result' => 'live', 'id' => self::REVERT, 'seq' => 2]], 'nextPublishAt' => null], self::decode($stdout));
        self::assertSame($original, $this->pages());
    }

    public function testDuePublishesApprovedSetsInPublishAtOrderAndLeavesTheRest(): void
    {
        $this->writePending(self::LATER, [self::title(self::HOME, self::HOME_TITLE, 'Zwei')], ['status' => 'approved', 'publishAt' => '2027-12-24T12:00:00Z']);
        $this->writePending(self::CHRISTMAS, [self::title(self::HOME, self::HOME_TITLE, 'Eins')], ['status' => 'approved', 'publishAt' => '2027-12-24T08:00:00Z', 'revertAt' => '2027-12-24T10:00:00Z']);
        $proposed = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y2B';
        $this->writePending($proposed, [self::title(self::KONTAKT, 'Kontakt', 'Vorschlag')], ['status' => 'proposed', 'publishAt' => '2027-12-24T08:00:00Z']);
        $future = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y3C';
        $this->writePending($future, [self::title(self::KONTAKT, 'Kontakt', 'Silvester')], ['status' => 'approved', 'publishAt' => '2027-12-31T18:00:00Z']);

        [$exitCode, $stdout] = $this->leporello(['due'], ['LEPORELLO_TEST_NOW' => '2027-12-24T12:00:00Z']);

        // The revert fell due within the same run, so it went live before LATER and LATER still matched.
        self::assertSame([
            'applied' => [
                ['result' => 'live', 'id' => self::CHRISTMAS, 'seq' => 1],
                ['result' => 'live', 'id' => self::REVERT, 'seq' => 2],
                ['result' => 'live', 'id' => self::LATER, 'seq' => 3],
            ],
            'nextPublishAt' => '2027-12-31T18:00:00Z',
        ], self::decode($stdout));
        self::assertSame(0, $exitCode);
        self::assertSame('Zwei', $this->titleOf('home'));
        self::assertSame([$proposed . '.json', $future . '.json'], $this->pending());
    }

    public function testDueLeavesConflictedAndRejectedSetsAloneThoughTheirPublishAtHasCome(): void
    {
        $conflicted = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y2B';
        $rejected = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y3C';
        $this->writePending($conflicted, [self::title(self::HOME, self::HOME_TITLE, 'Konflikt')], ['status' => 'conflicted', 'publishAt' => '2027-12-24T08:00:00Z']);
        $this->writePending($rejected, [self::title(self::HOME, self::HOME_TITLE, 'Abgelehnt')], ['status' => 'rejected', 'publishAt' => '2027-12-24T08:00:00Z']);
        $this->writePending(self::LATER, [self::title(self::KONTAKT, 'Kontakt', 'Zwei')], ['status' => 'approved', 'publishAt' => '2027-12-24T09:00:00Z']);
        $held = [$this->read("content/.changes/pending/$conflicted.json"), $this->read("content/.changes/pending/$rejected.json")];

        [$exitCode, $stdout, $stderr] = $this->leporello(['due'], ['LEPORELLO_TEST_NOW' => '2027-12-24T09:00:00Z']);

        self::assertSame('', $stderr);
        self::assertSame(['applied' => [['result' => 'live', 'id' => self::LATER, 'seq' => 1]], 'nextPublishAt' => null], self::decode($stdout));
        self::assertSame(0, $exitCode);
        self::assertSame(self::HOME_TITLE, $this->titleOf('home'));
        self::assertSame($held, [$this->read("content/.changes/pending/$conflicted.json"), $this->read("content/.changes/pending/$rejected.json")]);
    }

    public function testADueSetWithAStaleBeforeTurnsConflictedAndTheRunGoesOn(): void
    {
        $this->writePending(self::CHRISTMAS, [self::title(self::HOME, 'Veraltet', 'Eins')], ['status' => 'approved', 'publishAt' => '2027-12-24T08:00:00Z']);
        $this->writePending(self::LATER, [self::title(self::KONTAKT, 'Kontakt', 'Zwei')], ['status' => 'approved', 'publishAt' => '2027-12-24T09:00:00Z']);

        [$exitCode, $stdout] = $this->leporello(['due'], ['LEPORELLO_TEST_NOW' => '2027-12-24T09:00:00Z']);

        self::assertSame([
            'applied' => [
                ['result' => 'conflicted', 'id' => self::CHRISTMAS, 'conflicts' => [['page' => self::HOME, 'field' => 'title', 'now' => self::HOME_TITLE]]],
                ['result' => 'live', 'id' => self::LATER, 'seq' => 1],
            ],
            'nextPublishAt' => null,
        ], self::decode($stdout));
        self::assertSame(1, $exitCode);
        self::assertSame('conflicted', self::decode($this->read('content/.changes/pending/' . self::CHRISTMAS . '.json'))['status']);
        self::assertSame(self::HOME_TITLE, $this->titleOf('home'));
    }

    public function testADueSetThatIsInvalidIsTriedOnceAndStaysForItsAuthorToFix(): void
    {
        $this->writePending(self::CHRISTMAS, [['page' => self::HOME, 'field' => 'gibtsnicht', 'before' => null, 'after' => 'x']], ['status' => 'approved', 'publishAt' => '2027-12-24T08:00:00Z']);

        [$exitCode, $stdout] = $this->leporello(['due'], ['LEPORELLO_TEST_NOW' => '2027-12-24T09:00:00Z']);

        $due = self::decode($stdout);
        self::assertSame(1, $exitCode);
        self::assertIsArray($due['applied']);
        self::assertSame(['invalid'], array_column($due['applied'], 'result'));
        self::assertSame([self::CHRISTMAS . '.json'], $this->pending());
    }

    /** @return list<array<string, mixed>> the Christmas Change set: one Field with a language, one without */
    private static function christmas(): array
    {
        return [
            ['lang' => 'de'] + self::title(self::HOME, self::HOME_TITLE, 'Weihnachten: 8–12 Uhr'),
            self::title(self::KONTAKT, 'Kontakt', 'Kontakt über die Feiertage'),
        ];
    }

    /** @return array<string, mixed> */
    private static function title(string $page, string $before, string $after): array
    {
        return ['page' => $page, 'field' => 'title', 'before' => $before, 'after' => $after];
    }

    /** The number of the crash point named $name that publishing $id passes, found by a traced run that is then undone. */
    private function crashPointAfter(string $name, string $id): int
    {
        $before = "$this->site-before";
        self::copyTree($this->site, $before);
        [, , $trace] = $this->leporello(['publish', $id], ['LEPORELLO_TEST_TRACE' => '1']);
        self::removeTree($this->site);
        self::copyTree($before, $this->site);
        self::removeTree($before);
        self::assertSame(1, preg_match("/^crash point (\\d+) $name /m", $trace, $match), "Publish passes no crash point named $name");

        return (int) $match[1];
    }

    /** @return list<string> the file names in `pending/` */
    private function pending(): array
    {
        $names = scandir($this->site . '/content/.changes/pending');
        self::assertIsArray($names);

        return array_values(array_diff($names, ['.', '..']));
    }

    /** @return array<string, string> every page.json under `content/` by path */
    private function pages(): array
    {
        $pages = [];
        foreach (glob($this->site . '/content/{,*/,*/*/}page.json', GLOB_BRACE) ?: [] as $file) {
            $pages[substr($file, strlen($this->site) + 1)] = (string) file_get_contents($file);
        }
        ksort($pages);

        return $pages;
    }

    private function titleOf(string $slug): mixed
    {
        $page = self::decode($this->read("content/$slug/page.json"));
        self::assertIsArray($page['fields']);

        return $page['fields']['title'];
    }

    /** @return list<string> the files anywhere in the Site whose bytes contain $word */
    private function filesMentioning(string $word): array
    {
        $found = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->site, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            if ($file->isFile() && str_contains(strtolower((string) file_get_contents($file->getPathname())), $word)) {
                $found[] = $file->getPathname();
            }
        }

        return $found;
    }

    /**
     * Written without the lock, as the panel and the MCP server create pending Change sets.
     *
     * @param list<array<string, mixed>> $changes
     * @param array<string, string> $extra
     */
    private function writePending(string $id, array $changes, array $extra = []): void
    {
        $changeSet = ['id' => $id, 'status' => 'editing', 'format' => 1, 'author' => 'user:anna', ...$extra, 'changes' => $changes];
        @mkdir($this->site . '/content/.changes/pending');
        file_put_contents(
            $this->site . "/content/.changes/pending/$id.json",
            json_encode($changeSet, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n",
        );
    }
}
