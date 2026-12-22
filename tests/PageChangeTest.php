<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Seam 1: Change sets that create, move and delete Pages (`$page`, `$path`) through `leporello publish`. */
final class PageChangeTest extends TestCase
{
    use CrashHarness;
    use FixtureSite;

    private const string TERMINE = 'pg_01JFQ9TERM0000000000000000';
    private const string KURS = 'pg_01JFQ9BR0T0000000000000000';
    private const string KONTAKT = 'pg_01JFQ9K0NTAKT0000000000000';
    private const string NEW = 'pg_01JFQ9NEW00000000000000000';
    private const string FIRST = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z';
    private const string SECOND = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y1A';
    private const string THIRD = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y2B';
    private const string FOURTH = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y3C';

    /** The syscalls that change the disk. The crash sweep kills Publish on entry to each one in turn. */
    private const array WRITES = ['rename', 'renameat', 'renameat2', 'link', 'linkat', 'unlink', 'unlinkat', 'mkdir', 'mkdirat', 'rmdir', 'fsync', 'fdatasync'];

    private const string NEW_PAGE_JSON = <<<'JSON'
        {
            "format": 1,
            "id": "pg_01JFQ9NEW00000000000000000",
            "template": "seite",
            "status": "draft",
            "fields": {
                "title": "Öffnungszeiten"
            }
        }

        JSON;

    public function testPublishingAPageWithBeforeNullCreatesItsFolderAndPageJson(): void
    {
        $this->writeChangeSet(self::FIRST, $this->create());

        [$exitCode, $stdout] = $this->leporello(['publish', self::FIRST]);

        self::assertSame(['result' => 'live', 'id' => self::FIRST, 'seq' => 1], self::decode($stdout));
        self::assertSame(0, $exitCode);
        self::assertSame(self::NEW_PAGE_JSON, $this->read('content/termine/oeffnungszeiten/page.json'));
        self::assertSame(['page.json'], $this->entries('content/termine/oeffnungszeiten'));
    }

    public function testRevertingACreateRemovesTheFolderAndItsPageJson(): void
    {
        $original = $this->tree();
        $this->writeChangeSet(self::FIRST, $this->create());
        $this->leporello(['publish', self::FIRST]);
        $this->writeChangeSet(self::SECOND, self::inverse($this->create()), ['reverts' => self::FIRST]);

        [$exitCode, $stdout] = $this->leporello(['publish', self::SECOND]);

        self::assertSame(['result' => 'live', 'id' => self::SECOND, 'seq' => 2], self::decode($stdout));
        self::assertSame(0, $exitCode);
        self::assertDirectoryDoesNotExist($this->site . '/content/termine/oeffnungszeiten');
        self::assertSame($original, $this->tree());
    }

    public function testAMoveCarriesChildPagesAndARevertMovesThemBackWithoutChangingAByte(): void
    {
        $original = $this->tree();
        $termine = $this->read('content/termine/page.json');
        $kurs = $this->read('content/termine/brotbackkurs/page.json');
        $this->writeChangeSet(self::FIRST, [$this->path(self::TERMINE, 'termine', 'veranstaltungen')]);

        [$exitCode, $stdout] = $this->leporello(['publish', self::FIRST]);

        self::assertSame(['result' => 'live', 'id' => self::FIRST, 'seq' => 1], self::decode($stdout));
        self::assertSame(0, $exitCode);
        self::assertDirectoryDoesNotExist($this->site . '/content/termine');
        self::assertSame($termine, $this->read('content/veranstaltungen/page.json'));
        self::assertSame($kurs, $this->read('content/veranstaltungen/brotbackkurs/page.json'));

        $this->writeChangeSet(self::SECOND, [$this->path(self::TERMINE, 'veranstaltungen', 'termine')], ['reverts' => self::FIRST]);
        [$exitCode] = $this->leporello(['publish', self::SECOND]);

        self::assertSame(0, $exitCode);
        self::assertSame($original, $this->tree());
    }

