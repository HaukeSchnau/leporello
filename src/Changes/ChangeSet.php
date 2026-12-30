<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\Content\FieldPath;
use Leporello\Content\Page;
use Leporello\Content\Pages;
use Leporello\Content\Unreadable;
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
    /** Keys only a pending file carries: when an editing set was last saved, who wrote it when someone took it over from them, and who rejected a set, when and why. */
    private const array PENDING_ONLY = ['updatedAt', 'writtenBy', 'rejectedBy', 'rejectedAt', 'reason'];
    private const array STATUSES = ['editing', 'proposed', 'approved', 'conflicted', 'rejected'];

    /** Who discards an editing set left untouched for too long. */
    public const string DISCARD = 'system:discard';

    /** The `reason` of a set that was held back at its time. */
    private const string HELD_BACK = 'whoever approved it may no longer change all of it';

    /**
     * @param array<string, string> $meta the optional keys above that are set
     * @param list<FieldChange> $changes
     * @param ?int $rev an editing set's autosave counter
     * @param ?int $baseSeq the head seq an editing set started from
     * @param mixed $conflicts a conflicted set's conflicts, kept as they are
     * @param ?array{string, int} $migration a content format step's migration and the format it goes to
     * @param array<string, string> $pending the PENDING_ONLY keys that are set
     * @param ?\stdClass $redaction what a `redact` did, on the log entry that records it
     * @param ?string $appliedAt when a set in the log went live
     * @param array<string, int> $with of a draft as the panel shows it (joinedWith()): the `rev` of each further draft it is
     *     shown together with, by that draft's ID. It is never stored.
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
        private array $pending = [],
        private ?\stdClass $redaction = null,
        public ?string $appliedAt = null,
        public array $with = [],
    ) {}

    /** @param string $sourceLanguage a change without `lang` addresses the same value as one in this language */
    public static function fromJson(string $json, string $path, string $sourceLanguage): self
    {
        try {
            // `record` is what main named the Page a draft was written on, before a draft changed one record.
            $set = self::decoded($json, $path, ['status', 'rev', 'baseSeq', 'conflicts', 'record', ...self::PENDING_ONLY]);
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
        $pending = [];
        foreach (self::PENDING_ONLY as $key) {
            if (isset($set->{$key})) {
                $pending[$key] = is_string($set->{$key}) ? $set->{$key} : throw new ContentError("$path: $key must be a string.");
            }
        }
        $changeSet = self::of($set, $set->status, $path, $rev, $baseSeq, $set->conflicts ?? null, $pending);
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

        return new self($live->id, 'live', $live->format, $live->author, $live->meta, $live->changes, migration: $live->migration, redaction: $redaction, appliedAt: $entry->appliedAt);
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

    /** @param array<string, string> $pending */
    private static function of(\stdClass $set, string $status, string $path, ?int $rev = null, ?int $baseSeq = null, mixed $conflicts = null, array $pending = []): self
    {
        if (!is_string($set->id ?? null) || !is_int($set->format ?? null) || !is_string($set->author ?? null) || !is_array($set->changes ?? null)) {
            throw new ContentError("$path needs id, format, author and changes.");
        }
        $meta = [];
        foreach ([...self::BEFORE_APPLIED, ...self::AFTER_APPLIED] as $key) {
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

        return new self($set->id, $status, $set->format, $set->author, $meta, $changes, $rev, $baseSeq, $conflicts, $migration, $pending);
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
     * The Site's content format, which every new Change set carries. A Site that holds nothing yet is at the
     * one this release writes, which Publish puts into the file before the first write.
     *
     * @param string $changes the Site's `content/.changes` folder
     */
    public static function siteFormat(string $changes): int
    {
        $json = @file_get_contents("$changes/format.json");
        if ($json === false && self::startsEmpty($changes)) {
            return Migrations::shipped()->format();
        }
        $format = $json === false ? null : Json::decode($json);
        if (!$format instanceof \stdClass || !is_int($format->format ?? null)) {
            throw new ContentError('content/.changes/format.json must hold the Site\'s content format.' . ($json !== false ? '' : ' It is missing, and what content/ and media/ hold may be of any format. Bring the file back, or, if every page.json and media.json was just written for this release, create it with ' . json_encode(['format' => Migrations::shipped()->format()]) . '.'));
        }

        return $format->format;
    }

    /** Whether the Site has no format file and nothing that could be of another format: no Page, no media record, no log entry and no pending Change set. */
    public static function startsEmpty(string $changes): bool
    {
        $content = dirname($changes);

        return !Unreadable::isThere("$changes/format.json")
            && (glob(dirname($content) . '/media/md_*/media.json') ?: []) === []
            && array_merge(...array_map(static fn (string $sets): array => glob("$changes/$sets/*.json") ?: [], ['log/*', 'pending', Migration::SET_ASIDE])) === []
            && Pages::files($content) === [];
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
     * The record that a `redact` ran, by $by. It changes no Field: it goes to the log so that
     * history says what was rewritten and why, and so that a copy of the log learns which entries changed.
     *
     * @param array{page: string, field: string, reason: string, seqs: list<int>, purged: list<string>, places?: array<string, list<string>>} $redaction
     */
    public static function redaction(string $id, int $format, array $redaction, string $by = 'system:cli'): self
    {
        return new self($id, 'approved', $format, $by, [], [], redaction: (object) $redaction);
    }

    /** The deleted Page or media file that a `redact` erased whole, by the record of it in the log, or null for any other set. */
    public function erases(): ?string
    {
        $page = $this->redaction->page ?? null;

        return is_string($page) && in_array($this->redaction->field ?? null, ['$page', '$media'], true) ? $page : null;
    }

    /** @return array<string, list<string>> the Pages each file was on last that a redaction took a mention of from the log, by the file's ID */
    public function erasedPlaces(): array
    {
        $places = [];
        foreach ((array) ($this->redaction->places ?? []) as $file => $pages) {
            $places[(string) $file] = array_values(array_filter((array) $pages, is_string(...)));
        }

        return $places;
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

        return new self($this->id, $this->status, $format, $this->author, $this->meta, $changes, $rev, $this->baseSeq, $this->conflicts, pending: $this->pending);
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
     * Whether $id is an adoption's (Adopt): a set by `sync` that records Pages and files which were there
     * before it. Their `before` is null because the log did not know them, so undoing it would delete them.
     */
    public static function isAdoption(string $id): bool
    {
        return str_starts_with($id, 'ad_');
    }

    /** Whether this set in the log changed something someone sees, rather than how or since when the log holds it: a content format step, an adoption or the record of a `redact`. */
    public function isShownInHistory(): bool
    {
        return $this->migration === null && $this->redaction === null && !self::isAdoption($this->id) && $this->changes !== [];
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
        return new self($this->id, $this->status, $this->format, $this->author, $this->meta, $changes, $this->rev, $this->baseSeq, $this->conflicts, $this->migration, $this->pending, $this->redaction, $this->appliedAt);
    }

    /**
     * This draft as the panel shows it together with $others, the drafts of the files its Page shows: under its ID and
     * `rev` with the changes of all, and with the `rev` of each other, so that a tab can say all it saw.
     *
     * @param list<self> $others
     */
    public function joinedWith(array $others): self
    {
        $changes = array_merge($this->changes, ...array_map(static fn (self $other): array => $other->changes, $others));

        return new self($this->id, $this->status, $this->format, $this->author, $this->meta, $changes, $this->rev, $this->baseSeq, $this->conflicts, $this->migration, $this->pending, with: array_combine(array_column($others, 'id'), array_map(static fn (self $other): int => $other->rev ?? 0, $others)));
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

    /** Who answers for this set: whoever approved it, or else its author. */
    public function answersFor(): string
    {
        return $this->approvedBy() ?? $this->author;
    }

    /** The person who wrote this set in the log, when somebody else put it online. */
    public function writtenBy(): ?string
    {
        return str_starts_with($this->author, 'user:') && $this->author !== $this->answersFor() ? $this->author : null;
    }

    /** @return array<string, string> who wrote this pending set before it changed hands, for the set that follows it */
    private function writer(): array
    {
        return array_intersect_key($this->pending, ['writtenBy' => true]);
    }

    /** This draft, into which its author took what $draft holds. The first person it came from is the one the log names. */
    public function with(self $draft): self
    {
        $pending = $this->pending + $draft->writer() + ['writtenBy' => $draft->author];

        return new self($this->id, $this->status, $this->format, $this->author, $this->meta, $this->changes, $this->rev, $this->baseSeq, $this->conflicts, $this->migration, $pending);
    }

    /** Why a person rejected this Proposal, if they said, or why this set was held back. */
    public function reason(): ?string
    {
        return $this->pending['reason'] ?? null;
    }

    /** A conflicted set's conflicts, as Publish wrote them. */
    public function conflicts(): mixed
    {
        return $this->conflicts;
    }

    /**
     * Whether this set only missed its time: it was set aside during a rollback, and came back `conflicted`
     * without conflicts (Migration::finish()). Nothing is to resolve; a person says when it goes live.
     */
    public function missedItsTime(): bool
    {
        return $this->status === 'conflicted' && $this->conflicts === [];
    }

    /** This set kept from going online at its time, since whoever approved it may not change all of it any more. Like one that missed its time, it waits for a person to give it a new one. */
    public function heldBack(): self
    {
        return new self($this->id, 'conflicted', $this->format, $this->author, $this->meta, $this->changes, $this->rev, $this->baseSeq, [], pending: ['reason' => self::HELD_BACK] + $this->pending);
    }

    public function isHeldBack(): bool
    {
        return $this->missedItsTime() && $this->reason() === self::HELD_BACK;
    }

    /** @param list<array{page: string, field: string, now: mixed, reason?: string}> $conflicts */
    public function conflicted(array $conflicts): self
    {
        return new self($this->id, 'conflicted', $this->format, $this->author, $this->meta, $this->changes, $this->rev, $this->baseSeq, $conflicts, pending: $this->pending);
    }

    /**
     * This editing set at its next autosave, holding $changes. A set that a Publish found
     * conflicted is editing again, and its conflicts are worked out afresh from the live Site.
     *
     * @param list<FieldChange> $changes
     */
    public function edited(array $changes, string $now): self
    {
        return new self($this->id, 'editing', $this->format, $this->author, $this->meta, $changes, ($this->rev ?? 0) + 1, $this->baseSeq, pending: ['updatedAt' => $now] + $this->writer());
    }

    /**
     * The Change set that undoes $live, a set in the log, by $author: its changes inverted, approved
     * by $author, who asked for it. Like a scheduled revert, it puts back the bytes it undoes.
     */
    public static function revertOf(self $live, string $id, int $format, string $author, string $now): self
    {
        $meta = ['createdAt' => $now, 'approvedBy' => $author, 'reverts' => $live->id];

        return new self($id, 'approved', $format, $author, $meta, array_map(static fn (FieldChange $change) => $change->inverse(), $live->changes));
    }

    /** This set approved by $by, who the log then names: a Proposal an Assistant publishes, or a set a person resolved. */
    public function approved(string $by): self
    {
        return new self($this->id, 'approved', $this->format, $this->author, ['approvedBy' => $by] + $this->meta, $this->changes, migration: $this->migration, pending: $this->writer());
    }

    /** This Proposal rejected by $by, with their reason if they gave one: the record its Assistant reads, until pruning deletes it. */
    public function rejected(string $by, string $now, ?string $reason): self
    {
        $pending = ['rejectedBy' => $by, 'rejectedAt' => $now] + ($reason === null ? [] : ['reason' => $reason]);

        return new self($this->id, 'rejected', $this->format, $this->author, $this->meta, $this->changes, pending: $pending);
    }

    /**
     * This Proposal waiting for its review again, with the times its Assistant asked for: once a person
     * resolved its conflicts, with $changes, or once they took it back from the schedule, as it was.
     *
     * @param ?list<FieldChange> $changes
     */
    public function proposedAgain(?array $changes = null): self
    {
        return new self($this->id, 'proposed', $this->format, $this->author, array_diff_key($this->meta, ['approvedBy' => true]), $changes ?? $this->changes);
    }

    /**
     * What a person sees of this set when they review it, as one hash: its changes with every `before`
     * and `after`, who proposed it and when, its note, its times and its content format. Its status,
     * its conflicts and who approved it stay out, so accepting it again after a lost answer still matches.
     */
    public function hash(): string
    {
        return hash('sha256', Json::encode(
            ['id' => $this->id, 'format' => $this->format, 'author' => $this->author]
            + $this->meta(['createdAt', ...self::AFTER_APPLIED])
            + ['changes' => $this->changesJson()],
        ));
    }

    /**
     * This set approved by $by to go live at $publishAt and back at $revertAt, both in UTC. A draft
     * keeps its `rev`, so a tab still open on it finds its next autosave stale once it is a draft again.
     */
    public function scheduled(string $by, string $publishAt, ?string $revertAt): self
    {
        $meta = ['approvedBy' => $by, 'publishAt' => $publishAt] + array_filter(['revertAt' => $revertAt], is_string(...)) + array_diff_key($this->meta, ['revertAt' => true]);

        return new self($this->id, 'approved', $this->format, $this->author, $meta, $this->changes, $this->rev, $this->baseSeq, pending: $this->writer());
    }

    /**
     * This scheduled set as the draft $id of $author's, with no times and no approval. A move back leaves
     * out the place the Page had, since an editor's draft holds none (PageOrder).
     */
    public function takenBack(string $id, string $author, int $head, string $now): self
    {
        $meta = array_diff_key($this->meta, ['approvedBy' => true, 'publishAt' => true, 'revertAt' => true, 'reverts' => true]);

        return new self($id, 'editing', $this->format, $author, $meta, array_values(array_filter($this->changes, static fn (FieldChange $change): bool => $change->field !== Page::SORT)), ($this->rev ?? 0) + 1, $this->baseSeq ?? $head, pending: ['updatedAt' => $now] + $this->writer() + ($this->author === $author || !str_starts_with($this->author, 'user:') ? [] : ['writtenBy' => $this->author]));
    }

    /** Whether this is the `rv_` set that ends a scheduled change. */
    public function isScheduledRevert(): bool
    {
        return str_starts_with($this->id, 'rv_');
    }

    /**
     * This editing set discarded, because no one saved it for too long. It stays in `pending/` as a
     * rejected set, the record its author is told about, until pruning deletes it.
     */
    public function discarded(string $now): self
    {
        $pending = ['updatedAt' => $this->updatedAt() ?? $now, 'rejectedBy' => self::DISCARD, 'rejectedAt' => $now, 'reason' => 'no one saved it for 90 days'] + $this->writer();

        return new self($this->id, 'rejected', $this->format, $this->author, $this->meta, $this->changes, pending: $pending);
    }

    /** This editing set discarded by its author. It stays in `pending/` like one no one saved, so that they can have it back. */
    public function droppedByAuthor(string $now): self
    {
        $pending = ['updatedAt' => $this->updatedAt() ?? $now, 'rejectedBy' => $this->author, 'rejectedAt' => $now] + $this->writer();

        return new self($this->id, 'rejected', $this->format, $this->author, $this->meta, $this->changes, $this->rev, $this->baseSeq, pending: $pending);
    }

    /** This draft in the hands of $by, who took it over at $now: what its author is told, for as long as a discarded one stays. */
    public function takenBy(string $by, string $now): self
    {
        $pending = ['updatedAt' => $this->updatedAt() ?? $now, 'rejectedBy' => $by, 'rejectedAt' => $now];

        return new self($this->id, 'rejected', $this->format, $this->author, $this->meta, $this->changes, $this->rev, $this->baseSeq, pending: $pending);
    }

    /** This draft as the draft $id of $author, who took it over. It keeps when it was begun, and the live Site it was begun on. */
    public function handedTo(string $id, string $author, string $now): self
    {
        return new self($id, 'editing', $this->format, $author, $this->meta, $this->changes, 1, $this->baseSeq, pending: ['updatedAt' => $now] + $this->writer() + ['writtenBy' => $this->author]);
    }

    /**
     * What is left of this draft for its author, as the draft $id. Nobody saved it just now, so it says so no more than before.
     *
     * @param list<FieldChange> $changes
     */
    public function leftWith(string $id, array $changes): self
    {
        return new self($id, 'editing', $this->format, $this->author, $this->meta, $changes, 1, $this->baseSeq, pending: ['updatedAt' => (string) $this->updatedAt()] + $this->writer());
    }

    /** Whether someone else took this draft over from its author. */
    public function wasTaken(): bool
    {
        return $this->status === 'rejected' && str_starts_with($this->author, 'user:') && str_starts_with((string) $this->rejectedBy(), 'user:') && $this->rejectedBy() !== $this->author;
    }

    /** Whether this is a draft that $author discarded themselves. */
    public function isDroppedBy(string $author): bool
    {
        return $this->status === 'rejected' && $this->author === $author && $this->rejectedBy() === $author;
    }

    /**
     * $resolutions applied to the changes of this set whose live value moved since their `before`:
     * keeping theirs drops the change, keeping mine takes the live value as its new `before`. A change
     * whose `before` then equals its `after` drops out too.
     *
     * Each resolution names the live value its person chose against, as `now`. When the live value is
     * another one by now, or the change's `before` again, the choice says nothing about it, so none of
     * them is applied. JSON.stringify writes 1.0 as 1, so the two compare in canonical JSON.
     *
     * An order of Sections that is kept is read against the Sections there are now (orderedOnto()). A
     * set that deletes its Page is one decision: keeping theirs for the Page or its address keeps the
     * Page, and the files that were to go with it.
     *
     * @param list<array{page: string, field: string, lang?: string, now: mixed}> $moved
     * @param list<array{page: string, field: string, lang: ?string, keep: 'theirs'|'mine', now: mixed}> $resolutions
     * @return ?self null when a resolution was made against another live value
     */
    public function resolved(array $moved, array $resolutions, string $sourceLanguage): ?self
    {
        $key = static fn (string $page, string $field, ?string $lang): string => "$page " . ($lang ?? $sourceLanguage) . " $field";
        $now = [];
        foreach ($moved as $change) {
            $now[$key($change['page'], $change['field'], $change['lang'] ?? null)] = $change['now'];
        }
        $keep = [];
        foreach ($resolutions as $resolution) {
            $at = $key($resolution['page'], $resolution['field'], $resolution['lang']);
            if (!array_key_exists($at, $now) || Json::canonical($now[$at]) !== Json::canonical($resolution['now'])) {
                return null;
            }
            $keep[$at] = $resolution['keep'];
        }
        $changes = [];
        foreach ($this->changes as $change) {
            $at = $key($change->page, $change->field, $change->lang);
            if (($keep[$at] ?? null) === 'theirs') {
                if ($change->after === null && ($change->field === '$page' || $change->field === '$path')) {
                    return $this->withChanges([]);
                }
                continue;
            }
            if (isset($keep[$at])) {
                $change = new FieldChange($change->page, $change->field, $change->lang, $now[$at], $change->after);
                $change = str_ends_with($change->field, '/$order') ? self::orderedOnto($change, $now[$at], $this->changes) : $change;
            }
            if (!Json::equal($change->before, $change->after)) {
                $changes[] = $change;
            }
        }

        return $this->withChanges($changes);
    }

    /**
     * $order, a change of the order of a sections Field, for a Field that now holds the Sections $now:
     * a Section that is gone drops out, and one that $order does not name, because a colleague added it
     * since, goes right after the Section it follows now.
     *
     * @param list<FieldChange> $changes the set's changes, which may add and remove Sections themselves
     */
    public static function orderedOnto(FieldChange $order, mixed $now, array $changes): FieldChange
    {
        $there = is_array($now) ? array_values(array_filter($now, is_string(...))) : [];
        $prefix = substr($order->field, 0, -strlen('$order'));
        foreach ($changes as $change) {
            $id = $change->page === $order->page && $change->lang === null && str_starts_with($change->field, $prefix) ? substr($change->field, strlen($prefix)) : '';
            if ($id !== '' && !str_contains($id, '/') && $id !== '$order') {
                $there = $change->after === null ? array_values(array_diff($there, [$id])) : array_values(array_unique([...$there, $id]));
            }
        }
        $after = is_array($order->after) ? array_values(array_intersect(array_filter($order->after, is_string(...)), $there)) : [];
        foreach ($there as $i => $id) {
            if (!in_array($id, $after, true)) {
                $above = $i === 0 ? false : array_search($there[$i - 1], $after, true);
                array_splice($after, $above === false ? 0 : $above + 1, 0, [$id]);
            }
        }

        return $order->withAfter($after);
    }

    /**
     * Whether $set, null for none, is still the one a tab last saw: the set $id at $rev, or no set, which is null at
     * 0. Every set counts its `rev` from 1, so a `rev` alone does not tell a draft from the one that was published
     * before it.
     */
    public static function isAsSeen(?self $set, ?string $id, int $rev): bool
    {
        return $set?->id === $id && ($set->rev ?? 0) === $rev;
    }

    /**
     * Whether this is $author's editing Change set for the record $record, a Page or a media file: one
     * being edited, or one a Publish from the panel found conflicted. A scheduled set that turned
     * conflicted is not, and neither is a revert, nor the files of an upload that waits for the rest.
     */
    public function isEditingOf(string $author, string $record): bool
    {
        return $this->author === $author && $this->isDraft() && !isset($this->meta['reverts']) && $this->edits($record) && !$this->addsFiles();
    }

    /** Whether this set adds files to the library and does nothing else, as an upload's does. */
    public function addsFiles(): bool
    {
        return $this->changes !== [] && array_filter($this->changes, static fn (FieldChange $change): bool => $change->field !== '$media' || $change->before !== null) === [];
    }

    /** Whether this is $author's revert of the Change set $reverts that is still pending: one that conflicted. */
    public function isRevertBy(string $author, string $reverts): bool
    {
        return $this->author === $author && ($this->meta['reverts'] ?? null) === $reverts && $this->status !== 'rejected';
    }

    /**
     * Whether a person works on this set in the panel and has yet to publish it: an editing set, or
     * one their Publish or revert found conflicted. The 90-day rule discards these when left untouched.
     */
    public function isDraft(): bool
    {
        return str_starts_with($this->author, 'user:')
            && ($this->status === 'editing' || ($this->status === 'conflicted' && !isset($this->meta['publishAt'])));
    }

    /** Whether an Assistant proposed this set. */
    public function isProposal(): bool
    {
        return str_starts_with($this->author, 'mcp:');
    }

    /** Whether this is a Proposal that is neither live nor rejected. */
    public function isOpenProposal(): bool
    {
        return $this->isProposal() && in_array($this->status, ['proposed', 'approved', 'conflicted'], true);
    }

    /**
     * Whether this set edits the record $record, a Page or a media file: it is about that one, and every
     * change is on it or on a media file, such as a file deleted together with the Page that alone used it.
     */
    public function edits(string $record): bool
    {
        return $this->record() === $record
            && array_filter($this->changes, static fn (FieldChange $change) => $change->page !== $record && !MediaChanges::addresses($change)) === [];
    }

    /**
     * The changes by the record whose draft holds them. A draft changes one record: a Page, with the files its set deletes
     * together with it, or a file. What goes online, waits for its time or was discarded may be several drafts as one, a Page's
     * with those of the files it shows, and comes apart here when it is a draft again.
     *
     * @return array<string, list<FieldChange>> the set's own record first
     */
    public function byRecord(): array
    {
        $record = (string) $this->record();
        $deletes = array_filter($this->changes, static fn (FieldChange $change): bool => $change->page === $record && $change->field === '$page' && $change->after === null) !== [];
        $byRecord = [$record => []];
        foreach ($this->changes as $change) {
            $isOwn = !MediaChanges::addresses($change) || ($deletes && $change->field === '$media');
            $byRecord[$isOwn ? $record : $change->page][] = $change;
        }

        return $byRecord;
    }

    /** The Page or the media file this set is about: that of its first change. */
    public function record(): ?string
    {
        return $this->changes[0]->page ?? null;
    }

    /** Whether this set only changes what files of the library say about themselves, as describing the photos of a Page does. */
    public function describesFiles(): bool
    {
        return $this->changes !== [] && array_filter($this->changes, static fn (FieldChange $change): bool => !MediaChanges::addresses($change) || $change->field === '$media') === [];
    }

    /** Whether this set changes Fields and nothing else: not what its record is, as a new version, a deletion or a new address do. */
    public function changesFieldsOnly(): bool
    {
        return array_filter($this->changes, static fn (FieldChange $change): bool => str_starts_with($change->field, '$')) === [];
    }

    /** Whether this set deletes files of the library, with the entries that list them (FileDeletion). */
    public function deletesFiles(): bool
    {
        $first = $this->changes[0] ?? null;

        return $first !== null && $first->field === '$media' && $first->after === null && $first->before !== null;
    }

    /** Whether this set gives Pages their places among their siblings and does nothing else, as PageOrder's do. */
    public function ordersPages(): bool
    {
        return $this->changes !== [] && array_diff(array_column($this->changes, 'field'), [Page::SORT]) === [];
    }

    /** When an editing set was last saved, or created when it never was since. */
    public function updatedAt(): ?string
    {
        return $this->pending['updatedAt'] ?? $this->meta['createdAt'] ?? null;
    }

    /** When this set was rejected, if it was. */
    public function rejectedAt(): ?string
    {
        return $this->pending['rejectedAt'] ?? null;
    }

    public function rejectedBy(): ?string
    {
        return $this->pending['rejectedBy'] ?? null;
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
            + $this->pending
            + $this->meta(self::AFTER_APPLIED)
            + ($this->conflicts === null ? [] : ['conflicts' => $this->conflicts])
            + $this->migrationJson()
            + ['changes' => $this->changesJson()],
        );
    }

    /**
     * The log entry: the same changes, as FieldChange::toLog() writes them, plus `seq` and `appliedAt`, and no `status`.
     * Its `author` is who wrote it. Whoever took the draft over and put it online stands as `approvedBy`.
     */
    public function toLogEntry(int $seq, string $appliedAt): string
    {
        $writer = $this->writer()['writtenBy'] ?? $this->author;
        $approved = $writer === $this->author ? [] : ['approvedBy' => $this->answersFor()];

        return Json::encode(
            ['seq' => $seq, 'id' => $this->id, 'format' => $this->format, 'author' => $writer]
            + array_merge($this->meta(self::BEFORE_APPLIED), $approved)
            + ['appliedAt' => $appliedAt]
            + $this->meta(self::AFTER_APPLIED)
            + $this->migrationJson()
            + ($this->redaction === null ? [] : ['redaction' => $this->redaction])
            + ['changes' => array_map(static fn (FieldChange $change) => $change->toLog(), $this->changes)],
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
        return array_filter(array_merge(array_fill_keys($keys, null), array_intersect_key($this->meta, array_flip($keys))), is_string(...));
    }

    /** @return list<array<string, mixed>> */
    private function changesJson(): array
    {
        return array_map(static fn (FieldChange $change) => $change->toJson(), $this->changes);
    }
}
