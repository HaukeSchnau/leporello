<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\Content\FieldPath;
use Leporello\ContentError;
use Leporello\Json;

/**
 * A group of Field changes that goes live as one unit. Pending, it carries a `status`; in the
 * Change log, it carries `seq` and `appliedAt` instead. It holds at most one change per page, field
 * and language, and none whose `before` equals its `after`.
 */
final readonly class ChangeSet
{
    /** Optional keys a Change set carries through to its log entry, in file order around `appliedAt`. */
    private const array BEFORE_APPLIED = ['createdAt', 'approvedBy'];
    private const array AFTER_APPLIED = ['publishAt', 'revertAt', 'reverts', 'note'];
    private const array STATUSES = ['editing', 'proposed', 'approved', 'conflicted', 'rejected'];

    /**
     * @param array<string, string> $meta the optional keys above that are set
     * @param list<FieldChange> $changes
     * @param mixed $rev an editing set's autosave counter, kept as it is
     * @param mixed $conflicts a conflicted set's conflicts, kept as they are
     */
    private function __construct(
        public string $id,
        public string $status,
        public int $format,
        public string $author,
        private array $meta,
        public array $changes,
        private mixed $rev = null,
        private mixed $conflicts = null,
    ) {}

    /** @param string $sourceLanguage a change without `lang` addresses the same value as one in this language */
    public static function fromJson(string $json, string $path, string $sourceLanguage): self
    {
        try {
            $set = Json::decode($json);
        } catch (\JsonException $e) {
            throw new ContentError("$path is not valid JSON: {$e->getMessage()}");
        }
        if (
            !$set instanceof \stdClass
            || !is_string($set->id ?? null)
            || !is_string($set->status ?? null)
            || !is_int($set->format ?? null)
            || !is_string($set->author ?? null)
            || !is_array($set->changes ?? null)
        ) {
            throw new ContentError("$path needs id, status, format, author and changes.");
        }
        $known = ['id', 'status', 'format', 'author', ...self::BEFORE_APPLIED, ...self::AFTER_APPLIED, 'rev', 'conflicts', 'changes'];
        $unknown = array_diff(array_keys(get_object_vars($set)), $known);
        if ($unknown !== []) {
            throw new ContentError("$path has unknown keys: " . implode(', ', $unknown) . '.');
        }
        if (!in_array($set->status, self::STATUSES, true)) {
            throw new ContentError("$path: status must be one of " . implode(', ', self::STATUSES) . ", not $set->status.");
        }
        $meta = [];
        foreach ([...self::BEFORE_APPLIED, ...self::AFTER_APPLIED] as $key) {
            if (isset($set->{$key})) {
                $meta[$key] = is_string($set->{$key}) ? $set->{$key} : throw new ContentError("$path: $key must be a string.");
            }
        }
        $changes = [];
        $seen = [];
        foreach (array_values($set->changes) as $i => $change) {
            $change = FieldChange::fromJson($change, "$path changes[$i]");
            $address = "$change->page $change->field (" . ($change->lang ?? $sourceLanguage) . ')';
            if (isset($seen[$address])) {
                throw new ContentError("$path: changes[$seen[$address]] and changes[$i] both change $address; a Change set holds one change per page, field and language.");
            }
            if (Json::equal($change->before, $change->after)) {
                throw new ContentError("$path changes[$i]: $address has a before equal to its after, so it changes nothing.");
            }
            $seen[$address] = $i;
            $changes[] = $change;
        }

        return new self($set->id, $set->status, $set->format, $set->author, $meta, $changes, $set->rev ?? null, $set->conflicts ?? null);
    }

    /**
     * A Change set that records drift. It goes straight to the log, so its status is never written.
     *
     * @param list<FieldChange> $changes
     */
    public static function bySync(string $id, int $format, array $changes): self
    {
        return new self($id, 'approved', $format, 'sync', [], $changes);
    }

    /**
     * The Field changes, without `$page` and `$path`, with their paths, in the order they apply: see
     * FieldPath::rank(). The order they are listed in never matters.
     *
     * @param list<FieldChange> $changes
     * @return list<array{FieldPath, FieldChange}>
     * @throws ContentError for a change whose field is no Field path
     */
    public static function inApplyOrder(array $changes): array
    {
        $paths = [];
        foreach ($changes as $change) {
            if ($change->field !== '$page' && $change->field !== '$path') {
                $paths[] = [FieldPath::parse($change->field), $change];
            }
        }
        usort($paths, static fn (array $a, array $b) => $a[0]->rank() <=> $b[0]->rank());

        return $paths;
    }

    /** @param list<array{page: string, field: string, now: mixed, reason?: string}> $conflicts */
    public function conflicted(array $conflicts): self
    {
        return new self($this->id, 'conflicted', $this->format, $this->author, $this->meta, $this->changes, $this->rev, $conflicts);
    }

    /** The pending file. */
    public function toJson(): string
    {
        return Json::encode(
            ['id' => $this->id, 'status' => $this->status]
            + ($this->rev === null ? [] : ['rev' => $this->rev])
            + ['format' => $this->format, 'author' => $this->author]
            + $this->meta(self::BEFORE_APPLIED)
            + $this->meta(self::AFTER_APPLIED)
            + ($this->conflicts === null ? [] : ['conflicts' => $this->conflicts])
            + ['changes' => $this->changesJson()],
        );
    }

    /** The log entry: the same changes plus `seq` and `appliedAt`, and no `status`. */
    public function toLogEntry(int $seq, string $appliedAt): string
    {
        return Json::encode(
            ['seq' => $seq, 'id' => $this->id, 'format' => $this->format, 'author' => $this->author]
            + $this->meta(self::BEFORE_APPLIED)
            + ['appliedAt' => $appliedAt]
            + $this->meta(self::AFTER_APPLIED)
            + ['changes' => $this->changesJson()],
        );
    }

    /**
     * @param list<string> $keys
     * @return array<string, string>
     */
    private function meta(array $keys): array
    {
        return array_intersect_key($this->meta, array_flip($keys));
    }

    /** @return list<array<string, mixed>> */
    private function changesJson(): array
    {
        return array_map(static fn (FieldChange $change) => $change->toJson(), $this->changes);
    }
}
