<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\AtomicFiles;
use Leporello\Backup\Restic;
use Leporello\Backup\Snapshots;
use Leporello\Content\FieldPath;
use Leporello\Content\Ids;
use Leporello\Content\Page;
use Leporello\Content\Pages;
use Leporello\Content\Translations;
use Leporello\ContentError;
use Leporello\Doctor;
use Leporello\Export;
use Leporello\Json;
use Leporello\Media\Library;
use Leporello\Media\MediaFile;
use Leporello\Media\Receipts;
use Leporello\Media\Uses;
use Leporello\Render\HtmlCache;
use Leporello\Render\UrlTree;
use Leporello\Search\SearchIndex;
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
 * A content format step may have renamed the Field. Entries from before one hold it under the name it
 * had then, which the step's own path rewrite and the Pages in its entry give. Where that fails,
 * because the release no longer ships the step, a warning names the entries it could not see through.
 *
 * No copy of an old value stays that Leporello can reach. What is derived from Content is made again
 * without its versions from before: the search index, the HTML cache, the where-used index, the
 * Export. Every copy in `storage/snapshots/` goes, since one at an older format can't be redacted
 * without guessing what its release takes for the value. A rollback that needs one then refuses, and
 * an older one, which it would take instead, is gone too. A rejected Change set that holds an old
 * value goes, and so does the note on an entry that did. `left` names what is out of reach.
 *
 * With `$page` or `$media` for a Field, it erases a deleted Page or file whole: every value in every entry,
 * and all bytes of a file. The entries stay, with the Page's addresses, which its redirects need, and the trash
 * no longer has it.
 *
 * Its record goes to the log first, as an entry with no changes and a `redaction` that names the
 * Field, the reason, the entries it rewrites and the files it deletes, never a value. The log's
 * old entries are rewritten last, after every copy is gone. So a run cut short finds old values
 * again when it runs again, finishes the rest and records that run too.
 *
 * @phpstan-type Answer array{result: 'redacted', id: string, seq: int, seqs: list<int>, purged: list<string>, deleted: list<string>, warnings: list<string>, left: list<array{where: string, do: string}>}
 */
