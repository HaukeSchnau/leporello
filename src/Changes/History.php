<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\AtomicFiles;
use Leporello\Content\Ids;
use Leporello\Content\Page;
use Leporello\Content\Pages;
use Leporello\ContentError;
use Leporello\Media\Library;
use Leporello\Media\MediaFile;
use Leporello\SiteFiles;

/**
 * The Change log by record: which entries changed a Page or a media file, what the record held after each,
 * and which records are deleted.
 *
 * `storage/state/history.json` holds the entries of each record and of each person by seq, so nobody waits for the whole log. It is
 * derived from the log and holds no value of any Field, so whoever reads it needs no Site lock: two that bring
 * it up at once write the same, and a `redact` leaves nothing in it. What a record held comes from the
 * log each time, backwards from the record as it is now: each entry since gives its `before` back.
 *
 * It also holds the Pages each file was on last, by their IDs, so that a file on no Page any more is still known to
 * belong to somebody (Users\Access).
 *
 * @phpstan-type Index array{seq: int, id: string, records: array<string, list<int>>, deleted: array<string, int>, steps: list<int>, erased: list<string>, authors: array<string, list<int>>, places: array<string, list<string>>}
 */
final class History
{
    /** The version of a record from before its oldest entry, when that did not create it: what a hand-built Site started with, or what is left after pruning. */
    public const int START = 0;

    private readonly ChangeLog $log;
    private readonly AtomicFiles $files;
    private readonly Pages $pages;
    private readonly Library $library;
    private readonly string $file;

    /** @var Index|null */
    private ?array $index = null;

    public function __construct(private readonly SiteFiles $site, private readonly Publish $publish)
    {
        $this->files = new AtomicFiles("$site->content/.changes/tmp");
        $this->log = new ChangeLog("$site->content/.changes/log", $this->files);
        $this->pages = new Pages($site->content, $this->files);
        $this->library = Library::of($site);
        $this->file = $site->storagePath('state') . '/history.json';
    }

    /** @return list<int> the entries that changed $record, the newest first, without content format steps */
    public function of(string $record): array
    {
        return array_reverse($this->index()['records'][$record] ?? []);
    }

    /** @return list<string> every Page and media file the log names, whether it is still there or not */
    public function records(): array
    {
        return array_map(strval(...), array_keys($this->index()['records']));
    }

    /** @return array<string, list<int>> by who put them online and by who wrote them, the entries people see in the history, the oldest first */
    public function authors(): array
    {
        return $this->index()['authors'];
    }

    /**
     * Each Page and media file that is deleted, with the entry that did it, the last one deleted first. One that was
     * erased is among them until nothing of it is left, so a run that was cut short can be started again.
     *
     * @return array<string, int>
     */
    public function deleted(): array
    {
        $deleted = array_diff_key($this->index()['deleted'], array_flip(array_filter($this->index()['erased'], $this->isBlank(...))));
        arsort($deleted);

        return $deleted;
    }

    /**
     * The Pages that had $file by the last entry that put it on one, took it off or deleted it together with one.
     *
     * @return ?list<string> none when it came and was on no Page since, null when the log doesn't know the file
     */
    public function lastPlaces(string $file): ?array
    {
        return $this->index()['places'][$file] ?? null;
    }

    /** Whether the entry that deleted $record holds no value of it any more. */
    private function isBlank(string $record): bool
    {
        foreach ($this->set($this->index()['deleted'][$record] ?? 0)->changes ?? [] as $change) {
            if ($change->page === $record && $change->before instanceof \stdClass && $change->before->fields instanceof \stdClass) {
                return array_filter(get_object_vars($change->before->fields), static fn (mixed $value): bool => $value !== null) === []
                    && (Ids::isPage($record) || $this->library->oldBytes($record) === []);
            }
        }

        return true;
    }

    public function set(int $seq): ?ChangeSet
    {
        return $seq === 0 ? null : $this->log->changeSet($seq);
    }

    /**
     * Whether $set, in the log, undoes one that itself undid another, so that what that one had put online is there
     * again. One that undoes this again takes it back once more.
     */
    public function bringsBack(ChangeSet $set): bool
    {
        $undone = $set->reverts() === null ? null : $this->ofRecord((string) $set->record(), $set->reverts());

        return $undone?->reverts() !== null && !$this->bringsBack($undone);
    }

    /** The set $id among the entries of $record. */
    private function ofRecord(string $record, string $id): ?ChangeSet
    {
        foreach ($this->of($record) as $seq) {
            $set = $this->set($seq);
            if ($set?->id === $id) {
                return $set;
            }
        }

        return null;
    }

    /** Whether the oldest entry of $record leaves open what was there before it, so that this is a version too. */
    public function hasStart(string $record): bool
    {
        $seqs = $this->index()['records'][$record] ?? [];
        foreach ($seqs === [] ? [] : $this->set($seqs[0])->changes ?? [] as $change) {
            if ($change->page === $record && in_array($change->field, ['$page', '$media'], true)) {
                return $change->before !== null;
            }
        }

        return $seqs !== [];
    }

