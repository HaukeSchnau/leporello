<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\AtomicFiles;
use Leporello\Content\Ids;
use Leporello\Content\Page;
use Leporello\Content\Pages;
use Leporello\Schema\Site;
use Leporello\TestHooks;

/**
 * The Change sets that go live by themselves, as the people in the panel manage them: approved ones
 * waiting for their `publishAt`, the scheduled reverts (`rv_`) that end one that is live, and those a
 * wake-up found conflicted. Everyone who may change what is in one sees and changes it, because whoever scheduled
 * the Christmas hours may be on holiday when they need to change.
 *
 * What a set changes is settled once it is scheduled. Only its times can move; to edit anything else,
 * it goes back to a draft first.
 *
 * @phpstan-import-type Refusal from Publish
 * @phpstan-type BadTime array{result: 'badTime', code: 'start'|'startSkipped'|'startPassed'|'end'|'endSkipped'|'endPassed'|'endBeforeStart'}
 */
final readonly class Scheduled
{
    private const string UTC = 'Y-m-d\TH:i:s\Z';

    private Pending $pending;
    private ChangeLog $log;

    /** @param string $content the Site's `content/` folder */
    public function __construct(private string $content, private WallClock $clock, private Publish $publish, private EditingChangeSets $sets)
    {
        $this->pending = $publish->pending();
        $this->log = new ChangeLog("$content/.changes/log", new AtomicFiles("$content/.changes/tmp"));
    }

    /** @return list<ChangeSet> by the time each goes live, or was to */
    public function all(): array
    {
        $all = array_values(array_filter($this->pending->all(''), self::isScheduled(...)));
        usort($all, static fn (ChangeSet $a, ChangeSet $b): int => [strtotime((string) $a->publishAt()), $a->id] <=> [strtotime((string) $b->publishAt()), $b->id]);

        return $all;
    }

    /** Who a set is from: its author, or for a scheduled revert, the author of the set it reverts. */
    public function authorOf(ChangeSet $set): string
    {
        $reverts = $set->reverts();
        $seq = $reverts === null ? null : $this->log->seqOf($reverts);

        $live = $seq === null ? null : $this->log->changeSet($seq);

        return $live === null ? $set->author : ($live->writtenBy() === null ? $live->author : $live->answersFor());
    }

    /**
     * Approves $author's draft for the record $record to go live at $start and, with $end, back at
     * $end, both on the Site's wall clock. It is held to everything a Publish checks, now: what keeps
     * it from going live now comes back at once, and the draft stays a draft. Asked again after a lost answer, it says the same.
     *
     * @param array{?string, int, array<string, int>, ?list<array{page?: ?string, field: string, lang: ?string, before: mixed, after: mixed}>} $seen the draft as the person saw it (EditingChangeSets)
     * @return Refusal|BadTime|array{result: 'approved'|'missing', id: string}|array{result: 'stale', id: string, rev: ?int}
     */
    public function approve(string $author, string $record, array $seen, mixed $start, mixed $end): array
    {
        return $this->publish->hold(function () use ($author, $record, $seen, $start, $end): array {
            $set = $this->sets->of($author, $record);
            $asked = $seen[0] === null || $set?->id === $seen[0] ? null : $this->get($seen[0]);
            if ($asked !== null && $asked->approvedBy() === $author && $asked->rev === $seen[1] && $this->shownTimes($asked) === ['start' => $start, 'end' => $end]) {
                return ['result' => 'approved', 'id' => $asked->id];
            }
            if ($set === null) {
                return ['result' => 'missing', 'id' => $record];
            }
            if (!$this->sets->isAsSeen($set, $record, $seen)) {
                return ['result' => 'stale', 'id' => $set->id, 'rev' => $set->rev];
            }
            $times = $this->times($start, $end);
            if (isset($times['code'])) {
                return $times;
            }
            $refusal = $this->publish->refusal($set);
            if ($refusal !== null) {
                return $refusal;
            }
            $this->sets->leaves($author, $record, $set->scheduled($author, ...$times));

            return ['result' => 'approved', 'id' => $set->id];
        });
    }

    /**
     * Has the Page $page go off the Website at $start and, with $end, back at $end, as a set of its Status alone by
     * $author. What they have begun to write on the Page goes on waiting, as it does when the Page goes at once
     * (PageOffline). The same press arriving again is told what became of its plan, also when someone moved it since.
     *
     * @return Refusal|BadTime|array{result: 'approved'|'unknown'|'unchanged', id: string}|array{result: 'already', id: string, seq: int}
     */
    public function offline(string $author, string $page, mixed $start, mixed $end): array
    {
        return $this->publish->hold(function () use ($author, $page, $start, $end): array {
            $pages = new Pages($this->content, new AtomicFiles("$this->content/.changes/tmp"));
            $status = $pages->pathOf($page) === null ? null : $pages->get($page)->status;
            if ($status === null || $status === 'draft') {
                return ['result' => $status === null ? 'unknown' : 'unchanged', 'id' => $page];
            }
            $change = new FieldChange($page, Page::STATUS, null, $status, 'draft');
            $this->publish->demand([$change]);
            $id = $this->publish->newId();
            $before = $this->publish->madeBefore($id);
            if ($before !== null && $before[0]->changes != [$change]) {
                // Another press made something else under that ID, which stays.
                return ['result' => 'conflicted', 'id' => $id, 'conflicts' => []];
            }
            if (isset($before[1])) {
                return ['result' => 'already', 'id' => $id, 'seq' => $before[1]];
            }
            if ($before !== null) {
                // The press arrived before: its plan waits, with whatever times it has by now, or someone took it back since.
                return $this->get($id) === null ? ['result' => 'unchanged', 'id' => $page] : ['result' => 'approved', 'id' => $id];
            }
            $times = $this->times($start, $end);
            if (isset($times['code'])) {
                return $times;
            }
            $set = ChangeSet::editing($id, ChangeSet::siteFormat("$this->content/.changes"), $author, TestHooks::now(), $this->log->head(), [$change]);
            $refusal = $this->publish->refusal($set);
            if ($refusal !== null) {
                return $refusal;
            }
            $this->pending->put($set->scheduled($author, ...$times));

            return ['result' => 'approved', 'id' => $set->id];
        });
    }

    /**
     * Moves the times of the scheduled set $id, which $by then approves. A scheduled revert has only
     * an $end: a later one moves it, and null deletes it, so the change it would undo stays. Nothing
     * moves when the set has other times by now than $before, those the person saw. A set that missed its
     * time takes a new one, which approves it again.
     *
     * @param array{start: ?string, end: ?string} $before on the Site's wall clock
     * @return BadTime|array{result: 'moved'|'cancelled'|'gone'|'conflicted'|'movedAgain', id: string}
     */
    public function move(string $by, string $id, array $before, mixed $start, mixed $end): array
    {
        return $this->publish->hold(function () use ($by, $id, $before, $start, $end): array {
            $set = $this->get($id);
            if ($set === null) {
                return ['result' => 'gone', 'id' => $id];
            }
            $this->publish->demand($set->changes);
            // Somebody else may give a set that is held back the very times it has, which is how it is released.
            if ($set->status === 'approved' && $set->approvedBy() === $by && $this->shownTimes($set) === ['start' => $start, 'end' => $end]) {
                return ['result' => 'moved', 'id' => $id];
            }
            if ($this->shownTimes($set) !== $before) {
                return ['result' => 'movedAgain', 'id' => $id];
            }
            if ($set->isScheduledRevert() && $end === null) {
                $this->pending->drop($id);

                return ['result' => 'cancelled', 'id' => $id];
            }
            if ($set->status === 'conflicted' && !$set->missedItsTime()) {
                return ['result' => 'conflicted', 'id' => $id];
            }
            if ($set->isScheduledRevert()) {
                $time = $this->time($end, 'end');
                if (is_array($time)) {
                    return $time;
                }
                $times = [gmdate(self::UTC, $time), null];
            } else {
                $times = $this->times($start, $end);
                if (isset($times['code'])) {
                    return $times;
                }
            }
            $this->pending->put($set->scheduled($by, ...$times));

            return ['result' => 'moved', 'id' => $id];
        });
    }

    /**
     * Takes the scheduled set $id back: into a draft of $author's, who edits it or resolves its
     * conflicts there and publishes or schedules it again. What it says about the files its Page shows is their
     * draft of each file again. A scheduled revert becomes a draft with a
     * new ID, since an `rv_` is always the schedule's. An Assistant's set, which can span many Pages,
     * goes back to its review as a Proposal. An editor has one draft per record, so a set of which they are
     * editing a record already stays scheduled, and so do an order of Pages and the return of a deleted file,
     * which have no draft.
     *
     * @param ?int $rev the `rev` of the set as the person saw it scheduled: one that was a draft again since is another
     * @return array{result: 'draft', id: string, record: string}|array{result: 'proposed'|'gone'|'manyRecords'|'orderedPages'|'deletedFile'|'draftExists', id: string}
     */
    public function takeBack(string $author, string $id, ?int $rev = null): array
    {
        return $this->publish->hold(function () use ($author, $id, $rev): array {
            $set = $this->get($id);
            if ($set !== null && $rev !== null && $set->rev !== $rev) {
                return ['result' => 'gone', 'id' => $id];
            }
            if ($set === null) {
                $draft = $this->sets->draft($id);

                return $draft?->author === $author ? ['result' => 'draft', 'id' => $id, 'record' => (string) $draft->record()] : ['result' => 'gone', 'id' => $id];
            }
            $this->publish->demand($set->changes);
            if (str_starts_with($set->author, 'mcp:')) {
                $this->pending->put($set->proposedAgain());

                return ['result' => 'proposed', 'id' => $id];
            }
            if ($set->ordersPages()) {
                return ['result' => 'orderedPages', 'id' => $id];
            }
            if ($set->addsFiles()) {
                // The end of a file's deletion. Its draft would be one of a file that is not there, and look like an upload that waits.
                return ['result' => 'deletedFile', 'id' => $id];
            }
            $record = $set->record();
            if ($record === null || !$set->edits($record)) {
                return ['result' => 'manyRecords', 'id' => $id];
            }
            $draft = $set->takenBack($set->isScheduledRevert() ? Ids::newChangeSet() : $id, $author, $this->log->head(), TestHooks::now());
            $drafts = $this->sets->apart($draft);
            if ($drafts === null) {
                return ['result' => 'draftExists', 'id' => $id];
            }
            $this->pending->together($drafts, $draft->id === $id ? [] : [$id]);

            return ['result' => 'draft', 'id' => $draft->id, 'record' => $record];
        });
    }

    /**
     * When $set goes live and back on the Site's wall clock, as the panel shows it: a scheduled revert
     * has an end alone.
     *
     * @return array{start: ?string, end: ?string}
     */
    public function shownTimes(ChangeSet $set): array
    {
        [$start, $end] = $set->isScheduledRevert() ? [null, $set->publishAt()] : [$set->publishAt(), $set->revertAt()];

        return ['start' => $start === null ? null : $this->clock->show($start), 'end' => $end === null ? null : $this->clock->show($end)];
    }

    /** The scheduled set $id, or null when it is live, gone or not scheduled. */
    private function get(string $id): ?ChangeSet
    {
        $set = $this->pending->get($id);

        return $set !== null && self::isScheduled($set) ? $set : null;
    }

    private static function isScheduled(ChangeSet $set): bool
    {
        if ($set->changes === [] || !in_array($set->status, ['approved', 'conflicted'], true)) {
            return false;
        }
        // A time that is no instant never comes: the Schedule skips the set too, and `check` reports it.
        $times = array_filter([$set->publishAt(), $set->revertAt()], is_string(...));

        return isset($times[0]) && !in_array(null, array_map(Schedule::instant(...), $times), true);
    }

    /** @return array{string, ?string}|BadTime `publishAt` and `revertAt` in UTC */
    private function times(mixed $start, mixed $end): array
    {
        $publishAt = $this->time($start, 'start');
        if (is_array($publishAt)) {
            return $publishAt;
        }
        $revertAt = $end === null ? null : $this->time($end, 'end');
        if (is_array($revertAt)) {
            return $revertAt;
        }
        if ($revertAt !== null && $revertAt <= $publishAt) {
            return ['result' => 'badTime', 'code' => 'endBeforeStart'];
        }

        return [gmdate(self::UTC, $publishAt), $revertAt === null ? null : gmdate(self::UTC, $revertAt)];
    }

    /**
     * @param 'start'|'end' $which
     * @return int|BadTime a Unix time still to come
     */
    private function time(mixed $time, string $which): int|array
    {
        if (!is_string($time) || !WallClock::reads($time)) {
            return ['result' => 'badTime', 'code' => $which];
        }
        $instant = $this->clock->instant($time);

        return match (true) {
            $instant === null => ['result' => 'badTime', 'code' => "{$which}Skipped"],
            $instant <= TestHooks::time() => ['result' => 'badTime', 'code' => "{$which}Passed"],
            default => $instant,
        };
    }
}
