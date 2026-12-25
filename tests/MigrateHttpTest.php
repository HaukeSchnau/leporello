<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Seam 2: a release that needs a newer content format migrates on the first PHP request that finds
 * the format behind. While a migration holds the Site lock, visitors get the cached page, or a 503
 * with `Retry-After` where the cache has none.
 */
final class MigrateHttpTest extends TestCase
{
    use Webspace {
        setUp as private setUpWebspace;
    }

    private const string BACKSTUBE = 'pg_01JFQ9ABSCHN1TTE0000000000';
    private const string HERO = 'inhalt/se_01JFQA0HER0000000000000000';
    private const string LATER = 'cs_01JFZ000000000000000000002';

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->releaseWithoutSteps();
        $this->restartServer([]);
    }

    /** @return array<string, array{'flock'|'mkdir'}> */
    public static function lockModes(): array
    {
        return ['flock' => ['flock'], 'mkdir lock' => ['mkdir']];
    }

    /** @param 'flock'|'mkdir' $lockMode */
    #[DataProvider('lockModes')]
    public function testWhileTheLockIsHeldVisitorsGetCachedPagesAndThenARequestMigrates(string $lockMode): void
    {
        $cached = $this->get('/backstube/');
        self::assertSame(200, $cached['status'], $this->serverLog());
        self::assertFileExists("$this->site/cache/backstube/index.html");

        // The Deploy switches to a release that needs format 2.
        $this->chooseLock($lockMode);
        $this->restartServer(['LEPORELLO_TEST_MIGRATIONS' => __DIR__ . '/fixtures/migrations/rename']);
        // A migration in progress holds the Site lock.
        $release = $this->holdLock($lockMode);

        $meanwhile = $this->get('/backstube/');
        $uncached = $this->get('/kontakt/');

        $release();
        self::assertSame(200, $meanwhile['status'], $this->serverLog());
        self::assertSame($cached['body'], $meanwhile['body']);
        self::assertSame(503, $uncached['status']);
        self::assertSame('5', $uncached['headers']['retry-after'] ?? null);
        self::assertSame(1, $this->format());

        $migrated = $this->get('/kontakt/');

        self::assertSame(200, $migrated['status'], $this->serverLog());
        self::assertStringContainsString('<h1 data-field="title">Kontakt</h1>', $migrated['body']);
        self::assertSame(2, $this->format());
        $entry = self::decode($this->read('content/.changes/log/0000/00000001.json'));
        self::assertSame(['system:migrate', 2], [$entry['author'], $entry['to']]);
        self::assertStringContainsString('"ueberschrift": "Brot vom Hafen"', $this->read('content/backstube/page.json'));
    }

    public function testAChangeSetThatFallsDueAsTheReleaseChangesGoesLiveAtTheNewFormatOnTheRequestThatMigrates(): void
    {
        $this->writePending(self::LATER, [[self::BACKSTUBE, self::HERO . '/titel', 'Brot vom Hafen', 'Brot von der Küste']], '2027-12-20T00:00:00Z');
        $this->restartServer(['LEPORELLO_TEST_NOW' => '2027-12-19T12:00:00Z']);
        self::assertSame(200, $this->get('/backstube/')['status'], $this->serverLog());
        self::assertSame(strtotime('2027-12-20T00:00:00Z') . "\n", $this->read('cache/.wake'));

        // The Deploy switches to a release that needs format 2 just after the deadline.
        $this->renameInSchema();
        $this->restartServer(['LEPORELLO_TEST_MIGRATIONS' => __DIR__ . '/fixtures/migrations/rename', 'LEPORELLO_TEST_NOW' => '2027-12-20T00:00:05Z']);

        $at = $this->get('/backstube/');

        self::assertSame(200, $at['status'], $this->serverLog());
        $step = self::decode($this->read('content/.changes/log/0000/00000001.json'));
        self::assertFileExists("$this->site/content/.changes/log/0000/00000002.json", 'The scheduled Change set did not go live.');
        $later = self::decode($this->read('content/.changes/log/0000/00000002.json'));
        self::assertSame(['system:migrate', self::LATER, 2], [$step['author'], $later['id'], $later['format']]);
        self::assertSame([self::HERO . '/ueberschrift'], array_column(self::listOf($later['changes']), 'field'));
        self::assertStringContainsString('"ueberschrift": "Brot von der Küste"', $this->read('content/backstube/page.json'));
        self::assertSame("none\n", $this->read('cache/.wake'));
    }

    public function testTheCronTickMigratesBeforeItAppliesWhatIsDue(): void
    {
        $this->writePending(self::LATER, [[self::BACKSTUBE, self::HERO . '/titel', 'Brot vom Hafen', 'Brot von der Küste']], '2027-12-20T00:00:00Z');
        $this->restartServer(['LEPORELLO_TEST_NOW' => '2027-12-19T12:00:00Z']);
        self::assertSame(200, $this->get('/backstube/')['status'], $this->serverLog());
        $this->renameInSchema();
        $this->restartServer(['LEPORELLO_TEST_MIGRATIONS' => __DIR__ . '/fixtures/migrations/rename', 'LEPORELLO_TEST_NOW' => '2027-12-20T00:00:05Z']);

        $tick = $this->get('/_leporello/tick');

        self::assertSame([200, ['published' => 1]], [$tick['status'], self::decode($tick['body'])], $this->serverLog());
        $later = self::decode($this->read('content/.changes/log/0000/00000002.json'));
        self::assertSame([self::LATER, 2], [$later['id'], $later['format']]);
        self::assertSame(2, self::decode($this->read('content/.changes/format.json'))['format']);
    }

    public function testAStepThatChangesNothingVisitorsSeeKeepsTheWakeUpAndBringsTheCacheToTheHead(): void
    {
        $this->writePending(self::LATER, [[self::BACKSTUBE, self::HERO . '/titel', 'Brot vom Hafen', 'Brot von der Küste']], '2028-01-02T00:00:00Z');
        $this->restartServer(['LEPORELLO_TEST_NOW' => '2027-12-19T12:00:00Z']);
        foreach (['/', '/backstube/', '/kontakt/', '/termine/', '/termine/brotbackkurs/'] as $path) {
            self::assertSame(200, $this->get($path)['status'], $this->serverLog());
        }
        $cached = $this->cached();
        $wake = $this->read('cache/.wake');
        $htaccess = $this->read('.htaccess');
        self::assertSame(strtotime('2028-01-02T00:00:00Z') . "\n", $wake);

        [$exitCode, $stdout] = $this->leporello(['migrate'], ['LEPORELLO_TEST_MIGRATIONS' => __DIR__ . '/fixtures/migrations/identity', 'LEPORELLO_TEST_NOW' => '2027-12-19T12:00:01Z']);

        self::assertSame(0, $exitCode, $stdout);
        $step = self::listOf(self::listOf(self::decode($stdout)['steps'])[0] ?? null);
        self::assertSame([1, 1, 2], [$step['seq'], $step['from'], $step['to']], $stdout);
        self::assertSame("1\n", $this->read('cache/.seq'), 'The step\'s one cache refresh did not catch up with the log.');
        self::assertSame($wake, $this->read('cache/.wake'));
        self::assertSame($htaccess, $this->read('.htaccess'));
        foreach (['/', '/backstube/', '/kontakt/', '/termine/', '/termine/brotbackkurs/'] as $path) {
            $this->get($path);
        }
        self::assertSame($cached, $this->cached(), 'Every Page renders as it did before the step.');
        self::assertSame($wake, $this->read('cache/.wake'));
    }

    /** @return array<string, string> each cached page's HTML by its path in `cache/` */
    private function cached(): array
    {
        $cached = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$this->site/cache", \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo && $file->getFilename() === 'index.html') {
                $cached[substr($file->getPathname(), strlen("$this->site/cache"))] = (string) file_get_contents($file->getPathname());
            }
        }
        ksort($cached);

        return $cached;
    }

    /**
     * An approved Change set at format 1 to the fixture's Pages.
     *
     * @param list<array{string, string, mixed, mixed}> $changes page, field, before and after
     */
    private function writePending(string $id, array $changes, ?string $publishAt = null): void
    {
        $changes = array_map(static fn (array $change) => ['page' => $change[0], 'field' => $change[1], 'before' => $change[2], 'after' => $change[3]], $changes);
        @mkdir("$this->site/content/.changes/pending", 0777, true);
        file_put_contents("$this->site/content/.changes/pending/$id.json", json_encode(
            ['id' => $id, 'status' => 'approved', 'format' => 1, 'author' => 'user:anna'] + ($publishAt === null ? [] : ['publishAt' => $publishAt]) + ['changes' => $changes],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        ) . "\n");
    }

    /** The new release's Schema, which calls the hero's `titel` `ueberschrift`, and its hero template, which reads it. */
    private function renameInSchema(): void
    {
        $file = $this->release() . '/site/schema.php';
        $schema = (string) file_get_contents($file);
        $renamed = str_replace("Text::make('titel', 'Überschrift')->required()", "Text::make('ueberschrift', 'Überschrift')->required()", $schema);
        self::assertNotSame($schema, $renamed);
        file_put_contents($file, $renamed);
        $hero = $this->release() . '/site/sections/hero.php';
        file_put_contents($hero, str_replace('$section->titel', '$section->ueberschrift', (string) file_get_contents($hero)));
    }

    /** @return array<mixed> */
    private static function listOf(mixed $value): array
    {
        self::assertIsArray($value);

        return $value;
    }

    /** Takes the Site lock as another process would, and returns what releases it. */
    private function holdLock(string $mode): \Closure
    {
        $changes = "$this->site/content/.changes";
        if ($mode === 'mkdir') {
            mkdir("$changes/lock.d");
            touch("$changes/lock.d/0123456789abcdef");

            return static function () use ($changes): void {
                unlink("$changes/lock.d/0123456789abcdef");
                rmdir("$changes/lock.d");
            };
        }
        $lock = fopen("$changes/lock", 'c');
        self::assertIsResource($lock);
        self::assertTrue(flock($lock, LOCK_EX));

        return static function () use ($lock): void {
            flock($lock, LOCK_UN);
            fclose($lock);
        };
    }

    private function format(): mixed
    {
        return self::decode($this->read('content/.changes/format.json'))['format'];
    }
}
