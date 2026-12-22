<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\AtomicFiles;
use Leporello\Content\FieldPath;
use Leporello\Content\Ids;
use Leporello\Content\Pages;
use Leporello\ContentError;
use Leporello\Json;
use Leporello\Media\Library;
use Leporello\Media\MediaFile;
use Leporello\SiteFiles;
use Leporello\TestHooks;

/**
 * Erases what one Field of one Page or media file held before, for an erasure request: the one
 * exception to a log entry never changing. Every value of the Field in the Change log that is not its
 * value now becomes `null`, in every language, also inside a created or deleted Page, a sections Field
 * set whole, a whole Section or a media file's record. For a media file's `$file`, it deletes the bytes
 * of every version but the current one instead.
 *
 * The live value stays, so `page.json` does not change and the newest entry for each Field still ends
 * on it: `check` finds no drift. A value maps to the same `null` wherever it appears, so each `before`
 * still equals the `after` before it and replay from any kept seq still lands on `page.json`. A change
 * left with a `before` equal to its `after` goes; its entry stays, so seq stays contiguous.
 *
 * Its record goes to the log first, as an entry with no changes and a `redaction` that names the
 * Field, the reason, the entries it rewrites and the files it deletes, never a value. If the run is
 * cut short, running it again finishes the rest and records that run too.
 *
 * @phpstan-type Answer array{result: 'redacted', id: string, seq: int, seqs: list<int>, purged: list<string>}
 */