    /**
     * The Page after the entry $seq, at the format the Site is at, and its path. For a deleted one, $seq is an
     * entry from before that.
     *
     * @return ?array{Page, string} null when the Page was not there, or its log says no more what it held
     */
    public function page(string $record, int $seq): ?array
    {
        $live = $this->pages->pathOf($record);
        [$page, $path] = $live === null ? [null, null] : [$this->pages->get($record), $live];
        $returned = [];
        foreach ($this->since($record, $seq) as $set) {
            $fields = [];
            foreach ($set->changes as $change) {
                if ($change->page !== $record) {
                    continue;
                }
                if ($change->field === '$path') {
                    $path = is_string($change->before) ? $change->before : null;
                } elseif ($change->field === '$page') {
                    $page = $change->before === null ? null : Page::fromDecoded($change->before, "$record \$page");
                } else {
                    $fields[] = $change->inverse();
                    if ($change->after === null && preg_match('~\A([^/]+)/se_[^/]+\z~', $change->field, $stack) === 1) {
                        $returned[$stack[1]] = true;
                    }
                }
            }
            $page = $page === null ? null : $this->publish->replayed($page, $fields);
        }

        foreach (array_keys($returned) as $field) {
            $order = $page === null ? null : $this->orderAt($record, (string) $field, $seq);
            $page = $page === null || $order === null ? $page : $this->publish->replayed($page, [new FieldChange($record, "$field/\$order", null, null, $order)]);
        }

        return $page === null || $path === null ? null : [$this->atFormatNow($page, $path, $seq), $path];
    }

    public function media(string $record, int $seq): ?MediaFile
    {
        $file = $this->library->get($record);
        foreach ($this->since($record, $seq) as $set) {
            $changes = [];
            foreach ($set->changes as $change) {
                if ($change->page === $record && $change->field === '$media') {
                    $file = $change->before === null ? null : MediaFile::fromDecoded($change->before, "$record \$media");
                } elseif ($change->page === $record) {
                    $changes[] = $change->inverse();
                }
            }
            $file = $file === null ? null : $this->publish->media()->replayed($file, $changes);
        }

        return $file;
    }

    /** The record of a deleted file as it was, while its bytes are kept. */
    public function deletedMedia(string $record): ?MediaFile
    {
        $seq = $this->index()['deleted'][$record] ?? null;
        $file = $seq === null ? null : $this->media($record, $seq - 1);

        return $file !== null && $this->library->has($record, $file->file()) ? $file : null;
    }

    /**
     * The entries on $record after $seq, content format steps included, the newest first.
     *
     * @return \Generator<ChangeSet>
     */
    private function since(string $record, int $seq): \Generator
    {
        $index = $this->index();
        $seqs = [...$index['records'][$record] ?? [], ...$index['steps']];
        rsort($seqs);
        foreach ($seqs as $at) {
            $set = $at > $seq ? $this->set($at) : null;
            if ($set !== null) {
                yield $set;
            }
        }
    }

    /**
     * The order of the Sections in $field after the entry $seq. An entry that removes a Section doesn't say where it
     * stood, so undoing it alone would put the Section last. The nearest entry before that says the whole order
     * does, with what came and went since.
     *
     * @return ?list<string> null when no entry says it
     */
    private function orderAt(string $record, string $field, int $seq): ?array
    {
        $order = null;
        $later = [];
        foreach ($this->of($record) as $at) {
            $set = $at > $seq ? null : $this->set($at);
            foreach ($set->changes ?? [] as $change) {
                if ($change->page === $record && $change->lang === null) {
                    $whole = match ($change->field) {
                        '$page' => $change->after instanceof \stdClass && $change->after->fields instanceof \stdClass ? $change->after->fields->{$field} ?? null : null,
                        $field => $change->after,
                        default => null,
                    };
                    $order ??= $change->field === "$field/\$order" ? $change->after : (is_array($whole) ? array_column($whole, 'id') : null);
                }
            }
            if ($order !== null) {
                break;
            }
            $later[] = $set;
        }
        if (!is_array($order)) {
            return null;
        }
        $order = array_values(array_filter($order, is_string(...)));
        foreach (array_reverse($later) as $set) {
            foreach ($set->changes ?? [] as $change) {
                if ($change->page === $record && preg_match('~\A' . preg_quote($field, '~') . '/(se_[^/]+)\z~', $change->field, $section) === 1) {
                    $order = array_values(array_diff($order, [$section[1]]));
                    if ($change->after !== null) {
                        $order[] = $section[1];
                    }
                }
            }
        }

        return $order;
    }

    /** A Page from before content format steps, taken through each of them. A step down and the step up after it cancel out. */
    private function atFormatNow(Page $page, string $path, int $seq): Page
    {
        $steps = [];
        foreach ($this->index()['steps'] as $at) {
            $step = $at > $seq ? $this->set($at) : null;
            $to = $step?->migratesTo();
            if ($step === null || $to === null) {
                continue;
            }
            $last = end($steps);
            if ($last !== false && [$last[1], $last[2]] === [$to, $step->format]) {
                array_pop($steps);
            } else {
                $steps[] = [$step, $step->format, $to];
            }
        }
        if ($steps === []) {
            return $page;
        }
        $set = ChangeSet::bySync('cs_history', $page->format, [new FieldChange($page->id, '$page', null, null, Pages::json($page)), new FieldChange($page->id, '$path', null, null, $path)]);
        foreach ($steps as [$step, $from, $to]) {
            $set = Migrations::shipped()->step($from, $to)->rewritten($set, $step) ?? throw new ContentError("The step to format $to has no place for $page->id.");
        }

        return Page::fromDecoded($set->changes[0]->after, "$page->id \$page");
    }

