<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\AtomicFiles;
use Leporello\ContentError;
use Leporello\Json;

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
                $decoded = $this->read("$bucket/$entry");
                if (!is_int($decoded->seq ?? null)) {
                    throw new ContentError("The log entry $bucket/$entry has no seq.");
                }
                if (($decoded->id ?? null) === $id) {
                    return $decoded->seq;
                }
            }
        }

        return null;
    }

    public function entry(int $seq): \stdClass
    {
        return $this->read(sprintf('%04d/%08d.json', intdiv($seq, 1000), $seq));
    }

    /** Writes the entry for $seq unless that seq exists. From here, its Change set is live. */
    public function commit(int $seq, string $entry): bool
    {
        $bucket = sprintf('%s/%04d', $this->folder, intdiv($seq, 1000));
        if (!is_dir($bucket) && !mkdir($bucket, 0777, true) && !is_dir($bucket)) {
            throw new \RuntimeException("Could not create the log bucket $bucket.");
        }

        return $this->files->create(sprintf('%s/%08d.json', $bucket, $seq), $entry);
    }

    private function read(string $file): \stdClass
    {
        $json = @file_get_contents("$this->folder/$file");
        $decoded = $json === false ? null : Json::decode($json);

        return $decoded instanceof \stdClass ? $decoded : throw new ContentError("The log entry $file cannot be read.");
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
