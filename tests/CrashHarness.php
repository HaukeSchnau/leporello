<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Assert;

/**
 * The crash sweep's tools, for a test that uses FixtureSite: snapshots of the Site to restore before
 * each kill, the crash points a traced run passes, and the Content files compared across runs.
 */
trait CrashHarness
{
    /** @var list<string> the folders this test made beside the Site */
    private array $snapshots = [];

    private function removeSnapshots(): void
    {
        foreach ($this->snapshots as $snapshot) {
            self::removeTree($snapshot);
        }
    }

    /**
     * Publishes the pending Change set $id and kills it the moment its log entry exists: it is live, and
     * no Page has changed yet.
     */
    private function killOnceLive(string $id): void
    {
        $before = $this->snapshot();
        [, , $trace] = $this->leporello(['publish', $id], ['LEPORELLO_TEST_TRACE' => '1']);
        $this->restore($before);
        self::removeTree((string) array_pop($this->snapshots));
        $linked = array_search('linked', self::crashPoints($trace), true);
        Assert::assertIsInt($linked, $trace);

        Assert::assertSame(9, $this->leporello(['publish', $id], ['LEPORELLO_TEST_CRASH_AT' => (string) $linked])[0]);
        Assert::assertFileExists("$this->site/content/.changes/pending/$id.json");
    }

    /** @return array<int, string> crash point names by number, from a run with `LEPORELLO_TEST_TRACE` */
    private static function crashPoints(string $trace): array
    {
        preg_match_all('/^crash point (\d+) (\S+) \d+$/m', $trace, $matches, PREG_SET_ORDER);
        $points = [];
        foreach ($matches as [, $n, $name]) {
            $points[(int) $n] = $name;
        }

        return $points;
    }

    /** @return array<string, string> every file of the Content that matters, by path: Pages, pending and log */
    private function tree(): array
    {
        $files = [];
        $content = $this->site . '/content';
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($content, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            Assert::assertInstanceOf(\SplFileInfo::class, $file);
            $path = substr($file->getPathname(), strlen($content) + 1);
            if ($file->isFile() && preg_match('#\A\.changes/(tmp/|lock\z|lock\.d/)#', $path) !== 1) {
                $files[$path] = (string) file_get_contents($file->getPathname());
            }
        }
        ksort($files);

        return $files;
    }

    private function snapshot(): string
    {
        $snapshot = $this->site . '-snapshot-' . count($this->snapshots);
        self::copyTree($this->site, $snapshot);
        $this->snapshots[] = $snapshot;

        return $snapshot;
    }

    private function restore(string $snapshot): void
    {
        self::removeTree($this->site);
        self::copyTree($snapshot, $this->site);
    }
}