final readonly class Redact
{
    /** How long another process may take to use a temp file it wrote, in seconds. */
    private const int TEMP_LIFETIME = 600;

    private bool $isWhole;
    private ChangeLog $log;
    private Pages $pages;
    private Library $library;

    /**
     * @param string $record a Page's or a media file's ID
     * @param string $field a Field path, a media file's Field, `$file` for its bytes, or `$page` or `$media` for all of a deleted record
     * @param string $by who the log names
     */
    public function __construct(
        private SiteFiles $site,
        private string $sourceLanguage,
        private Publish $publish,
        private string $record,
        private string $field,
        private string $by = 'system:cli',
    ) {
        $this->isWhole = $field === (Ids::isMedia($record) ? '$media' : '$page');
        if (!$this->isWhole) {
            self::checkAddress($record, $field);
        }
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

        $warnings = [];
        $answer = $this->publish->hold(function () use ($reason, &$warnings): ?array {
            [$record, $field] = [$this->record, $this->field];
            if ($this->isWhole && ($this->library->holds($record) || (Ids::isPage($record) && $this->pages->pathOf($record) !== null))) {
                throw new ContentError("$record is on the Site, so redact takes one Field of it. Only what is deleted can be erased whole.");
            }
            $rejected = $this->rejectedOrRefuse();
            [$names, $warnings] = $this->isWhole ? [[], []] : $this->olderNames();
            $rewritten = $unnamed = [];
            foreach ($this->log->stored() as $seq => $entry) {
                if ($this->isWhole && !$this->isAbout($entry)) {
                    continue;
                }
                $redacted = $this->redactedEntry($seq, $entry, $names);
                if (Json::encode($redacted) !== Json::encode($entry)) {
                    // What the author wrote about these changes may quote the value.
                    unset($redacted->note);
                    $rewritten[$seq] = $redacted;
                    $unnamed += array_fill_keys(array_diff($this->named($entry), $this->named($redacted)), true);
                }
            }
            $purge = $field === '$file' || $field === '$media' ? $this->library->oldBytes($record) : [];
            if ($rewritten === [] && $purge === [] && $rejected === [] && (!$this->isWhole || $this->isErased())) {
                return null;
            }

            $seqs = array_keys($rewritten);
            $purged = array_map(static fn (string $file) => "media/$record/$file", $purge);
            $places = $this->lastPlaces($unnamed);
            $changeSet = ChangeSet::redaction(Ids::newChangeSet(), ChangeSet::siteFormat("{$this->site->content}/.changes"), [
                'page' => $record, 'field' => $field, 'reason' => $reason, 'seqs' => $seqs, 'purged' => $purged,
            ] + ($places === [] ? [] : ['places' => $places]), $this->by);
            $seq = $this->log->head() + 1;
            if (!$this->log->commit($seq, $changeSet->toLogEntry($seq, TestHooks::now()))) {
                throw new \RuntimeException("The log already has seq $seq, though the Site lock is held.");
            }
            TestHooks::crashPoint('redactionRecorded');
            $snapshots = array_map(static fn (string $name): string => "storage/snapshots/$name", (new Snapshots($this->site->content))->names());
            $left = $this->eraseCopies($seq);
            TestHooks::crashPoint('copiesErased');
            foreach ($rejected as $file) {
                self::delete($file);
            }
            $this->library->deleteBytes($record, $purge);
            foreach ($rewritten as $at => $entry) {
                $this->log->rewrite($at, $entry);
            }
            if ($snapshots !== []) {
                $warnings[] = 'The snapshots in storage/snapshots/ are deleted, since they held the Content from before. Until a Deploy with a content format step takes the next one, leporello rollback refuses to go back past a step that cannot be reversed, and the live release keeps serving. The edits a restore replaced are gone with their .replaced.zip.';
            }

            return [
                'result' => 'redacted', 'id' => $changeSet->id, 'seq' => $seq, 'seqs' => $seqs, 'purged' => $purged,
                'deleted' => [...array_map(static fn (string $file): string => 'content/.changes/pending/' . basename($file), $rejected), ...$snapshots],
                'warnings' => $warnings,
                'left' => [...$left, ...$this->outOfReach()],
            ];
        });
        if ($answer === null) {
            $what = $this->field === '$file' ? 'no bytes of an old version' : 'no old value';
            $snapshots = (new Snapshots($this->site->content))->names();
            throw new ContentError(implode(' ', [
                "The Change log holds $what of $this->record $this->field.",
                ...$warnings,
                ...($snapshots === [] ? [] : ['Nothing was deleted. storage/snapshots/ holds older copies of the Content, which may hold one that was pruned from the log: ' . implode(', ', $snapshots) . '.']),
            ]));
        }

        return $answer;
    }

    /** @return list<string> the Pages and files that $entry's changes on the record name */
    private function named(\stdClass $entry): array
    {
        return Mentions::in(array_filter(is_array($entry->changes ?? null) ? $entry->changes : [], fn (mixed $change): bool => $change instanceof \stdClass && ($change->page ?? null) === $this->record));
    }

    /**
     * Where the files were last that the log is about to stop naming. Without it, a photo that only an erased Page had
     * would look like one that never was on any, which is everybody's (Users\Access).
     *
     * @param array<string, true> $unnamed by the ID that an entry names no more
     * @return array<string, list<string>>
     */
    private function lastPlaces(array $unnamed): array
    {
        $history = new History($this->site, $this->publish);
        $places = [];
        foreach (array_filter(array_keys($unnamed), Ids::isMedia(...)) as $file) {
            $places[$file] = $history->lastPlaces($file);
        }

        return array_filter($places, is_array(...));
    }

    /**
     * Erases every copy of the Content from before now, whatever it holds, but the log and `pending/`.
     *
     * @return list<array{where: string, do: string}> what it could not erase
     */
    private function eraseCopies(int $seq): array
    {
        $content = $this->site->content;
        (new Snapshots($content))->deleteAll();
        // Migrate plans again from the Pages. The lock holder has finished the one that went live.
        foreach (glob("$content/.changes/pending/mg_*.json") ?: [] as $plan) {
            self::delete($plan);
        }
        $left = [];
        foreach (['content/.changes/tmp' => "$content/.changes/tmp", 'storage/tmp' => $this->site->storagePath('tmp')] as $name => $folder) {
            foreach ((new AtomicFiles($folder))->deleteOldTemps(self::TEMP_LIFETIME) as $temp) {
                $left[] = ['where' => "$name/$temp", 'do' => 'It is under 10 minutes old, so a running process may need it. Leporello deletes it after a day; delete it yourself once nothing else runs.'];
            }
        }
        (new Uses($content, new AtomicFiles("$content/.changes/tmp")))->forget();
        // It names entries whose changes on a record may be gone now.
        @unlink($this->site->storagePath('state') . '/history.json');
        // An answer names a file as it was called.
        Receipts::forgetAnswers($this->site);
        Doctor::refreshPdfTitles($this->site);
        // Publish renders the cache again and refreshes the index before it lets go of the lock.
        HtmlCache::of($this->site)?->expire();
        (new SearchIndex($this->site))->forget($seq);
        $export = new Export($this->site);
        if ($export->exists()) {
            try {
                $error = $export()['error'] ?? null;
            } catch (\Throwable $e) {
                $error = $e->getMessage();
            }
            $left[] = $error === null
                ? ['where' => 'the static host that serves the Export', 'do' => 'public/ is exported again without the old value. Upload it, and delete what the host has besides.']
                : ['where' => 'public/', 'do' => "The last Export stays, since a new one failed: $error Delete public/, public.part/ and public.old/, or repair the Site, run leporello export twice and upload it."];
        }

        return $left;
    }

    /**
     * What may still hold an old value and what to do about it: live Content, which redact never
     * changes, and copies outside the Site.
     *
     * @return list<array{where: string, do: string}>
     */
    private function outOfReach(): array
    {
        $left = array_map(fn (string $lang): array => [
            'where' => "the $lang Translation of $this->field",
            'do' => 'It is live and was made from an older text, so it may still say what was erased. Translate it again, then redact again.',
        ], $this->staleTranslations());
        if ($this->hadOtherUrls()) {
            $left[] = ['where' => 'the old URLs of the Page', 'do' => 'They stay in the Change log and keep redirecting, and redact does not erase them. Check that none spells out the old value.'];
        }
        if ((glob($this->site->storagePath('forms/*/*.json')) ?: []) !== []) {
            $left[] = ['where' => 'form submissions', 'do' => 'They are no Fields. Delete the person\'s submissions in the panel.'];
        }

        return [
            ...$left,
            ['where' => 'the backup repository', 'do' => 'Its snapshots from before now keep the old value for 30 days, and a month\'s last one for 12 months. To erase it sooner, run leporello backup, then restic forget --host <the Site\'s first host> --tag ' . Restic::TAG . ' --group-by host --keep-last 1 --prune, which deletes every older backup of the Site.'],
            ['where' => 'copies of the Site made by leporello pull, restore or git', 'do' => 'Run leporello pull again in each, and delete its storage/snapshots/. A git history that holds content/ keeps the old value until it is rewritten.'],
            ['where' => 'the host\'s own backups and logs, search engines and browser caches', 'do' => 'Leporello does not reach them. Ask the host how long it keeps them, and ask search engines to fetch the Page again.'],
        ];
    }

    /** @return list<string> the languages whose live Translation of the Field was made from another text than the live one */
    private function staleTranslations(): array
    {
        $schema = $this->site->schema();
        if (Ids::isMedia($this->record)) {
            $file = $this->library->get($this->record);
            $translations = $file?->translations() ?? [];
            $source = static fn (string $path): ?string => $file === null ? null : Translations::source($file->field($path));
        } else {
            $page = $this->pages->pathOf($this->record) === null ? null : $this->pages->get($this->record);
            $template = $page === null ? null : $schema->template($page->template);
            $translations = $page?->translations() ?? [];
            $source = static fn (string $path): ?string => $page === null || $template === null ? null : Translations::sourceOf($path, $page, $template, $schema);
        }
        $stale = [];
        foreach ($translations as $lang => $byPath) {
            foreach ($byPath instanceof \stdClass ? get_object_vars($byPath) : [] as $path => $translation) {
                $path = (string) $path;
                if (($path === $this->field || str_starts_with($path, "$this->field/")) && $translation instanceof \stdClass && ($translation->source ?? null) !== $source($path)) {
                    $stale[(string) $lang] = true;
                }
            }
        }

        return array_map(strval(...), array_keys($stale));
    }

    private function hadOtherUrls(): bool
    {
        foreach ($this->log->entries() as [, , $changes]) {
            foreach ($changes as $change) {
                if ($change->page === $this->record && in_array($change->field, ['$path', UrlTree::SLUG], true) && $change->before !== null) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function delete(string $file): void
    {
        if (!@unlink($file) && is_file($file)) {
            throw new \RuntimeException('Could not delete ' . basename($file) . '.');
        }
    }

    /**
     * What the Field was called before each content format step, by the seq of the step's entry: every
     * older entry up to the step before it uses these names. A step the Page was not there for renamed
     * nothing of it.
     *
     * @return array{array<int, list<string>>, list<string>} the names, the newest step first, and a warning for each step it could not see through
     */
    private function olderNames(): array
    {
        $steps = [];
        foreach (Ids::isPage($this->record) ? $this->log->stored() : [] as $seq => $entry) {
            [$from, $to, $migration] = [$entry->format ?? null, $entry->to ?? null, $entry->migration ?? null];
            if (!is_int($from) || !is_int($to) || !is_string($migration) || !is_array($entry->changes ?? null)) {
                continue;
            }
            foreach ($entry->changes as $change) {
                if ($change instanceof \stdClass && ($change->page ?? null) === $this->record && ($change->before ?? null) instanceof \stdClass) {
                    $steps[$seq] = [$from, $to, $migration, $change->before, $change->after ?? null];
                }
            }
        }
        [$current, $names, $warnings] = [[$this->field], [], []];
        foreach (array_reverse($steps, true) as $seq => [$from, $to, $migration, $before, $after]) {
            try {
                $step = Migrations::shipped()->step($from, $to);
                $older = array_values(array_unique(array_merge(...array_map(static fn (string $name): array => $step->fieldsBecoming($name, $before), $current))));
            } catch (ContentError) {
                $older = null;
            }
            if ($older === null || ($older === [] && array_filter($current, static fn (string $name): bool => self::valueIn($after, $name) !== null) !== [])) {
                $warnings[] = "redact could not see through the content format step $migration from format $from to $to: the log entries up to seq " . ($seq - 1) . " may hold an old value under another name of the Field. Look the name up in content/.changes/log/ and redact it too.";
                $older = $current;
            }
            $names[$seq] = $current = $older;
        }

        return [$names, $warnings];
    }

    /** The value at a Field path of a whole Page, as a `$page` change holds it. */
    private static function valueIn(mixed $page, string $field): mixed
    {
        $path = FieldPath::parse($field);
        $fields = $page instanceof \stdClass ? $page->fields ?? null : null;

        return $path->read($fields instanceof \stdClass ? $fields->{$path->field} ?? null : null)[1];
    }

    /** Refuses anything but a Field of a Page or of a media file, or a media file's `$file`. */
    private static function checkAddress(string $record, string $field): void
    {
        if (Ids::isMedia($record)) {
            if ($field !== '$file' && !MediaFile::hasField($field)) {
                throw new ContentError(Library::notAField($field) . ', or $file for its bytes.');
            }

            return;
        }
        if (!Ids::isPage($record)) {
            throw new ContentError("$record is neither a Page's pg_ ID nor a media file's md_ ID.");
        }
        FieldPath::parse($field);
        $parts = explode('/', $field);
        if (in_array($field, Page::OWN, true)) {
            throw new ContentError("$field is not a Field: redact rewrites the old values of one Field, not a Page's place or who sees it.");
        }
        if (count($parts) !== 1 && (count($parts) !== 3 || str_starts_with($parts[2], '$'))) {
            throw new ContentError("$field is not a Field: redact rewrites the old values of one Field, not a Page's Sections or their order, Variant or Tone.");
        }
    }

    /**
     * A pending Change set that holds an old value would bring it back into the log when it goes live,
     * so it goes first: published, or deleted. A conflicted one also holds what it found live. A
     * rejected one never goes live, and is only kept to tell its author.
     *
     * @return list<string> the files of the rejected ones that hold an old value
     */
    private function rejectedOrRefuse(): array
    {
        [$record, $field] = [$this->record, $this->field];
        [$holding, $rejected] = [[], []];
        foreach (glob("{$this->site->content}/.changes/pending/*.json") ?: [] as $file) {
            if (str_starts_with(basename($file), 'mg_')) {
                continue;
            }
            $set = Json::decode((string) file_get_contents($file));
            if (!$set instanceof \stdClass || !is_array($set->changes ?? null)) {
                throw new ContentError('pending/' . basename($file) . ' is not a Change set.');
            }
            $changes = array_filter($set->changes, static fn (mixed $change): bool => $change instanceof \stdClass);
            $conflicts = array_filter(is_array($set->conflicts ?? null) ? $set->conflicts : [], static fn (mixed $conflict): bool => $conflict instanceof \stdClass);
            if (array_filter($changes, $this->holdsOldValue(...)) !== [] || array_filter($conflicts, fn (\stdClass $conflict): bool => $this->conflictHoldsOldValue($conflict, $changes)) !== []) {
                if (($set->status ?? null) === 'rejected') {
                    $rejected[] = $file;
                } else {
                    $holding[] = 'pending/' . basename($file);
                }
            }
        }
        if ($holding !== []) {
            throw new ContentError(implode(', ', $holding) . " still holds a value of $record $field that is not live. Publish or delete it, then redact.");
        }

        return $rejected;
    }

    private function holdsOldValue(\stdClass $change): bool
    {
        if ($this->isWhole) {
            return ($change->page ?? null) === $this->record;
        }
        if ($this->field === '$file') {
            return ($change->page ?? null) === $this->record && in_array($change->field ?? null, ['$file', '$media'], true);
        }
        $json = Json::encode($change);
        // A copy, since redacting changes the objects it is given.
        $copy = Json::decode($json);

        return $copy instanceof \stdClass && Json::encode($this->redactedChange($copy, [$this->field], [$this->field])) !== $json;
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

    /**
     * The entry with the Field's old values redacted, on a copy: the stored entry is left as it is.
     *
     * @param array<int, list<string>> $names from olderNames()
     */
    private function redactedEntry(int $seq, \stdClass $entry, array $names): \stdClass
    {
        $after = [$this->field];
        foreach ($names as $step => $older) {
            if ($step <= $seq) {
                break;
            }
            $after = $older;
        }
        // Only a step's own entry holds the Page under both names.
        $before = $names[$seq] ?? $after;
        $copy = Json::decode(Json::encode($entry));
        if (!$copy instanceof \stdClass || !is_array($copy->changes ?? null)) {
            throw new ContentError("The log entry $seq needs changes.");
        }
        $changes = [];
        foreach ($copy->changes as $change) {
            if (!$change instanceof \stdClass) {
                throw new ContentError("The log entry $seq holds a change that is not an object.");
            }
            $stored = Json::encode($change);
            $change = $this->redactedChange($change, $before, $after);
            if (Json::encode($change) === $stored || !Json::equal($change->before, $change->after)) {
                $changes[] = $change;
            }
        }
        $copy->changes = $changes;

        return $copy;
    }

    /**
     * The change with the Field's old values redacted, where it addresses the Field, lies inside it, or holds it.
     *
     * @param list<string> $before what the Field is called in the change's `before`
     * @param list<string> $after and in its `after`
     */
    private function redactedChange(\stdClass $change, array $before, array $after): \stdClass
    {
        if ($this->isWhole && ($change->page ?? null) === $this->record) {
            return self::blank($change);
        }
        if (($change->page ?? null) === $this->record && is_string($change->field ?? null) && $this->field !== '$file') {
            foreach ($before as $name) {
                $change->before = $this->redactedSide($change->before ?? null, $change->field, $change->lang ?? null, $name);
            }
            foreach ($after as $name) {
                $change->after = $this->redactedSide($change->after ?? null, $change->field, $change->lang ?? null, $name);
            }
        }

        return $change;
    }

    /** Whether the record is erased already, or was never there. */
    private function isErased(): bool
    {
        return !isset((new History($this->site, $this->publish))->deleted()[$this->record]);
    }

    private function isAbout(\stdClass $entry): bool
    {
        return array_filter(is_array($entry->changes ?? null) ? $entry->changes : [], fn (mixed $change): bool => $change instanceof \stdClass && ($change->page ?? null) === $this->record) !== [];
    }

    /**
     * A change on the erased record without any value: a whole record keeps the names of its Fields, and a change of one
     * Field changes nothing any more, so it goes. Where a Page lay, who saw it and which version a file had stay.
     */
    private static function blank(\stdClass $change): \stdClass
    {
        $field = is_string($change->field ?? null) ? $change->field : '';
        if (in_array($field, ['$path', UrlTree::SLUG, '$file', ...Page::OWN], true)) {
            return $change;
        }
        foreach (['before', 'after'] as $side) {
            $record = $change->{$side} ?? null;
            if (in_array($field, ['$page', '$media'], true) && $record instanceof \stdClass) {
                foreach (array_keys(get_object_vars($record->fields instanceof \stdClass ? $record->fields : new \stdClass())) as $name) {
                    $record->fields->{$name} = null;
                }
                unset($record->translations);
            } else {
                $change->{$side} = null;
            }
        }

        return $change;
    }

    /** A change's `before` or `after` at $path, with the old values of the Field called $field there redacted. */
    private function redactedSide(mixed $value, string $path, mixed $lang, string $field): mixed
    {
        $lang = is_string($lang) ? $lang : null;
        $parts = explode('/', $field);

        return match (true) {
            $path === $field => $this->redacted($value, $path, $lang, $field),
            // Below a Field, only a Translation addresses a list item. Anything else lies inside a sections Field.
            str_starts_with($path, "$field/") => $lang !== null && $lang !== $this->sourceLanguage
                ? $this->redacted($value, $path, $lang, $field)
                : throw self::holdsSections($field),
            $path === '$page' || $path === '$media' => $this->inRecord($value, $field),
            count($parts) === 3 && $path === $parts[0] => $this->inField($value, $field),
            count($parts) === 3 && $path === "$parts[0]/$parts[1]" => $this->inSection($value, $field),
            default => $value,
        };
    }

    /** A whole Page or media file record, as `$page` and `$media` hold it, with the Field's old values redacted. */
    private function inRecord(mixed $record, string $field): mixed
    {
        if (!$record instanceof \stdClass || !($record->fields ?? null) instanceof \stdClass) {
            return $record;
        }
        $name = FieldPath::parse($field)->field;
        if (property_exists($record->fields, $name)) {
            $record->fields->{$name} = $this->inField($record->fields->{$name}, $field);
        }
        $translations = $record->translations ?? null;
        foreach ($translations instanceof \stdClass ? get_object_vars($translations) : [] as $lang => $byPath) {
            foreach ($byPath instanceof \stdClass ? get_object_vars($byPath) : [] as $at => $translation) {
                $at = (string) $at;
                if (($at === $field || str_starts_with($at, "$field/")) && $this->redacted($translation, $at, (string) $lang, $field) === null) {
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
    private function inField(mixed $value, string $field): mixed
    {
        $path = FieldPath::parse($field);
        [$there, $held] = $path->read($value);
        $redacted = $this->redacted($held, $field, null, $field);

        return $there && $redacted !== $held ? $path->write($value, $redacted) : $value;
    }

    /** A whole Section, as a change on `<field>/se_…` holds it, with the Field inside it redacted. */
    private function inSection(mixed $section, string $field): mixed
    {
        $name = explode('/', $field)[2];
        if ($section instanceof \stdClass && ($section->fields ?? null) instanceof \stdClass && property_exists($section->fields, $name)) {
            $section->fields->{$name} = $this->redacted($section->fields->{$name}, $field, null, $field);
        }

        return $section;
    }

    /**
     * $value as it stays: unchanged while it is the live value at $path in $lang, and `null` otherwise.
     *
     * @param string $field what the Field is called where $path comes from, which $path is or lies below
     */
    private function redacted(mixed $value, string $path, ?string $lang, string $field): mixed
    {
        if ($value === null) {
            return null;
        }
        if (is_array($value) && $value !== [] && array_filter($value, static fn (mixed $item) => !($item instanceof \stdClass && Ids::is('se', $item->id ?? null))) === []) {
            throw self::holdsSections($path);
        }
        [$there, $live] = $this->live($this->field . substr($path, strlen($field)), $lang);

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