    public function testAMoveOntoAnExistingPathConflictsAndNothingApplies(): void
    {
        $original = $this->tree();
        $this->writeChangeSet(self::FIRST, [$this->path(self::TERMINE, 'termine', 'kontakt')]);

        [$exitCode, $stdout] = $this->leporello(['publish', self::FIRST]);

        $conflicts = [['page' => self::TERMINE, 'field' => '$path', 'now' => 'termine', 'reason' => 'taken']];
        self::assertSame(['result' => 'conflicted', 'id' => self::FIRST, 'conflicts' => $conflicts], self::decode($stdout));
        self::assertSame(1, $exitCode);
        self::assertSame($original, $this->tree());
        self::assertDirectoryDoesNotExist($this->site . '/content/.changes/log/0000');
        $pending = self::decode($this->read('content/.changes/pending/' . self::FIRST . '.json'));
        self::assertSame('conflicted', $pending['status']);
        self::assertSame($conflicts, $pending['conflicts']);
    }

    public function testDeletingAPageThatStillHasChildPagesConflicts(): void
    {
        $original = $this->tree();
        $this->writeChangeSet(self::FIRST, $this->delete(self::TERMINE, 'termine'));

        [$exitCode, $stdout] = $this->leporello(['publish', self::FIRST]);

        self::assertSame(1, $exitCode);
        self::assertSame(
            ['result' => 'conflicted', 'id' => self::FIRST, 'conflicts' => [['page' => self::TERMINE, 'field' => '$path', 'now' => 'termine', 'reason' => 'hasChildren']]],
            self::decode($stdout),
        );
        self::assertSame($original, $this->tree());
    }

    public function testOneChangeSetDeletesAPageAndItsChildPagesDeepestFirst(): void
    {
        $this->writeChangeSet(self::FIRST, [...$this->delete(self::TERMINE, 'termine'), ...$this->delete(self::KURS, 'termine/brotbackkurs')]);

        [$exitCode, $stdout] = $this->leporello(['publish', self::FIRST]);

        self::assertSame(['result' => 'live', 'id' => self::FIRST, 'seq' => 1], self::decode($stdout));
        self::assertSame(0, $exitCode);
        self::assertSame(['.changes', 'backstube', 'home', 'kontakt'], $this->entries('content'));
    }

    public function testCreatingAPageUnderAMissingParentConflicts(): void
    {
        $this->writeChangeSet(self::FIRST, $this->create('aktuelles/oeffnungszeiten'));

        [$exitCode, $stdout] = $this->leporello(['publish', self::FIRST]);

        self::assertSame(1, $exitCode);
        self::assertSame(
            ['result' => 'conflicted', 'id' => self::FIRST, 'conflicts' => [['page' => self::NEW, 'field' => '$path', 'now' => null, 'reason' => 'noParent']]],
            self::decode($stdout),
        );
        self::assertDirectoryDoesNotExist($this->site . '/content/aktuelles');
    }

    public function testAFieldChangeOnADeletedPageConflicts(): void
    {
        $this->writeChangeSet(self::FIRST, $this->delete(self::KONTAKT, 'kontakt'));
        $this->leporello(['publish', self::FIRST]);
        $this->writeChangeSet(self::SECOND, [['page' => self::KONTAKT, 'field' => 'title', 'before' => 'Kontakt', 'after' => 'Anfahrt']]);

        [$exitCode, $stdout] = $this->leporello(['publish', self::SECOND]);

        self::assertSame(1, $exitCode);
        self::assertSame(
            ['result' => 'conflicted', 'id' => self::SECOND, 'conflicts' => [['page' => self::KONTAKT, 'field' => 'title', 'now' => null, 'reason' => 'noPage']]],
            self::decode($stdout),
        );
    }

