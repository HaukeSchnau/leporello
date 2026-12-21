<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\Content\FieldPath;
use Leporello\ContentError;
use Leporello\Json;

/**
 * A group of Field changes that goes live as one unit. Pending, it carries a `status`; in the
 * Change log, it carries `seq` and `appliedAt` instead, and reads back with the status `live`.
 * A pending set holds at most one change per page, field and language, and none whose `before`
 * equals its `after`.
 */
final readonly class ChangeSet
{
    /** Optional keys a Change set carries through to its log entry, in file order around `appliedAt`. */
    private const array BEFORE_APPLIED = ['createdAt', 'approvedBy'];
    private const array AFTER_APPLIED = ['publishAt', 'revertAt', 'reverts', 'note'];
    /** Keys only a rejected pending set carries: who rejected it, when, and why. It never goes live. */
    private const array REJECTION = ['rejectedBy', 'rejectedAt', 'reason'];
    private const array STATUSES = ['editing', 'proposed', 'approved', 'conflicted', 'rejected'];

    /**
     * @param array<string, string> $meta the optional keys above that are set
     * @param list<FieldChange> $changes
     * @param ?int $rev an editing set's autosave counter
     * @param ?int $baseSeq the head seq an editing set started from
     * @param mixed $conflicts a conflicted set's conflicts, kept as they are
     * @param ?array{string, int} $migration a content format step's migration and the format it goes to
     * @param ?\stdClass $redaction what a `redact` did, on the log entry that records it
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
        private ?array $migration = null,
        private ?\stdClass $redaction = null,
    ) {}

    /** @param string $sourceLanguage a change without `lang` addresses the same value as one in this language */
    public static function fromJson(string $json, string $path, string $sourceLanguage): self
    {
        try {
            $set = self::decoded($json, $path, ['status', 'rev', 'baseSeq', 'conflicts', ...self::REJECTION]);
        } catch (\JsonException $e) {
            throw new ContentError("$path is not valid JSON: {$e->getMessage()}");
        }
        if (!is_string($set->status ?? null)) {
            throw new ContentError("$path needs a status.");
        }
        if (!in_array($set->status, self::STATUSES, true)) {
            throw new ContentError("$path: status must be one of " . implode(', ', self::STATUSES) . ", not $set->status.");
        }
        [$rev, $baseSeq] = [$set->rev ?? null, $set->baseSeq ?? null];
        if (!($rev === null || is_int($rev)) || !($baseSeq === null || is_int($baseSeq))) {
            throw new ContentError("$path: rev and baseSeq must be whole numbers.");
        }
        $changeSet = self::of($set, $set->status, $path, $rev, $baseSeq, $set->conflicts ?? null);
        $seen = [];
        foreach ($changeSet->changes as $i => $change) {
            $address = "$change->page $change->field (" . ($change->lang ?? $sourceLanguage) . ')';
            if (isset($seen[$address])) {
                throw new ContentError("$path: changes[$seen[$address]] and changes[$i] both change $address; a Change set holds one change per page, field and language.");
            }
            if (Json::equal($change->before, $change->after)) {
                throw new ContentError("$path changes[$i]: $address has a before equal to its after, so it changes nothing.");
            }
            $seen[$address] = $i;
        }

        return $changeSet;
    }

    /**
     * A log entry read back as the Change set that went live, so Publish can finish it.
     *
     * @throws \JsonException when the entry is not JSON
     */
    public static function fromLogEntry(string $json, string $path): self
    {
        $entry = self::decoded($json, $path, ['seq', 'appliedAt', 'redaction']);
        if (!is_int($entry->seq ?? null) || !is_string($entry->appliedAt ?? null)) {
            throw new ContentError("The log entry $path needs seq and appliedAt.");
        }
        $redaction = $entry->redaction ?? null;
        if (!($redaction === null || $redaction instanceof \stdClass)) {
            throw new ContentError("The log entry $path: redaction must be an object.");
        }
        $live = self::of($entry, 'live', $path);

        return $redaction === null ? $live : new self($live->id, 'live', $live->format, $live->author, $live->meta, $live->changes, redaction: $redaction);
    }

    /**
     * The decoded file, once it has no key outside $own and those every Change set may carry.
     *
     * @param list<string> $own the keys only a pending file or only a log entry carries
     * @throws \JsonException
     */
    private static function decoded(string $json, string $path, array $own): \stdClass
    {
        $set = Json::decode($json);
        if (!$set instanceof \stdClass) {
            throw new ContentError("$path is not a JSON object.");
        }
        $known = ['id', 'format', 'author', ...self::BEFORE_APPLIED, ...self::AFTER_APPLIED, 'migration', 'to', 'changes', ...$own];
        $unknown = array_diff(array_keys(get_object_vars($set)), $known);
        if ($unknown !== []) {
            throw new ContentError("$path has unknown keys: " . implode(', ', $unknown) . '.');
        }

        return $set;
    }

    private static function of(\stdClass $set, string $status, string $path, ?int $rev = null, ?int $baseSeq = null, mixed $conflicts = null): self
    {
        if (!is_string($set->id ?? null) || !is_int($set->format ?? null) || !is_string($set->author ?? null) || !is_array($set->changes ?? null)) {
            throw new ContentError("$path needs id, format, author and changes.");
        }
        $meta = [];
        foreach ([...self::BEFORE_APPLIED, ...self::AFTER_APPLIED, ...self::REJECTION] as $key) {
            if (isset($set->{$key})) {
                $meta[$key] = is_string($set->{$key}) ? $set->{$key} : throw new ContentError("$path: $key must be a string.");
            }
        }
        $migration = null;
        if (isset($set->migration) || isset($set->to)) {
            if (!is_string($set->migration ?? null) || !is_int($set->to ?? null)) {
                throw new ContentError("$path: a content format step names its migration and the format it goes to.");
            }
            $migration = [$set->migration, $set->to];
        }
        $changes = [];
        foreach (array_values($set->changes) as $i => $change) {
            $changes[] = FieldChange::fromJson($change, "$path changes[$i]");
        }

        return new self($set->id, $status, $set->format, $set->author, $meta, $changes, $rev, $baseSeq, $conflicts, $migration);
    }

    /**
     * A fresh editing Change set: an editor's at its first autosave, or one the CLI publishes on the spot.
     *
     * @param int $baseSeq the head seq now, so the panel knows when the live Site moved under it
     * @param list<FieldChange> $changes
     */
    public static function editing(string $id, int $format, string $author, string $createdAt, int $baseSeq, array $changes): self
    {
        return new self($id, 'editing', $format, $author, ['createdAt' => $createdAt], $changes, 1, $baseSeq);
    }

    /**
     * A Proposal: an Assistant's Change set, waiting for a person to accept it.
     *
     * @param list<FieldChange> $changes
     */
    public static function proposed(string $id, int $format, string $author, string $createdAt, string $note, ?string $publishAt, ?string $revertAt, array $changes): self
    {
        $meta = array_filter(['createdAt' => $createdAt, 'publishAt' => $publishAt, 'revertAt' => $revertAt, 'note' => $note], is_string(...));

        return new self($id, 'proposed', $format, $author, $meta, $changes);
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
     * A content format step from $from to $to, by `system:migrate`. It goes live through the Publish
     * journal like any other set, but is never checked against the Schema or the live Site.
     *
     * @param list<FieldChange> $changes
     */
    public static function migration(string $id, string $migration, int $from, int $to, string $createdAt, array $changes): self
    {
        return new self($id, 'approved', $from, 'system:migrate', ['createdAt' => $createdAt], $changes, migration: [$migration, $to]);
    }

    /**
     * The record that a `redact` ran, by `system:cli`. It changes no Field: it goes to the log so that
     * history says what was rewritten and why, and so that a copy of the log learns which entries changed.
     *
     * @param array{page: string, field: string, reason: string, seqs: list<int>, purged: list<string>} $redaction
     */
    public static function redaction(string $id, int $format, array $redaction): self
    {
        return new self($id, 'approved', $format, 'system:cli', [], [], redaction: (object) $redaction);
    }

    /** The format a content format step goes to, or null for any other set. */
    public function migratesTo(): ?int
    {
        return $this->migration[1] ?? null;
    }

    /**
     * This pending set rewritten to another content format. An editing set's `rev` moves on with it.
     *
     * @param list<FieldChange> $changes
     */
    public function migrated(int $format, array $changes): self
    {
        $rev = $this->rev === null ? null : $this->rev + 1;

        return new self($this->id, $this->status, $format, $this->author, $this->meta, $changes, $rev, $this->baseSeq, $this->conflicts);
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
     * The source-language Field changes of Pages, without `$page`, `$path` and Translations, with their paths, in
     * the order they apply: see FieldPath::rank(). The order they are listed in never matters.
     *
     * @param list<FieldChange> $changes
     * @return list<array{FieldPath, FieldChange}>
     * @throws ContentError for a change whose field is no Field path
     */
    public static function inApplyOrder(array $changes, string $sourceLanguage): array
    {
        $paths = [];
        foreach ($changes as $change) {
            if ($change->field !== '$page' && $change->field !== '$path' && !$change->translates($sourceLanguage) && !MediaChanges::addresses($change)) {
                $paths[] = [FieldPath::parse($change->field), $change];
            }
        }
        usort($paths, static fn (array $a, array $b) => $a[0]->rank() <=> $b[0]->rank());

        return $paths;
    }

    /** @param list<FieldChange> $changes */
    public function withChanges(array $changes): self
    {
        return new self($this->id, $this->status, $this->format, $this->author, $this->meta, $changes, $this->rev, $this->baseSeq, $this->conflicts, $this->migration);
    }

    /**
     * The scheduled revert that `revertAt` asks for: the inverse changes, approved, going live at
     * `revertAt`. Its ID is derived from this one, so it can only ever be written once.
     */
    public function scheduledRevert(string $now): ?self
    {
        if (!isset($this->meta['revertAt'])) {
            return null;
        }
        $meta = ['createdAt' => $now, 'publishAt' => $this->meta['revertAt'], 'reverts' => $this->id];
        $changes = array_map(static fn (FieldChange $change) => $change->inverse(), $this->changes);

        return new self('rv_' . substr($this->id, 3), 'approved', $this->format, 'schedule', $meta, $changes);
    }

    public function createdAt(): ?string
    {
        return $this->meta['createdAt'] ?? null;
    }

    /** What the author wrote for the reviewer. */
    public function note(): ?string
    {
        return $this->meta['note'] ?? null;
    }

    public function publishAt(): ?string
    {
        return $this->meta['publishAt'] ?? null;
    }

    /** The ID of the Change set this one undoes, scheduled or by hand. */
    public function reverts(): ?string
    {
        return $this->meta['reverts'] ?? null;
    }

    public function revertAt(): ?string
    {
        return $this->meta['revertAt'] ?? null;
    }

    /** Who approved this set to go live. */
    public function approvedBy(): ?string
    {
        return $this->meta['approvedBy'] ?? null;
    }

    /** Why a person rejected this Proposal, if they said. */
    public function reason(): ?string
    {
        return $this->meta['reason'] ?? null;
    }

    /** A conflicted set's conflicts, as Publish wrote them. */
    public function conflicts(): mixed
    {
        return $this->conflicts;
    }

    /** This set approved by $by, who the log then names. */
    public function approved(string $by): self
    {
        return new self($this->id, 'approved', $this->format, $this->author, ['approvedBy' => $by] + $this->meta, $this->changes, $this->rev, $this->baseSeq);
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
            + $this->meta(self::REJECTION)
            + ($this->conflicts === null ? [] : ['conflicts' => $this->conflicts])
            + $this->migrationJson()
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
            + $this->migrationJson()
            + ($this->redaction === null ? [] : ['redaction' => $this->redaction])
            + ['changes' => $this->changesJson()],
        );
    }

    /** @return array{migration?: string, to?: int} */
    private function migrationJson(): array
    {
        return $this->migration === null ? [] : ['migration' => $this->migration[0], 'to' => $this->migration[1]];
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
