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
            $files = $this->files($bucket);
            if ($files !== []) {
                return (int) $files[0];
            }
        }

        return 0;
    }

    /** The lowest seq still in the log, or 0 for an empty log. Pruning moves it up. */
    public function oldest(): int
    {
        foreach (array_reverse($this->buckets()) as $bucket) {
            $files = $this->files($bucket);
            if ($files !== []) {
                return (int) $files[count($files) - 1];
            }
        }

        return 0;
    }

    /**
     * The last seq that pruning through $seq deletes, or 0 when it deletes nothing. Pruning takes
     * whole buckets from the oldest end while none holds an entry after $seq, and never the bucket
     * that holds the head, so the next seq is always found from the newest bucket.
     */
    public function prunableThrough(int $seq): int
    {
        $last = 0;
        foreach ($this->olderBuckets() as $bucket) {
            $files = $this->files($bucket);
            if ($files !== [] && (int) $files[0] > $seq) {
                break;
            }
            $last = $files === [] ? $last : (int) $files[0];
        }

        return $last;
    }

    /**
     * Deletes every bucket whose entries all lie at or before $last, oldest first, each by one
     * `rename`. Whenever it stops, the log is contiguous from its oldest entry to the head.
     *
     * @return list<string> the deleted buckets, oldest first
     */
    public function deleteThrough(int $last): array
    {
        $deleted = [];
        foreach ($this->olderBuckets() as $bucket) {
            $files = $this->files($bucket);
            if ($files !== [] && (int) $files[0] > $last) {
                break;
            }
            $this->files->removeFolder("$this->folder/$bucket");
            $deleted[] = $bucket;
        }

        return $deleted;
    }

    /**
     * Every entry as it is stored, oldest first.
     *
     * @return \Generator<int, \stdClass> by seq
     */
    public function stored(): \Generator
    {
        foreach (array_reverse($this->buckets()) as $bucket) {
            foreach (array_reverse($this->files($bucket)) as $file) {
                [$seq, $entry] = $this->read("$bucket/$file");
                yield $seq => $entry;
            }
        }
    }

    /**
     * Each change with the moment it went live, oldest first, without what an adoption found there: its moment says
     * nothing about when the Page or the file changed. The hand edits in the same entry count: a Field, and a Page
     * or a file the log knows as deleted and someone put back.
     *
     * @return \Generator<int, array{string, string, \stdClass, string, string}> `appliedAt`, the ID of the Page or file, the change, that of its Change set, and who put it online
     */
    public function dated(): \Generator
    {
        $deleted = [];
        foreach ($this->stored() as $entry) {
            $at = $entry->appliedAt ?? null;
            if (!is_string($at) || !is_array($entry->changes ?? null)) {
                continue;
            }
            $id = is_string($entry->id ?? null) ? $entry->id : '';
            $by = $entry->approvedBy ?? $entry->author ?? null;
            foreach ($entry->changes as $change) {
                if (!$change instanceof \stdClass || !is_string($change->page ?? null)) {
                    continue;
                }
                $field = $change->field ?? null;
                $isAdopted = ChangeSet::isAdoption($id) && in_array($field, ['$page', '$path', '$media'], true)
                    && ($change->before ?? null) === null && !isset($deleted[$change->page]);
                if (!$isAdopted) {
                    yield [$at, $change->page, $change, $id, is_string($by) ? $by : ''];
                }
                if ($field === '$page' || $field === '$media') {
                    $deleted[$change->page] = ($change->after ?? null) === null ? true : null;
                }
            }
        }
    }

    /**
     * Replaces the entry of $seq by `rename`. Only `redact` does this, the one exception to the
     * rule that an entry never changes after it is written.
     */
    public function rewrite(int $seq, \stdClass $entry): void
    {
        $this->files->replace("$this->folder/" . self::file($seq), Json::encode($entry));
    }

    /**
     * The seq of the entry with this Change set ID, searched newest first.
     *
     * @param ?string $since the `appliedAt` before which it can't have gone live, for a caller that knows one
     */
    public function seqOf(string $id, ?string $since = null): ?int
    {
        foreach ($this->buckets() as $bucket) {
            foreach ($this->files($bucket) as $file) {
                [$seq, $entry] = $this->read("$bucket/$file");
                if (($entry->id ?? null) === $id) {
                    return $seq;
                }
                if ($since !== null && is_string($entry->appliedAt ?? null) && $entry->appliedAt < $since) {
                    return null;
                }
            }
        }

        return null;
    }

    /** @return list<int> the seq of every entry, oldest first, for at() */
    public function seqs(): array
    {
        $seqs = [];
        foreach (array_reverse($this->buckets()) as $bucket) {
            array_push($seqs, ...array_map(intval(...), array_reverse($this->files($bucket))));
        }

        return $seqs;
    }

    /**
     * One entry. An import's entry can hold every Page, and entries() keeps the last one in memory while it
     * reads the next, so whoever walks the whole log on a host asks for one after the other.
     *
     * @return array{string, list<FieldChange>} its Change set ID and changes
     */
    public function at(int $seq): array
    {
        [, $id, $changes] = $this->changes(self::file($seq));

        return [$id, $changes];
    }

    /**
     * Every entry, oldest first.
     *
     * @return \Generator<int, array{int, string, list<FieldChange>}> seq, Change set ID and changes
     */
    public function entries(): \Generator
    {
        foreach (array_reverse($this->buckets()) as $bucket) {
            foreach (array_reverse($this->files($bucket)) as $file) {
                yield $this->changes("$bucket/$file");
            }
        }
    }

    /**
     * The entries after $seq, newest first.
     *
     * @return \Generator<int, array{int, string, list<FieldChange>}> seq, Change set ID and changes
     */
    public function since(int $seq): \Generator
    {
        foreach ($this->buckets() as $bucket) {
            foreach ($this->files($bucket) as $file) {
                if ((int) $file <= $seq) {
                    return;
                }
                yield $this->changes("$bucket/$file");
            }
        }
    }

    /**
     * The Change set that went live as $seq, or null when its entry is not JSON. Only a create by
     * `fopen` that died mid-write leaves such a file, and only at the head.
     */
    public function changeSet(int $seq): ?ChangeSet
    {
        $file = self::file($seq);
        $json = file_get_contents("$this->folder/$file");
        if ($json === false) {
            throw new ContentError("The log entry $file cannot be read.");
        }
        try {
            return ChangeSet::fromLogEntry($json, "log/$file");
        } catch (\JsonException) {
            return null;
        }
    }

    /** Deletes the head entry that a dead `fopen` create left unreadable. Its Change set never went live. */
    public function dropUnreadableHead(int $seq): void
    {
        if (!unlink("$this->folder/" . self::file($seq))) {
            throw new \RuntimeException("Could not delete the unreadable log entry $seq.");
        }
    }

    /** Writes the entry for $seq unless that seq exists. From here, its Change set is live. */
    public function commit(int $seq, string $entry): bool
    {
        $path = "$this->folder/" . self::file($seq);
        $bucket = dirname($path);
        if (!is_dir($bucket) && !mkdir($bucket, 0777, true) && !is_dir($bucket)) {
            throw new \RuntimeException("Could not create the log bucket $bucket.");
        }

        return $this->files->create($path, $entry);
    }

    /** @return array{int, string, list<FieldChange>} */
    private function changes(string $file): array
    {
        [$seq, $entry] = $this->read($file);
        if (!is_string($entry->id ?? null) || !is_array($entry->changes ?? null)) {
            throw new ContentError("The log entry $file needs id and changes.");
        }
        $changes = [];
        foreach (array_values($entry->changes) as $i => $change) {
            $changes[] = FieldChange::fromJson($change, "log/$file changes[$i]");
        }

        return [$seq, $entry->id, $changes];
    }

    /** The entry's path inside the log: 1,000 per bucket, named by seq alone. */
    private static function file(int $seq): string
    {
        return sprintf('%04d/%08d.json', intdiv($seq, 1000), $seq);
    }

    /** @return array{int, \stdClass} the entry's seq and the entry */
    private function read(string $file): array
    {
        $json = file_get_contents("$this->folder/$file");
        $entry = $json === false ? null : Json::decode($json);
        if (!$entry instanceof \stdClass || !is_int($entry->seq ?? null)) {
            throw new ContentError("The log entry $file cannot be read.");
        }

        return [$entry->seq, $entry];
    }

    /** @return list<string> bucket names, newest first */
    private function buckets(): array
    {
        $buckets = array_filter(is_dir($this->folder) ? scandir($this->folder, SCANDIR_SORT_DESCENDING) ?: [] : [], static fn (string $name) => preg_match('/\A\d{4}\z/', $name) === 1);

        return array_values($buckets);
    }

    /** @return list<string> the buckets before the one that holds the head, oldest first */
    private function olderBuckets(): array
    {
        $headBucket = sprintf('%04d', intdiv($this->head(), 1000));

        return array_values(array_filter(array_reverse($this->buckets()), static fn (string $bucket) => $bucket < $headBucket));
    }

    /** @return list<string> entry file names in a bucket, newest first */
    private function files(string $bucket): array
    {
        $files = array_filter(scandir("$this->folder/$bucket", SCANDIR_SORT_DESCENDING) ?: [], static fn (string $name) => preg_match('/\A\d{8}\.json\z/', $name) === 1);

        return array_values($files);
    }
}