    public function testCreatingAPageWithAnInvalidFieldIsRefusedAndNothingApplies(): void
    {
        $original = $this->tree();
        $changes = $this->create();
        $page = json_decode(self::NEW_PAGE_JSON);
        self::assertInstanceOf(\stdClass::class, $page);
        self::assertInstanceOf(\stdClass::class, $page->fields);
        $page->fields->title = null;
        $changes[1]['after'] = $page;
        $this->writeChangeSet(self::FIRST, $changes);

        [$exitCode, $stdout] = $this->leporello(['publish', self::FIRST]);

        self::assertSame(1, $exitCode);
        $answer = self::decode($stdout);
        self::assertSame('invalid', $answer['result']);
        self::assertIsArray($answer['problems']);
        self::assertSame(['page' => self::NEW, 'field' => 'title'], array_intersect_key((array) $answer['problems'][0], ['page' => 0, 'field' => 0]));
        self::assertSame($original, $this->tree());
    }

    public function testAPathOutsideTheUrlTreeIsRefused(): void
    {
        $original = $this->tree();
        $this->writeChangeSet(self::FIRST, [$this->path(self::KONTAKT, 'kontakt', '../kontakt')]);

        [$exitCode, $stdout] = $this->leporello(['publish', self::FIRST]);

        self::assertSame(1, $exitCode);
        $error = self::decode($stdout)['error'];
        self::assertIsString($error);
        self::assertStringContainsString('$path', $error);
        self::assertSame($original, $this->tree());
    }

    public function testCheckIsCleanAfterPagesAreCreatedMovedAndDeleted(): void
    {
        $this->writeChangeSet(self::FIRST, $this->create());
        $this->writeChangeSet(self::SECOND, [$this->path(self::TERMINE, 'termine', 'veranstaltungen')]);
        $this->writeChangeSet(self::THIRD, [['page' => self::KONTAKT, 'field' => 'title', 'before' => 'Kontakt', 'after' => 'Anfahrt']]);
        foreach ([self::FIRST, self::SECOND, self::THIRD] as $id) {
            $this->leporello(['publish', $id]);
        }
        $this->writeChangeSet(self::FOURTH, $this->delete(self::KONTAKT, 'kontakt'));
        [$published] = $this->leporello(['publish', self::FOURTH]);

        [$exitCode, $stdout] = $this->leporello(['check']);

        self::assertSame(0, $published);
        self::assertSame([], self::decode($stdout)['drift']);
        self::assertSame(0, $exitCode);
    }

    public function testCheckReportsAPageMovedByHand(): void
    {
        $this->writeChangeSet(self::FIRST, $this->create());
        $this->leporello(['publish', self::FIRST]);
        rename("$this->site/content/termine/oeffnungszeiten", "$this->site/content/oeffnungszeiten");

        [$exitCode, $stdout] = $this->leporello(['check']);

        self::assertSame(1, $exitCode);
        self::assertSame(
            [[
                'path' => 'content/oeffnungszeiten/page.json',
                'page' => self::NEW,
                'field' => '$path',
                'lang' => 'de',
                'now' => 'oeffnungszeiten',
                'after' => 'termine/oeffnungszeiten',
                'seq' => 1,
                'id' => self::FIRST,
            ]],
            self::decode($stdout)['drift'],
        );
    }

    /**
     * What someone does by hand between a crash and its recovery stays, and `adopt` records it.
     *
     * @return iterable<string, array{string, \Closure(string): mixed, list<string>, list<string>}> the case,
     *     the hand edit in the Site's folder, the paths there after recovery, and the Fields `adopt` records
     */
    public static function handEdits(): iterable
    {
        $write = static fn (string $file, string $from, string $to): \Closure => static fn (string $site) => file_put_contents("$site/$file", str_replace($from, $to, (string) file_get_contents("$site/$file")));
        yield 'a Page to delete was edited' => ['delete', $write('content/kontakt/page.json', '"Kontakt"', '"Von Hand"'), ['kontakt/page.json'], ['$page', '$path']];
        yield 'a Page to delete got a child Page' => ['delete', static function (string $site): void {
            mkdir("$site/content/kontakt/anfahrt");
            file_put_contents("$site/content/kontakt/anfahrt/page.json", self::NEW_PAGE_JSON);
        }, ['kontakt/page.json', 'kontakt/anfahrt/page.json'], ['$page', '$path']];
        yield 'a Page to move was moved elsewhere' => ['move', static fn (string $site) => rename("$site/content/termine", "$site/content/kalender"), ['kalender/page.json', 'kalender/brotbackkurs/page.json'], ['$path']];
        yield 'another Page sits where one is to be created' => ['create', static function (string $site): void {
            mkdir("$site/content/termine/oeffnungszeiten");
            file_put_contents("$site/content/termine/oeffnungszeiten/page.json", str_replace(self::NEW, 'pg_01JFQ9HAND0000000000000000', self::NEW_PAGE_JSON));
        }, ['termine/oeffnungszeiten/page.json'], ['$path', '$page']];
    }

