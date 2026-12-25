<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Assert;

/**
 * A long Change log made fast, and the log replayed through `leporello publish`. Pruning works on
 * buckets of 1,000 entries, so a test needs more history than it can publish one process at a time.
 */
trait LogHistory
{
    private const string KONTAKT_PAGE = 'pg_01JFQ9K0NTAKT0000000000000';

    private int $replays = 0;

    /**
     * Writes $count log entries from seq 1, as Publish would have written them, that rename Kontakt
     * and back. $count is even, so `page.json` ends as it started and the log stays true to it.
     */
    private function plantHistory(int $count): void
    {
        Assert::assertSame(0, $count % 2, 'An even count leaves Kontakt with the title page.json has.');
        $titles = ['Kontakt', 'Kontakt und Anfahrt'];
        for ($seq = 1; $seq <= $count; $seq++) {
            $folder = sprintf('%s/content/.changes/log/%04d', $this->site, intdiv($seq, 1000));
            is_dir($folder) || mkdir($folder, 0777, true);
            file_put_contents(sprintf('%s/%08d.json', $folder, $seq), json_encode([
                'seq' => $seq,
                'id' => sprintf('cs_01JFP0%020d', $seq),
                'format' => $this->siteFormat(),
                'author' => 'user:anna',
                'appliedAt' => '2026-01-01T00:00:00Z',
                'changes' => [['page' => self::KONTAKT_PAGE, 'field' => 'title', 'before' => $titles[($seq + 1) % 2], 'after' => $titles[$seq % 2]]],
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
        }
    }

    /** @return array<int, \stdClass> the log entries by seq, oldest first, decoded with objects kept as objects */
    private function logEntries(): array
    {
        $entries = [];
        foreach (glob("$this->site/content/.changes/log/*/*.json") ?: [] as $file) {
            $entry = json_decode((string) file_get_contents($file), flags: JSON_THROW_ON_ERROR);
            Assert::assertInstanceOf(\stdClass::class, $entry);
            Assert::assertIsInt($entry->seq);
            Assert::assertSame(sprintf('%04d/%08d.json', intdiv($entry->seq, 1000), $entry->seq), substr($file, -18), "$file holds seq $entry->seq");
            $entries[$entry->seq] = $entry;
        }
        ksort($entries);

        return $entries;
    }

    /**
     * Asserts that the log holds every seq from its oldest entry to its head, and returns them.
     *
     * @return list<int>
     */
    private function assertContiguousLog(): array
    {
        $seqs = array_keys($this->logEntries());
        Assert::assertNotEmpty($seqs);
        Assert::assertSame(range($seqs[0], $seqs[count($seqs) - 1]), $seqs, 'seq is contiguous from the oldest kept entry to the head');

        return $seqs;
    }

    /**
     * Invariant 9 from the oldest kept seq: the Site with every kept entry undone by its `before` is
     * the Site as it was before that seq, and every kept entry applied again by its `after` lands on
     * today's Site. Entries without changes record something else and have nothing to replay.
     *
     * @param array<string, string|null> $before the Site as it was before the oldest kept seq
     */
    private function assertKeptLogReplays(array $before): void
    {
        $today = $this->siteTree();
        $entries = array_filter($this->logEntries(), static fn (\stdClass $entry) => $entry->changes !== []);
        foreach (array_reverse($entries, true) as $seq => $entry) {
            $this->replay($entry, true, "backward past seq $seq");
        }
        Assert::assertSame($before, $this->siteTree(), 'backward replay to the oldest kept seq differs from the Site before it');
        foreach ($entries as $seq => $entry) {
            $this->replay($entry, false, "forward through seq $seq");
        }
        Assert::assertSame($today, $this->siteTree(), 'forward replay from the oldest kept seq differs from today\'s Site');
    }

    /** Publishes a log entry's changes as a new Change set, as they are or with `before` and `after` swapped. */
    private function replay(\stdClass $entry, bool $inverse, string $at): void
    {
        Assert::assertIsArray($entry->changes);
        $changes = array_map(static function (mixed $change) use ($inverse): \stdClass {
            Assert::assertInstanceOf(\stdClass::class, $change);
            $change = clone $change;
            if ($inverse) {
                [$change->before, $change->after] = [$change->after, $change->before];
            }

            return $change;
        }, array_values($entry->changes));
        $this->publishChanges(sprintf('cs_01JFR0%020d', ++$this->replays), $changes, $at);
    }

    /** @param list<\stdClass|array<string, mixed>> $changes */
    private function publishChanges(string $id, array $changes, string $at = ''): void
    {
        @mkdir("$this->site/content/.changes/pending");
        file_put_contents("$this->site/content/.changes/pending/$id.json", json_encode(
            ['id' => $id, 'status' => 'approved', 'format' => $this->siteFormat(), 'author' => 'user:anna', 'changes' => $changes],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        ));
        [$exitCode, $stdout] = $this->leporello(['publish', $id]);
        Assert::assertSame(0, $exitCode, "$at $id: $stdout");
    }

    /**
     * Every Page and every media record, with the bytes of each file: what replay must reproduce.
     *
     * @return array<string, string|null> relative path => bytes, or null for a folder
     */
    private function siteTree(string $folder = 'content'): array
    {
        $tree = [];
        foreach (array_diff(scandir("$this->site/$folder") ?: [], ['.', '..', '.changes']) as $name) {
            $path = "$folder/$name";
            if (is_dir("$this->site/$path")) {
                $tree[$path] = null;
                $tree += $this->siteTree($path);
            } else {
                $tree[$path] = (string) file_get_contents("$this->site/$path");
            }
        }
        if ($folder === 'content') {
            foreach (glob("$this->site/media/*/media.json") ?: [] as $record) {
                $tree[substr($record, strlen($this->site) + 1)] = (string) file_get_contents($record);
            }
        }
        ksort($tree);

        return $tree;
    }
}
