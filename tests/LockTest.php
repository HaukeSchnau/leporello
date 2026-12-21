<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Seam 1: many `leporello publish` processes at once against one Page, under the `flock` lock and
 * the `mkdir` lock. The bar is the change-log spike's 20-writer storm. Raise LEPORELLO_STORM_SAVES
 * for a longer run; the spike ran 200 saves per writer.
 */
final class LockTest extends TestCase
{
    use FixtureSite {
        setUp as copyFixture;
        tearDown as removeFixture;
    }

    private const string PAGE = 'pg_01JFQ9H0ME0000000000000000';
    private const int WRITERS = 20;

    private string $runs;
    private int $started = 0;

    protected function setUp(): void
    {
        $this->copyFixture();
        $this->runs = $this->site . '-runs';
        mkdir($this->runs);
        foreach (['pending', 'log', 'tmp'] as $folder) {
            @mkdir($this->site . "/content/.changes/$folder");
        }
        $fields = ['title' => 'Backstube Möwe', 'counter' => '0'];
        $declared = "Text::make('title', 'Titel'), Text::make('counter', 'Zähler')";
        for ($i = 1; $i <= self::WRITERS; $i++) {
            $fields[self::writerField($i)] = '0';
            $declared .= sprintf(", Text::make('%s', 'Schreiber %d')", self::writerField($i), $i);
        }
        file_put_contents($this->site . '/site/schema.php', <<<PHP
            <?php

            declare(strict_types=1);

            use Leporello\\Schema\\Site;
            use Leporello\\Schema\\Template;
            use Leporello\\Schema\\Text;

            return Site::make()->languages('de')->templates(Template::make('seite', 'Seite')->fields($declared));

            PHP);
        file_put_contents($this->site . '/content/home/page.json', json_encode(
            ['format' => 1, 'id' => self::PAGE, 'template' => 'seite', 'status' => 'listed', 'fields' => $fields],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        ) . "\n");
    }

    protected function tearDown(): void
    {
        $this->removeFixture();
        self::removeTree($this->runs);
    }

    /** @return array<string, array{'flock'|'mkdir'}> */
    public static function locks(): array
    {
        return ['flock' => ['flock'], 'mkdir' => ['mkdir']];
    }

    /** @param 'flock'|'mkdir' $mode */
    #[DataProvider('locks')]
    public function testConcurrentWritersLoseNoUpdateAndTearNoFile(string $mode): void
    {
        $this->chooseLock($mode);
        $lock = [];
        $saves = self::saves();
        $readers = [$this->start('reader', ['content/home/page.json'], $lock), $this->start('reader', ['content/home/page.json'], $lock)];
        $writers = [];
        for ($i = 1; $i <= self::WRITERS; $i++) {
            $writers[] = $this->start('writer', [self::writerField($i), (string) $saves], $lock);
        }

        $writerStats = array_map($this->finish(...), $writers);
        touch("$this->runs/stop");
        $readerStats = array_map($this->finish(...), $readers);

        $expected = self::WRITERS * $saves;
        self::assertSame(0, array_sum(array_column($writerStats, 'errors')));
        self::assertSame($expected, array_sum(array_column($writerStats, 'saves')));
        self::assertSame(0, array_sum(array_column($writerStats, 'torn')), 'a writer read a torn page.json');
        self::assertSame(0, array_sum(array_column($readerStats, 'torn')), 'a reader read a torn page.json');
        self::assertGreaterThan(0, array_sum(array_column($readerStats, 'reads')));

        $log = $this->log();
        self::assertSame(range(1, $expected), array_column($log, 'seq'), 'seq is not contiguous');
        self::assertCount($expected, array_unique(array_column($log, 'id')), 'a Change set is in the log twice');

        $page = $this->fields();
        self::assertSame((string) $expected, $page['counter']);
        for ($i = 1; $i <= self::WRITERS; $i++) {
            self::assertSame((string) $saves, $page[self::writerField($i)], self::writerField($i) . ' lost a save');
        }

        // Every entry went live against the value its `before` names, and the log replays to page.json.
        $replayed = $this->initialFields();
        foreach ($log as $entry) {
            foreach ($entry['changes'] as $change) {
                self::assertSame($replayed[$change['field']], $change['before'], "seq {$entry['seq']} went live with a stale before");
                $replayed[$change['field']] = $change['after'];
            }
        }
        self::assertSame($replayed, $page);
        self::assertSame([], $this->pending());
    }