final readonly class Redact
{
    private ChangeLog $log;
    private Pages $pages;
    private Library $library;

    /**
     * @param string $record a Page's or a media file's ID
     * @param string $field a Field path, a media file's Field, or `$file` for its bytes
     */
    public function __construct(
        private SiteFiles $site,
        private string $sourceLanguage,
        private Publish $publish,
        private string $record,
        private string $field,
    ) {
        self::checkAddress($record, $field);
        $files = new AtomicFiles("$site->content/.changes/tmp");
        $this->log = new ChangeLog("$site->content/.changes/log", $files);
        $this->pages = new Pages($site->content, $files);
        $this->library = Library::of($site);
    }

    /** @return Answer */
    public function __invoke(string $reason): array
    {
        if (trim($reason) === '') {
            throw new ContentError('redact records why it ran: give a reason, such as the date of the erasure request.');
        }

        return $this->publish->hold(function () use ($reason): array {
            [$record, $field] = [$this->record, $this->field];
            $this->refusePending();
            $rewritten = [];
            foreach ($this->log->stored() as $seq => $entry) {
                $redacted = $this->redactedEntry($seq, $entry);
                if (Json::encode($redacted) !== Json::encode($entry)) {
                    $rewritten[$seq] = $redacted;
                }
            }
            $purge = $field === '$file' ? $this->library->oldBytes($record) : [];
            if ($rewritten === [] && $purge === []) {
                $what = $field === '$file' ? 'no bytes of an old version' : 'no old value';
                throw new ContentError("The Change log holds $what of $record $field.");
            }

            $seqs = array_keys($rewritten);
            $purged = array_map(static fn (string $file) => "media/$record/$file", $purge);
            $changeSet = ChangeSet::redaction(Ids::newChangeSet(), ChangeSet::siteFormat("{$this->site->content}/.changes"), [
                'page' => $record, 'field' => $field, 'reason' => $reason, 'seqs' => $seqs, 'purged' => $purged,
            ]);
            $seq = $this->log->head() + 1;
            if (!$this->log->commit($seq, $changeSet->toLogEntry($seq, TestHooks::now()))) {
                throw new \RuntimeException("The log already has seq $seq, though the Site lock is held.");
            }
            foreach ($rewritten as $at => $entry) {
                $this->log->rewrite($at, $entry);
            }
            $this->library->deleteBytes($record, $purge);

            return ['result' => 'redacted', 'id' => $changeSet->id, 'seq' => $seq, 'seqs' => $seqs, 'purged' => $purged];
        });
    }

    /** Refuses anything but a Field of a Page or of a media file, or a media file's `$file`. */
    private static function checkAddress(string $record, string $field): void
    {
        if (Ids::isMedia($record)) {
            if ($field !== '$file' && !isset(MediaFile::fields()[$field])) {
                throw new ContentError(Library::notAField($field) . ', or $file for its bytes.');
            }

            return;
        }
        if (!Ids::isPage($record)) {
            throw new ContentError("$record is neither a Page's pg_ ID nor a media file's md_ ID.");
        }
        FieldPath::parse($field);
        $parts = explode('/', $field);
        if (count($parts) !== 1 && (count($parts) !== 3 || str_starts_with($parts[2], '$'))) {
            throw new ContentError("$field is not a Field: redact rewrites the old values of one Field, not a Page's Sections or their order, Variant or Tone.");
        }
    }

    /**
     * A pending Change set that holds an old value would bring it back into the log when it goes live,
     * so it goes first: published, or deleted. A conflicted one also holds what it found live.
     */
    private function refusePending(): void
    {
        [$record, $field] = [$this->record, $this->field];
        $holding = [];
        foreach (glob("{$this->site->content}/.changes/pending/*.json") ?: [] as $file) {
            $set = Json::decode((string) file_get_contents($file));
            if (!$set instanceof \stdClass || !is_array($set->changes ?? null)) {
                throw new ContentError('pending/' . basename($file) . ' is not a Change set.');
            }
            $changes = array_filter($set->changes, static fn (mixed $change): bool => $change instanceof \stdClass);
            $conflicts = array_filter(is_array($set->conflicts ?? null) ? $set->conflicts : [], static fn (mixed $conflict): bool => $conflict instanceof \stdClass);
            if (array_filter($changes, $this->holdsOldValue(...)) !== [] || array_filter($conflicts, fn (\stdClass $conflict): bool => $this->conflictHoldsOldValue($conflict, $changes)) !== []) {
                $holding[] = 'pending/' . basename($file);
            }
        }
        if ($holding !== []) {
            throw new ContentError(implode(', ', $holding) . " still holds a value of $record $field that is not live. Publish or delete it, then redact.");
        }
    }

    private function holdsOldValue(\stdClass $change): bool
    {
        if ($this->field === '$file') {
            return ($change->page ?? null) === $this->record && in_array($change->field ?? null, ['$file', '$media'], true);
        }
        $json = Json::encode($change);
        // A copy, since redacting changes the objects it is given.
        $copy = Json::decode($json);

        return $copy instanceof \stdClass && Json::encode($this->redactedChange($copy)) !== $json;
    }

    /**
     * Whether the value a conflict found live is an old one by now. A conflict names no language, so its
     * value counts as live while it is in the language of any change it can be about.
     *
     * @param array<\stdClass> $changes the conflicted set's
     */
    private function conflictHoldsOldValue(\stdClass $conflict, array $changes): bool
    {
        $address = static fn (\stdClass $at): array => [$at->page ?? null, $at->field ?? null];
        $about = array_filter($changes, static fn (\stdClass $change): bool => $address($change) === $address($conflict));
        $live = array_filter($about, fn (\stdClass $change): bool => !$this->holdsOldValue((object) (['before' => $conflict->now ?? null, 'after' => null] + (array) $change)));

        return $about !== [] && $live === [];
    }

    /** The entry with the Field's old values redacted, on a copy: the stored entry is left as it is. */
    private function redactedEntry(int $seq, \stdClass $entry): \stdClass
    {
        $copy = Json::decode(Json::encode($entry));
        if (!$copy instanceof \stdClass || !is_array($copy->changes ?? null)) {
            throw new ContentError("The log entry $seq needs changes.");
        }
        $changes = [];
        foreach ($copy->changes as $change) {
            if (!$change instanceof \stdClass) {
                throw new ContentError("The log entry $seq holds a change that is not an object.");
            }
            $before = Json::encode($change);
            $change = $this->redactedChange($change);
            if (Json::encode($change) === $before || !Json::equal($change->before, $change->after)) {
                $changes[] = $change;
            }
        }
        $copy->changes = $changes;

        return $copy;
    }

    /** The change with the Field's old values redacted, where it addresses the Field, lies inside it, or holds it. */
    private function redactedChange(\stdClass $change): \stdClass
    {
        [$record, $field] = [$this->record, $this->field];
        $path = $change->field ?? null;
        if (($change->page ?? null) !== $record || !is_string($path) || $field === '$file') {
            return $change;
        }
        $lang = $change->lang ?? null;
        $lang = is_string($lang) ? $lang : null;
        $parts = explode('/', $field);
        $redact = match (true) {
            $path === $field => fn (mixed $value) => $this->redacted($value, $path, $lang),
            // Below a Field, only a Translation addresses a list item. Anything else lies inside a sections Field.
            str_starts_with($path, "$field/") => $lang !== null && $lang !== $this->sourceLanguage
                ? fn (mixed $value) => $this->redacted($value, $path, $lang)
                : throw self::holdsSections($field),
            $path === '$page' || $path === '$media' => fn (mixed $value) => $this->inRecord($value),
            count($parts) === 3 && $path === $parts[0] => fn (mixed $value) => $this->inField($value),
            count($parts) === 3 && $path === "$parts[0]/$parts[1]" => fn (mixed $value) => $this->inSection($value),
            default => null,
        };
        if ($redact !== null) {
            $change->before = $redact($change->before ?? null);
            $change->after = $redact($change->after ?? null);
        }

        return $change;
    }

    /** A whole Page or media file record, as `$page` and `$media` hold it, with the Field's old values redacted. */
    private function inRecord(mixed $record): mixed
    {
        $field = $this->field;
        if (!$record instanceof \stdClass || !($record->fields ?? null) instanceof \stdClass) {
            return $record;
        }
        $name = FieldPath::parse($field)->field;
        if (property_exists($record->fields, $name)) {
            $record->fields->{$name} = $this->inField($record->fields->{$name});
        }
        $translations = $record->translations ?? null;
        foreach ($translations instanceof \stdClass ? get_object_vars($translations) : [] as $lang => $byPath) {
            foreach ($byPath instanceof \stdClass ? get_object_vars($byPath) : [] as $at => $translation) {
                $at = (string) $at;
                if (($at === $field || str_starts_with($at, "$field/")) && $this->redacted($translation, $at, (string) $lang) === null) {
                    unset($byPath->{$at});
                }
            }
            // As Page and MediaFile store Translations: an empty language goes, and so does an empty block.
            if ($byPath instanceof \stdClass && get_object_vars($byPath) === []) {
                unset($translations->{$lang});
            }
        }
        if ($translations instanceof \stdClass && get_object_vars($translations) === []) {
            unset($record->translations);
        }

        return $record;
    }

    /** A top-level Field's whole value with the Field redacted: that value itself, or one inside a Section of it. */
    private function inField(mixed $value): mixed
    {
        $path = FieldPath::parse($this->field);
        [$there, $held] = $path->read($value);
        $redacted = $this->redacted($held, $this->field, null);

        return $there && $redacted !== $held ? $path->write($value, $redacted) : $value;
    }

    /** A whole Section, as a change on `<field>/se_…` holds it, with the Field inside it redacted. */
    private function inSection(mixed $section): mixed
    {
        $field = $this->field;
        $name = explode('/', $field)[2];
        if ($section instanceof \stdClass && ($section->fields ?? null) instanceof \stdClass && property_exists($section->fields, $name)) {
            $section->fields->{$name} = $this->redacted($section->fields->{$name}, $field, null);
        }

        return $section;
    }

    /** $value as it stays: unchanged while it is the live value at $path in $lang, and `null` otherwise. */
    private function redacted(mixed $value, string $path, ?string $lang): mixed
    {
        if ($value === null) {
            return null;
        }
        if (is_array($value) && $value !== [] && array_filter($value, static fn (mixed $item) => !($item instanceof \stdClass && Ids::is('se', $item->id ?? null))) === []) {
            throw self::holdsSections($path);
        }
        [$there, $live] = $this->live($path, $lang);

        return $there && Json::equal($value, $live) ? $value : null;
    }

    /** Its Sections and their order are a Page's structure, which replay needs. */
    private static function holdsSections(string $field): ContentError
    {
        return new ContentError("$field holds Sections: redact one Field inside a Section, such as $field/se_…/titel.");
    }

    /**
     * The value at $path in $lang now, and whether it is there: a Page's Field or Translation, or a media
     * file's. Nothing is there once the Page or the file is gone.
     *
     * @return array{bool, mixed}
     */
    private function live(string $path, ?string $lang): array
    {
        $translates = $lang !== null && $lang !== $this->sourceLanguage;
        if (Ids::isMedia($this->record)) {
            $file = $this->library->get($this->record);

            return match (true) {
                $file === null => [false, null],
                $translates => [true, $file->translation($lang, $path)],
                default => [true, $file->field($path)],
            };
        }
        if ($this->pages->pathOf($this->record) === null) {
            return [false, null];
        }
        $page = $this->pages->get($this->record);
        if ($translates) {
            return [true, $page->translation($lang, $path)];
        }
        $at = FieldPath::parse($path);

        return $at->read($page->field($at->field));
    }
}