    /**
     * @param \Closure(string): mixed $edit
     * @param list<string> $there
     * @param list<string> $adopted
     */
    #[DataProvider('handEdits')]
    public function testRecoveryKeepsWhatWasChangedByHandSinceTheCrash(string $case, \Closure $edit, array $there, array $adopted): void
    {
        $this->writeChangeSet(self::FIRST, match ($case) {
            'create' => $this->create(),
            'move' => [$this->path(self::TERMINE, 'termine', 'veranstaltungen')],
            default => $this->delete(self::KONTAKT, 'kontakt'),
        });
        $this->killOnceLive(self::FIRST);
        $edit($this->site);
        $byHand = array_map(fn (string $path): string => $this->read("content/$path"), $there);

        [$exitCode, $stdout] = $this->leporello(['adopt']);

        self::assertSame([0, 'live'], [$exitCode, self::decode($stdout)['result'] ?? null], $stdout);
        self::assertSame($byHand, array_map(fn (string $path): string => $this->read("content/$path"), $there));
        self::assertFileDoesNotExist("$this->site/content/.changes/pending/" . self::FIRST . '.json');
        $changes = self::decode($this->read('content/.changes/log/0000/00000002.json'))['changes'];
        self::assertIsArray($changes);
        self::assertEqualsCanonicalizing($adopted, array_column($changes, 'field'));
        self::assertSame(['result' => 'clean'], self::decode($this->leporello(['adopt'])[1]));
    }

    /** @return iterable<string, array{string}> */
    public static function crashCases(): iterable
    {
        yield 'create' => ['create'];
        yield 'move' => ['move'];
        yield 'delete' => ['delete'];
    }