    public function testAnExpiredLeaseIsStolenWithoutTwoHoldersOverlapping(): void
    {
        // A live holder can stall for seconds on a loaded test host, so it gets a full lease.
        $this->chooseLock('mkdir');
        $lock = ['LEPORELLO_LOCK_LEASE' => '30'];
        $dead = 'cs_01JFZ00000000000000000DEAD';
        $this->writePending($dead, 'title', 'Backstube Möwe', 'Tot');
        $ids = [];
        for ($i = 1; $i <= 8; $i++) {
            $ids[] = $id = sprintf('cs_01JFZ0000000000000000000%02d', $i);
            $this->writePending($id, self::writerField($i), '0', '1');
        }

        [$exitCode] = $this->leporello(['publish', $dead], $lock + ['LEPORELLO_TEST_CRASH_AT' => '1']);

        self::assertSame(9, $exitCode);
        $claims = glob($this->site . '/content/.changes/lock.d/*') ?: [];
        self::assertCount(1, $claims, 'the dead holder left its lock behind');
        // The dead holder took the lock 27 s ago, so its lease runs out 3 to 4 s from now.
        touch($claims[0], time() - 27);

        $started = hrtime(true);
        $holders = [];
        foreach ($ids as $id) {
            $holders[] = $this->startLeporello($id, $lock + ['LEPORELLO_TEST_TRACE' => '1']);
        }
        $held = [];
        foreach ($holders as [$process, $stdout, $stderr]) {
            self::assertSame(0, proc_close($process), file_get_contents($stdout) . file_get_contents($stderr));
            self::assertSame('live', self::decode((string) file_get_contents($stdout))['result']);
            preg_match_all('/^crash point \d+ (locked|unlocking) (\d+)$/m', (string) file_get_contents($stderr), $matches);
            self::assertSame(['locked', 'unlocking'], $matches[1]);
            $held[] = [(int) $matches[2][0], (int) $matches[2][1]];
        }

        sort($held);
        self::assertGreaterThan(2_000_000_000, $held[0][0] - $started, 'the lock was taken before the lease ran out');
        for ($i = 1; $i < count($held); $i++) {
            self::assertGreaterThan($held[$i - 1][1], $held[$i][0], 'two holders overlapped');
        }
        self::assertSame(range(1, 8), array_column($this->log(), 'seq'));
        self::assertDirectoryDoesNotExist($this->site . '/content/.changes/lock.d');

        [$exitCode, $stdout] = $this->leporello(['publish', $dead], $lock);

        self::assertSame(0, $exitCode);
        self::assertSame(['result' => 'live', 'id' => $dead, 'seq' => 9], self::decode($stdout));
    }

    /** @param 'flock'|'mkdir' $mode */
    #[DataProvider('locks')]
    public function testConcurrentUpdatesToOnePendingFileNeverInterleave(string $mode): void
    {
        $this->chooseLock($mode);
        $lock = [];
        $stale = 'cs_01JFZ0000000000000000STA1E';
        $this->writePending($stale, 'counter', 'stale', 'never');
        $reader = $this->start('reader', ["content/.changes/pending/$stale.json"], $lock);
        $updaters = [];
        for ($i = 0; $i < 4; $i++) {
            $updaters[] = $this->start('updater', [$stale], $lock);
        }
        $writers = [];
        for ($i = 1; $i <= 8; $i++) {
            $writers[] = $this->start('writer', [self::writerField($i), (string) self::saves()], $lock);
        }

        $writerStats = array_map($this->finish(...), $writers);
        touch("$this->runs/stop");
        $updaterStats = array_map($this->finish(...), $updaters);
        $readerStats = $this->finish($reader);
        [, $stdout] = $this->leporello(['publish', $stale], $lock);

        self::assertSame(0, array_sum(array_column($writerStats, 'errors')));
        self::assertSame(0, array_sum(array_column($updaterStats, 'errors')));
        self::assertGreaterThan(0, array_sum(array_column($updaterStats, 'publishes')));
        self::assertSame(0, $readerStats['torn'], 'a read saw part of an update');
        self::assertIsArray($readerStats['versions']);
        self::assertGreaterThan(1, count($readerStats['versions']));

        // Each version is one whole Change set, and a later version never reports an older counter.
        $seen = -1;
        foreach ($readerStats['versions'] as $version) {
            self::assertIsString($version);
            $changeSet = self::decode($version);
            self::assertSame($stale, $changeSet['id']);
            if ($changeSet['status'] === 'editing') {
                self::assertSame(-1, $seen, 'the editing version came back after an update');
                continue;
            }
            self::assertSame('conflicted', $changeSet['status']);
            self::assertIsArray($changeSet['conflicts']);
            self::assertIsArray($changeSet['conflicts'][0]);
            self::assertIsString($changeSet['conflicts'][0]['now']);
            $now = (int) $changeSet['conflicts'][0]['now'];
            self::assertGreaterThanOrEqual($seen, $now, 'an update written against an older page.json landed after a newer one');
            $seen = $now;
        }

        $answer = self::decode($stdout);
        self::assertSame('conflicted', $answer['result']);
        self::assertSame([['page' => self::PAGE, 'field' => 'counter', 'now' => $this->fields()['counter']]], $answer['conflicts']);
        self::assertNotContains($stale, array_column($this->log(), 'id'));
    }

