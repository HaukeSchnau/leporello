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
    use Webspace;

    /** @return array<string, array{string}> */
    public static function lockModes(): array
    {
        return ['flock' => ['flock'], 'mkdir lock' => ['mkdir']];
    }

    #[DataProvider('lockModes')]
    public function testWhileTheLockIsHeldVisitorsGetCachedPagesAndThenARequestMigrates(string $lockMode): void
    {
        $cached = $this->get('/backstube/');
        self::assertSame(200, $cached['status'], $this->serverLog());
        self::assertFileExists("$this->site/cache/backstube/index.html");

        // The Deploy switches to a release that needs format 2.
        $this->restartServer(['LEPORELLO_TEST_MIGRATIONS' => __DIR__ . '/fixtures/migrations/rename', 'LEPORELLO_LOCK' => $lockMode]);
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