    /**
     * Kills Publish on entry to each write syscall in turn, then recovers with a plain `publish`. Every run must
     * end on the clean run's tree, and a second recovery must change nothing.
     */
    #[DataProvider('crashCases')]
    public function testAKillAtEveryCrashPointConvergesOnTheCleanRun(string $case): void
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            self::markTestSkipped('The crash sweep injects kills with strace, which needs Linux.');
        }
        $strace = trim((string) shell_exec('command -v strace'));
        self::assertNotSame('', $strace, 'The crash sweep needs strace on the PATH.');

        $changes = match ($case) {
            'create' => $this->create(),
            'move' => [$this->path(self::TERMINE, 'termine', 'veranstaltungen')],
            default => $this->delete(self::KONTAKT, 'kontakt'),
        };
        $fixture = $this->site;
        $trace = sys_get_temp_dir() . '/leporello-trace-' . bin2hex(random_bytes(6));

        $this->site = $fixture . "-clean";
        self::copyTree($fixture, $this->site);
        $this->writeChangeSet(self::FIRST, $changes);
        $this->leporello(['publish', self::FIRST], wrapper: [$strace, '-qq', '-o', $trace, '-e', 'trace=' . self::syscalls()]);
        $clean = $this->tree(withChanges: true);
        self::removeTree($this->site);

        $points = [];
        foreach (file($trace) ?: [] as $line) {
            if (preg_match('/\A(\w+)\(/', $line, $match) === 1) {
                $points[$match[1]] = ($points[$match[1]] ?? 0) + 1;
            }
        }
        unlink($trace);
        self::assertGreaterThan(5, array_sum($points), 'The clean run should pass several crash points.');

        $killed = 0;
        foreach ($points as $syscall => $count) {
            for ($n = 1; $n <= $count; $n++) {
                $this->site = "$fixture-$syscall-$n";
                self::copyTree($fixture, $this->site);
                $this->writeChangeSet(self::FIRST, $changes);

                [, $stdout] = $this->leporello(['publish', self::FIRST], wrapper: [$strace, '-qq', '-o', '/dev/null', '-e', "inject=$syscall:signal=KILL:when=$n"]);
                self::assertSame('', $stdout, "$syscall #$n: the injected kill did not stop Publish");
                $killed++;

                [$exitCode] = $this->leporello(['publish', self::FIRST]);
                self::assertSame(0, $exitCode, "$syscall #$n: recovery failed");
                self::assertSame($clean, $this->tree(withChanges: true), "$syscall #$n: recovery did not converge on the clean run");

                $this->leporello(['publish', self::FIRST]);
                self::assertSame($clean, $this->tree(withChanges: true), "$syscall #$n: a second recovery changed the tree");
                self::removeTree($this->site);
            }
        }
        $this->site = $fixture;
        self::assertSame(array_sum($points), $killed);
    }

    /** @return list<array<string, mixed>> the `$path` and `$page` changes that create the new Page */
    private function create(string $path = 'termine/oeffnungszeiten'): array
    {
        return [
            ['page' => self::NEW, 'field' => '$path', 'before' => null, 'after' => $path],
            ['page' => self::NEW, 'field' => '$page', 'before' => null, 'after' => json_decode(self::NEW_PAGE_JSON)],
        ];
    }

    /** @return list<array<string, mixed>> the `$path` and `$page` changes that delete a Page of the fixture */
    private function delete(string $page, string $path): array
    {
        return [
            ['page' => $page, 'field' => '$path', 'before' => $path, 'after' => null],
            ['page' => $page, 'field' => '$page', 'before' => json_decode($this->read("content/$path/page.json")), 'after' => null],
        ];
    }

    /** @return array<string, mixed> */
    private function path(string $page, string $before, string $after): array
    {
        return ['page' => $page, 'field' => '$path', 'before' => $before, 'after' => $after];
    }

    /**
     * @param list<array<string, mixed>> $changes
     * @return list<array<string, mixed>>
     */
    private static function inverse(array $changes): array
    {
        return array_map(static fn (array $change) => ['before' => $change['after'], 'after' => $change['before']] + $change, $changes);
    }

    /**
     * Written without the lock, as the panel and the MCP server create pending Change sets.
     *
     * @param list<array<string, mixed>> $changes
     * @param array<string, string> $extra
     */
    private function writeChangeSet(string $id, array $changes, array $extra = []): void
    {
        @mkdir($this->site . '/content/.changes/pending');
        $changeSet = ['id' => $id, 'status' => 'editing', 'format' => 1, 'author' => 'user:anna', ...$extra, 'changes' => $changes];
        file_put_contents(
            $this->site . "/content/.changes/pending/$id.json",
            json_encode($changeSet, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n",
        );
    }

    /**
     * Every folder and file under `content/`, with the bytes of each file. With $withChanges it includes
     * `.changes/` too, except `tmp/`, which is never Content, and each log entry's `appliedAt`, which is a clock.
     *
     * @return array<string, string|null> relative path => bytes, or null for a folder
     */
    private function tree(bool $withChanges = false, string $folder = 'content'): array
    {
        $tree = [];
        foreach ($this->entries($folder) as $entry) {
            $path = "$folder/$entry";
            if ($path === 'content/.changes/tmp' || ($path === 'content/.changes' && !$withChanges)) {
                continue;
            }
            if (is_dir("$this->site/$path")) {
                $tree[$path] = null;
                $tree += $this->tree($withChanges, $path);
            } else {
                $tree[$path] = (string) preg_replace('/"appliedAt": "[^"]*"/', '"appliedAt": "…"', $this->read($path));
            }
        }

        return $tree;
    }

    /** @return list<string> */
    private function entries(string $folder): array
    {
        return array_values(array_diff(scandir("$this->site/$folder") ?: [], ['.', '..']));
    }

    private static function syscalls(): string
    {
        return implode(',', array_map(static fn (string $syscall) => "?$syscall", self::WRITES));
    }
}
