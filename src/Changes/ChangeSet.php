<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\Content\FieldPath;
use Leporello\ContentError;
use Leporello\Json;

/**
 * A group of Field changes that goes live as one unit. Pending, it carries a `status`; in the
 * Change log, it carries `seq` and `appliedAt` instead.
 */
final readonly class ChangeSet
{
    /** Optional keys a Change set carries through to its log entry, in file order around `appliedAt`. */
    private const array BEFORE_APPLIED = ['createdAt', 'approvedBy'];
    private const array AFTER_APPLIED = ['publishAt', 'revertAt', 'reverts', 'note'];

    /**
     * @param array<string, string> $meta the optional keys above that are set
     * @param list<FieldChange> $changes
     * @param ?int $rev an editing set's autosave counter
     * @param ?int $baseSeq the head seq an editing set started from
     * @param mixed $conflicts a conflicted set's conflicts, kept as they are
     */
    private function __construct(
        public string $id,
        public string $status,
        public int $format,
        public string $author,
        private array $meta,
        public array $changes,
        public ?int $rev = null,
        public ?int $baseSeq = null,
        private mixed $conflicts = null,
    ) {}

    public static function fromJson(string $json, string $path): self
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
        $known = ['id', 'status', 'format', 'author', ...self::BEFORE_APPLIED, ...self::AFTER_APPLIED, 'rev', 'baseSeq', 'conflicts', 'changes'];
        $unknown = array_diff(array_keys(get_object_vars($set)), $known);
        if ($unknown !== []) {
            throw new ContentError("$path has unknown keys: " . implode(', ', $unknown) . '.');
        }
        $meta = [];
        foreach ([...self::BEFORE_APPLIED, ...self::AFTER_APPLIED] as $key) {
            if (isset($set->{$key})) {
                $meta[$key] = is_string($set->{$key}) ? $set->{$key} : throw new ContentError("$path: $key must be a string.");
            }
        }
        [$rev, $baseSeq] = [$set->rev ?? null, $set->baseSeq ?? null];
        if (!($rev === null || is_int($rev)) || !($baseSeq === null || is_int($baseSeq))) {
            throw new ContentError("$path: rev and baseSeq must be whole numbers.");
        }
        $changes = [];
        foreach (array_values($set->changes) as $i => $change) {
            $changes[] = FieldChange::fromJson($change, "$path changes[$i]");
        }

        return new self($set->id, $set->status, $set->format, $set->author, $meta, $changes, $rev, $baseSeq, $set->conflicts ?? null);
    }

    /**
     * An editor's fresh editing Change set, at its first autosave.
     *
     * @param int $baseSeq the head seq now, so the panel knows when the live Site moved under it
     * @param list<FieldChange> $changes
     */
    public static function editing(string $id, int $format, string $author, string $createdAt, int $baseSeq, array $changes): self
    {
        return new self($id, 'editing', $format, $author, ['createdAt' => $createdAt], $changes, 1, $baseSeq);
    }

    /**
     * The Site's content format, which every new Change set carries.
     *
     * @param string $changes the Site's `content/.changes` folder
     */
    public static function siteFormat(string $changes): int
    {
        $json = @file_get_contents("$changes/format.json");
        $format = $json === false ? null : Json::decode($json);
        if (!$format instanceof \stdClass || !is_int($format->format ?? null)) {
            throw new ContentError('content/.changes/format.json must hold the Site\'s content format.');
        }

        return $format->format;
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
        return new self($this->id, 'conflicted', $this->format, $this->author, $this->meta, $this->changes, $this->rev, $this->baseSeq, $conflicts);
    }

    /**
     * This editing set at its next autosave, holding $changes. A set that a Publish found
     * conflicted is editing again, and its conflicts are worked out afresh from the live Site.
     *
     * @param list<FieldChange> $changes
     */
    public function edited(array $changes): self
    {
        return new self($this->id, 'editing', $this->format, $this->author, $this->meta, $changes, ($this->rev ?? 0) + 1, $this->baseSeq);
    }

    /**
     * Whether this is $author's editing Change set for the Page $page: one being edited, or one a
     * Publish from the panel found conflicted. A scheduled set that turned conflicted is not.
     */
    public function isEditingOf(string $author, string $page): bool
    {
        return $this->author === $author
            && ($this->status === 'editing' || ($this->status === 'conflicted' && !isset($this->meta['publishAt'])))
            && $this->changes !== []
            && array_filter($this->changes, static fn (FieldChange $change) => $change->page !== $page) === [];
    }

    /** The pending file. */
    public function toJson(): string
    {
        return Json::encode(
            ['id' => $this->id, 'status' => $this->status]
            + ($this->rev === null ? [] : ['rev' => $this->rev])
            + ($this->baseSeq === null ? [] : ['baseSeq' => $this->baseSeq])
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
