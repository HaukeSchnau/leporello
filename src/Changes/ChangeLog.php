<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\AtomicFiles;
use Leporello\ContentError;

/**
 * The append-only record of every live Change set: `log/<bucket>/<seq>.json`, 1,000 entries per
 * bucket. A file is named by seq alone, so the exclusive link that creates it decides who owns a seq.
 */
final readonly class ChangeLog
{
    public function __construct(
        private string $folder,
        private AtomicFiles $files,
    ) {}

    /** The highest seq, or 0 for an empty log. */
    public function head(): int
    {
        foreach ($this->buckets() as $bucket) {
            $entries = $this->entries($bucket);
            if ($entries !== []) {
                return (int) $entries[0];
            }
        }

        return 0;
    }

    /** The seq of the entry with this Change set ID, searched newest first. */
    public function seqOf(string $id): ?int
    {
        foreach ($this->buckets() as $bucket) {
            foreach ($this->entries($bucket) as $entry) {
                $path = "$this->folder/$bucket/$entry";
                try {
                    $logEntry = LogEntry::fromJson((string) file_get_contents($path), $path);
                } catch (\JsonException) {
                    throw new ContentError("The log entry $bucket/$entry cannot be read.");
                }
                if ($logEntry->id === $id) {
                    return $logEntry->seq;
                }
            }
        }

        return null;
    }

    /**
     * The entry at $seq, or null when it is not JSON. Only a create by `fopen` that died
     * mid-write leaves such a file, and only at the head.
     */
    public function entry(int $seq): ?LogEntry
    {
        $path = $this->path($seq);
        try {
            return LogEntry::fromJson((string) file_get_contents($path), $path);
        } catch (\JsonException) {
            return null;
        }
    }

    /** Deletes the head entry that a dead `fopen` create left unreadable. Its Change set never went live. */
    public function dropUnreadableHead(int $seq): void
    {
        if (!unlink($this->path($seq))) {
            throw new \RuntimeException("Could not delete the unreadable log entry $seq.");
        }
    }

    /** Writes the entry for $seq unless that seq exists. From here, its Change set is live. */
    public function commit(int $seq, string $entry): bool
    {
        $path = $this->path($seq);
        $bucket = dirname($path);
        if (!is_dir($bucket) && !mkdir($bucket, 0777, true) && !is_dir($bucket)) {
            throw new \RuntimeException("Could not create the log bucket $bucket.");
        }

        return $this->files->create($path, $entry);
    }

    private function path(int $seq): string
    {
        return sprintf('%s/%04d/%08d.json', $this->folder, intdiv($seq, 1000), $seq);
    }

    /** @return list<string> bucket names, newest first */
    private function buckets(): array
    {
        $buckets = array_filter(scandir($this->folder, SCANDIR_SORT_DESCENDING) ?: [], static fn (string $name) => preg_match('/\A\d{4}\z/', $name) === 1);

        return array_values($buckets);
    }

    /** @return list<string> entry file names in a bucket, newest first */
    private function entries(string $bucket): array
    {
        $entries = array_filter(scandir("$this->folder/$bucket", SCANDIR_SORT_DESCENDING) ?: [], static fn (string $name) => preg_match('/\A\d{8}\.json\z/', $name) === 1);

        return array_values($entries);
    }
}
