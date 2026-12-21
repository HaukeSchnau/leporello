<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Seam 1: `leporello prune` and `leporello redact`, the two ways history leaves a Site. Pruning drops
 * whole log buckets from the oldest end and the media bytes only they name; redact rewrites the old
 * values of one Field for an erasure request. Afterwards the log must still replay and `check` must
 * find no drift.
 */
final class RetentionTest extends TestCase
{
    use FixtureSite;
    use LogHistory;
    use TestImages;

    private const string MEDIA = __DIR__ . '/fixtures/media';
    private const string KURS = 'pg_01JFQ9BR0T0000000000000000';

    public function testPruningDropsWholeBucketsFromTheOldestEndAndTheLogStillReplays(): void
    {
        $this->plantHistory(1996);
        $id = $this->importMedia(self::MEDIA . '/foto.jpg');                       // seq 1997
        $first = $this->currentVersion($id);
        $this->replaceMedia($id, self::MEDIA . '/foto-neu.jpg');                   // seq 1998
        $second = $this->currentVersion($id);
        $this->publishChanges('cs_01JFQ8000000000000000000A1', [                     // seq 1999
            ['page' => self::KURS, 'field' => 'untertitel', 'before' => "Sauerteig von Grund auf\nmit Anna aus der Backstube", 'after' => 'Sauerteig von Grund auf'],
        ]);
        $beforeOldestKept = $this->siteTree();
        $this->replaceMedia($id, $this->writePhoto(40, 30));                        // seq 2000
        $third = $this->currentVersion($id);
        $this->publishChanges('cs_01JFQ8000000000000000000A2', [                     // seq 2001
            ['page' => self::KONTAKT_PAGE, 'field' => 'title', 'before' => 'Kontakt', 'after' => 'Anfahrt'],
        ]);

        $firstFiles = $this->versionFiles($id, $first);

        [$exitCode, $stdout] = $this->leporello(['prune', '2001']);

        self::assertSame(0, $exitCode, $stdout);
        $answer = self::decode($stdout);
        self::assertSame(['0000', '0001'], $answer['pruned']);
        self::assertSame(2000, $answer['oldest']);
        self::assertSame(2001, $answer['head']);
        self::assertSame(['0002'], array_map('basename', glob("$this->site/content/.changes/log/*") ?: []), 'only the head bucket is left');
        self::assertSame([2000, 2001], $this->assertContiguousLog());

        // The first version's bytes were named only by pruned entries. The second is the `before` of a
        // kept entry, which backward replay needs, and the third is current.
        self::assertSame($firstFiles, $answer['purged']);
        foreach ($firstFiles as $file) {
            self::assertFileDoesNotExist("$this->site/$file");
        }
        foreach ([...$this->versionFiles($id, $second), ...$this->versionFiles($id, $third)] as $file) {
            self::assertFileExists("$this->site/$file");
        }

        [, $check] = $this->leporello(['check']);
        self::assertSame([], self::decode($check)['drift'], $check);
        $this->assertKeptLogReplays($beforeOldestKept);
    }

    public function testPruningNeverDeletesTheHeadBucketNorABucketWithAnEntryAfterTheSeq(): void
    {
        $this->plantHistory(1998);

        $none = self::decode($this->leporello(['prune', '998'])[1]);
        self::assertSame([], $none['pruned'], 'seq 999 is after 998, so bucket 0000 is not whole');
        self::assertSame(1, $none['oldest']);

        $answer = self::decode($this->leporello(['prune', '1998'])[1]);
        self::assertSame(['0000'], $answer['pruned'], 'bucket 0001 holds the head');
        self::assertSame([1000, 1998], [$answer['oldest'], $answer['head']]);
        self::assertSame(range(1000, 1998), $this->assertContiguousLog());

        $again = self::decode($this->leporello(['prune', '1998'])[1]);
        self::assertSame([], $again['pruned'], 'pruning twice changes nothing');

        // The next Publish still finds the head in the newest bucket.
        $this->publishChanges('cs_01JFQ8000000000000000000A3', [
            ['page' => self::KONTAKT_PAGE, 'field' => 'title', 'before' => 'Kontakt', 'after' => 'Anfahrt'],
        ]);
        self::assertSame(range(1000, 1999), $this->assertContiguousLog());
    }

    public function testPruneTakesASeq(): void
    {
        [$exitCode, , $stderr] = $this->leporello(['prune', 'alles']);

        self::assertSame(2, $exitCode);
        self::assertStringContainsString('prune <seq>', $stderr);
    }

    private function importMedia(string $file): string
    {
        [$exitCode, $stdout] = $this->leporello(['media:import', $file]);
        self::assertSame(0, $exitCode, $stdout);
        $id = self::decode($stdout)['media'];
        self::assertIsString($id);

        return $id;
    }

    private function replaceMedia(string $id, string $file): void
    {
        [$exitCode, $stdout] = $this->leporello(['media:replace', $id, $file]);
        self::assertSame(0, $exitCode, $stdout);
    }

    /** The name of the file's current version, as its record names it. */
    private function currentVersion(string $id): string
    {
        $record = self::decode($this->read("media/$id/media.json"));
        self::assertIsArray($record['file']);
        self::assertIsString($record['file']['name']);

        return $record['file']['name'];
    }

    /** @return list<string> the master and the derived files of a version, as paths in the Site, sorted */
    private function versionFiles(string $id, string $name): array
    {
        $files = array_map(
            fn (string $path) => substr($path, strlen($this->site) + 1),
            glob("$this->site/media/$id/" . pathinfo($name, PATHINFO_FILENAME) . '*') ?: [],
        );
        self::assertNotEmpty($files, "$name has files");
        sort($files);

        return $files;
    }

    /**
     * @param int<1, max> $width
     * @param int<1, max> $height
     */
    private function writePhoto(int $width, int $height): string
    {
        $file = "$this->site/../" . basename($this->site) . "-$width.jpg";
        file_put_contents($file, self::photo($width, $height));
        $this->tempFiles[] = $file;

        return $file;
    }

    /** @var list<string> files written beside the Site, deleted in tearDown */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            @unlink($file);
        }
        self::removeTree($this->site);
    }
}