    /** @return Index brought up to the log's head */
    private function index(): array
    {
        if ($this->index !== null) {
            return $this->index;
        }
        $head = $this->log->head();
        $oldest = $this->log->oldest();
        $index = $this->stored($head, $oldest);
        $fresh = $index === null;
        $index ??= ['seq' => max(0, $oldest - 1), 'id' => '', 'records' => [], 'deleted' => [], 'steps' => [], 'erased' => [], 'authors' => [], 'places' => []];
        for ($seq = $index['seq'] + 1; $seq <= $head; $seq++) {
            $set = $this->log->changeSet($seq);
            if ($set === null) {
                break;
            }
            $index = self::with($index, $seq, $set);
            $fresh = true;
        }
        if ($oldest > 1) {
            // Pruning took the entries before.
            $kept = static fn (int $seq): bool => $seq >= $oldest;
            foreach (['records', 'authors'] as $of) {
                $index[$of] = array_filter(array_map(static fn (array $seqs): array => array_values(array_filter($seqs, $kept)), $index[$of]), static fn (array $seqs): bool => $seqs !== []);
            }
            $index['deleted'] = array_filter($index['deleted'], $kept);
            $index['steps'] = array_values(array_filter($index['steps'], $kept));
        }
        // An empty log has no entry the index could be known by, and costs nothing to read.
        if ($fresh && $head > 0) {
            SiteFiles::storageBeside($this->site->content, 'state');
            $this->files->replace($this->file, json_encode(['records' => (object) $index['records'], 'deleted' => (object) $index['deleted'], 'authors' => (object) $index['authors'], 'places' => (object) $index['places']] + $index, JSON_THROW_ON_ERROR));
        }

        return $this->index = $index;
    }

    /**
     * @param Index $index
     * @return Index
     */
    private static function with(array $index, int $seq, ChangeSet $set): array
    {
        [$index['seq'], $index['id']] = [$seq, $set->id];
        if ($set->migratesTo() !== null) {
            $index['steps'][] = $seq;

            return $index;
        }
        $erased = $set->erases();
        if ($erased !== null) {
            $index['erased'][] = $erased;
        }
        if ($set->isShownInHistory()) {
            foreach (array_filter([$set->answersFor(), $set->writtenBy()], is_string(...)) as $person) {
                $index['authors'][$person][] = $seq;
            }
        }
        $pages = array_values(array_unique(array_filter(array_column($set->changes, 'page'), static fn (string $record): bool => !Ids::isMedia($record))));
        $on = [];
        foreach ($set->changes as $change) {
            foreach (Ids::isMedia($change->page) ? [] : array_filter(Mentions::in([$change->before, $change->after]), Ids::isMedia(...)) as $file) {
                $on[$file][$change->page] = $change->page;
            }
            if ($change->field === '$media' && $change->before === null && $set->reverts() === null) {
                $index['places'][$change->page] ??= [];
            } elseif ($change->field === '$media' && $change->after === null) {
                // It went with all of them, also where an erased Page no longer says that it had the file.
                $on[$change->page] = ($on[$change->page] ?? []) + array_combine($pages, $pages);
            }
            if (($index['records'][$change->page][count($index['records'][$change->page] ?? []) - 1] ?? null) !== $seq) {
                $index['records'][$change->page][] = $seq;
            }
            if ($change->field === '$page' || $change->field === '$media') {
                unset($index['deleted'][$change->page]);
                if ($change->after === null) {
                    $index['deleted'][$change->page] = $seq;
                }
            }
        }
        $index['places'] = array_map(array_values(...), array_filter($on)) + $index['places'];

        return $index;
    }

    /** @return Index|null null when there is none, or it is of another log, as after a restore */
    private function stored(int $head, int $oldest): ?array
    {
        $json = @file_get_contents($this->file);
        $index = $json === false ? null : json_decode($json, true);
        if (!is_array($index) || !is_int($index['seq'] ?? null) || !is_string($index['id'] ?? null) || !is_array($index['records'] ?? null) || !is_array($index['deleted'] ?? null) || !is_array($index['steps'] ?? null) || !is_array($index['erased'] ?? null) || !is_array($index['authors'] ?? null)) {
            return null;
        }
        if (!is_array($index['places'] ?? null)) {
            // From a release that did not say where files were.
            return null;
        }
        if ($index['seq'] < 1 || $index['seq'] > $head || $index['seq'] < $oldest || $this->log->changeSet($index['seq'])?->id !== $index['id']) {
            return null;
        }
        /** @var Index $index the file only ever holds what index() wrote */
        return $index;
    }
}