    private static function saves(): int
    {
        return (int) (getenv('LEPORELLO_STORM_SAVES') ?: 3);
    }

    private static function writerField(int $i): string
    {
        return sprintf('w%02d', $i);
    }

    /**
     * Starts a process of tests/storm.php in the background.
     *
     * @param list<string> $arguments the role's arguments, without the Site and the stop file
     * @param array<string, string> $env
     * @return array{resource, string} the process and the file its JSON lands in
     */
    private function start(string $role, array $arguments, array $env): array
    {
        $output = "$this->runs/" . ++$this->started . '.json';
        $arguments = [$role, $this->site, ...$arguments];
        if ($role !== 'writer') {
            $arguments[] = "$this->runs/stop";
        }
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/storm.php', ...$arguments],
            [1 => ['file', $output, 'w'], 2 => ['file', "$output.err", 'w']],
            $pipes,
            null,
            $env + getenv(),
        );
        self::assertIsResource($process);

        return [$process, $output];
    }

    /**
     * @param array{resource, string} $started
     * @return array<mixed>
     */
    private function finish(array $started): array
    {
        [$process, $output] = $started;
        self::assertSame(0, proc_close($process), (string) file_get_contents("$output.err"));

        return self::decode((string) file_get_contents($output));
    }

    /**
     * @param array<string, string> $env
     * @return array{resource, string, string} the process and the files its stdout and stderr land in
     */
    private function startLeporello(string $id, array $env): array
    {
        $stdout = "$this->runs/$id.out";
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/bin/leporello', 'publish', $id],
            [1 => ['file', $stdout, 'w'], 2 => ['file', "$stdout.err", 'w']],
            $pipes,
            $this->site,
            $env + getenv(),
        );
        self::assertIsResource($process);

        return [$process, $stdout, "$stdout.err"];
    }

    /** @return list<array{seq: int, id: string, changes: list<array{field: string, before: string, after: string}>}> */
    private function log(): array
    {
        $files = glob($this->site . '/content/.changes/log/*/*.json') ?: [];
        sort($files);
        $log = [];
        foreach ($files as $file) {
            /** @var array{seq: int, id: string, changes: list<array{field: string, before: string, after: string}>} $entry */
            $entry = self::decode((string) file_get_contents($file));
            $log[] = $entry;
        }

        return $log;
    }

    /** @return array<string, string> */
    private function fields(): array
    {
        /** @var array{fields: array<string, string>} $page */
        $page = self::decode($this->read('content/home/page.json'));

        return $page['fields'];
    }

    /** @return array<string, string> */
    private function initialFields(): array
    {
        $fields = ['title' => 'Backstube Möwe', 'counter' => '0'];
        for ($i = 1; $i <= self::WRITERS; $i++) {
            $fields[self::writerField($i)] = '0';
        }

        return $fields;
    }

    /** @return list<string> */
    private function pending(): array
    {
        return array_values(array_diff(scandir($this->site . '/content/.changes/pending') ?: [], ['.', '..']));
    }

    private function writePending(string $id, string $field, string $before, string $after): void
    {
        file_put_contents($this->site . "/content/.changes/pending/$id.json", json_encode([
            'id' => $id,
            'status' => 'editing',
            'format' => 1,
            'author' => 'user:anna',
            'changes' => [['page' => self::PAGE, 'field' => $field, 'before' => $before, 'after' => $after]],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    }
}
