<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\AtomicFiles;
use Leporello\Content\Ids;
use Leporello\Content\Page;
use Leporello\Content\Pages;
use Leporello\Json;
use Leporello\Media\Uses;
use Leporello\Schema\Site;
use Leporello\TestHooks;

/**
 * "Rückgängig" after a Publish: a new Change set that `reverts` one in the log, by the person who
 * asked, published at once. Its `before` values are the `after` values it undoes, so when a colleague
 * changed one of those Fields since, Publish finds it conflicted and nothing is overwritten, unless it was
 * another paragraph of a text or another entry of a list (Merge). A record's history undoes
 * only what the entry changed on that record, whatever else went online with it. The
 * conflicted revert stays pending for its author, who resolves it Field by Field: keeping theirs
 * drops the Field, keeping mine takes the live value as its new `before`. Then it is approved again
 * and published. A choice counts only against the live value its author saw: when that moved again,
 * the revert stays conflicted and shows what is live now.
 *
 * @phpstan-import-type Answer from Publish
 * @phpstan-import-type Resolution from EditingChangeSets
 * @phpstan-type Refused array{result: 'unknown'|'cannot'|'nothing'|'orderMoved', id: string}
 *     |array{result: 'alreadyReverted', id: string, seq: int}
 */
final readonly class Reverts
{
    private string $changes;
    private AtomicFiles $files;

    /** @param string $content the Site's `content/` folder */
    public function __construct(private string $content, private Site $schema, private Publish $publish, private EditingChangeSets $sets)
    {
        $this->changes = "$content/.changes";
        $this->files = new AtomicFiles("$this->changes/tmp");
    }

    /**
     * Reverts the Change set $id on the record $page, a Page or a media file, for $author, or resolves
     * and publishes again the revert of it that conflicted. A revert of a set that edits another
     * record, a migration, or an adoption, which would delete what it recorded, `cannot` be. An order of Pages is on
     * no one record, so any Page will do, and one thing: when it moved since, there is nothing to choose from.
     *
     * A person has one revert of a set waiting. Asked without choices, it begins afresh under a new ID, with what is
     * asked for now. Choices answer the one that waits, and say which they were made on ($answers): for another one,
     * or for none, they count for nothing, so a tab left open never decides how much goes back.
     *
     * @param ?list<Resolution> $resolutions how $author resolves each Field that conflicts, if they did
     * @param bool $alone whether only what the set changed on $page is undone (own()), as its history offers
     * @param ?string $answers the ID of the waiting revert the choices were made on; a panel from before it says none
     * @return Answer|Refused|array{result: 'gone', id: string}
     */
    public function revert(string $author, string $page, string $id, ?array $resolutions, bool $alone = false, ?string $answers = null): array
    {
        return $this->publish->write(function () use ($author, $page, $id, $resolutions, $alone, $answers): Together|array {
            $waiting = $this->pending($author, $id);
            if ($resolutions !== null && ($waiting === null || ($answers !== null && $answers !== $waiting->id))) {
                $log = new ChangeLog("$this->changes/log", $this->files);
                // Also what is not open any more is told only to who may change what it was about.
                $this->publish->demand($log->changeSet($log->seqOf($id) ?? 0)->changes ?? []);
                $seq = $answers === null ? null : $log->seqOf($answers);

                // Sent again after a lost answer, it went online. Any other is an answer to a question nobody asks any more.
                return $seq === null ? ['result' => 'gone', 'id' => $id] : ['result' => 'already', 'id' => $answers, 'seq' => $seq];
            }
            $set = $resolutions === null ? $this->fromLog($author, $page, $id, $alone) : $waiting;
            if ($set instanceof ChangeSet && $set->ordersPages() && ($this->publish->refusal($set)['result'] ?? null) === 'conflicted') {
                $set = ['result' => 'orderMoved', 'id' => $id];
            }
            if (!$set instanceof ChangeSet) {
                // It can't be undone any more, or is, so nothing waits for an answer.
                $this->publish->pending()->drop($waiting?->id);

                return $set;
            }
            $this->publish->demand($set->changes);
            if ($resolutions === null) {
                // The question is asked anew, so the one from before is no longer open.
                $this->publish->pending()->drop($waiting?->id);
                $waiting = null;
            }
            if ($resolutions !== null) {
                $moved = $this->sets->moved($set);
                $resolved = $set->resolved($moved, $resolutions, $this->schema->sourceLanguage());
                if ($resolved === null) {
                    $conflicts = array_map(static fn (array $change): array => ['page' => $change['page'], 'field' => $change['field'], 'now' => $change['now']], $moved);
                    $this->publish->pending()->put($set->conflicted($conflicts));

                    return ['result' => 'conflicted', 'id' => $set->id, 'conflicts' => $conflicts];
                }
                $set = $resolved;
            }
            if ($set->changes === []) {
                $this->publish->pending()->drop($set->id);

                return ['result' => 'nothing', 'id' => $id];
            }

            return new Together($set->approved($author), was: $waiting);
        });
    }

    /** Drops $author's conflicted revert of $id, under the Site lock. Nothing on the live Site changes. */
    public function cancel(string $author, string $id): bool
    {
        return $this->publish->hold(function () use ($author, $id): bool {
            $set = $this->pending($author, $id);
            $this->publish->pending()->drop($set?->id);

            return $set !== null;
        });
    }

    /** $author's revert of the Change set $id that waits: one that conflicted. */
    public function pending(string $author, string $id): ?ChangeSet
    {
        return array_values(array_filter($this->sets->pending(), static fn (ChangeSet $set): bool => $set->isRevertBy($author, $id)))[0] ?? null;
    }

    /**
     * $author's reverts that wait for their answer and would change the record $record, or a file that the Page $record shows.
     *
     * @return list<ChangeSet>
     */
    public function on(string $author, string $record): array
    {
        $pages = new Pages($this->content, $this->files);
        $there = [$record => true] + (Ids::isPage($record) && $pages->pathOf($record) !== null ? Uses::inPage($pages->get($record)) : []);

        return array_values(array_filter(
            $this->sets->pending(),
            static fn (ChangeSet $set): bool => $set->reverts() !== null && $set->isRevertBy($author, $set->reverts()) && array_intersect_key($there, array_flip(array_column($set->changes, 'page'))) !== [],
        ));
    }

    /**
     * What revert() would do, as the set it would publish now. It writes nothing, so the question before it can say
     * what then happens.
     *
     * @return ChangeSet|Refused
     */
    public function would(string $author, string $page, string $id, bool $alone): ChangeSet|array
    {
        return $this->fromLog($author, $page, $id, $alone);
    }

    /**
     * What of a set in the log can be undone from the record $page at all, whatever happened since.
     *
     * @return list<FieldChange>
     */
    private static function scope(ChangeSet $live, string $page): array
    {
        if ($live->migratesTo() !== null || ChangeSet::isAdoption($live->id)) {
            return [];
        }

        return $live->edits($page) || $live->ordersPages() || $live->describesFiles() ? $live->changes : [];
    }

    /**
     * What of $set is the own of $record: of a media file what was changed on it alone, and of a Page, when nothing but
     * photos was described, those it shows. A file that went or came with others is one thing with them.
     *
     * @param ?Page $page the live Page, for one that has the ID $record
     */
    public static function own(ChangeSet $set, string $record, ?Page $page): ChangeSet
    {
        $shown = match (true) {
            Ids::isMedia($record) => [$record => true],
            $page !== null && $set->describesFiles() => Uses::inPage($page),
            default => null,
        };

        return $shown === null ? $set : $set->withChanges(array_values(array_filter($set->changes, static fn (FieldChange $change): bool => isset($shown[$change->page]))));
    }

    /**
     * What of $changes none of $reverts has undone. Each of those undid the whole set they are from, or, from the history
     * of one record, what the set said about files there.
     *
     * @param list<FieldChange> $changes
     * @param list<ChangeSet> $reverts
     * @return list<FieldChange>
     */
    private static function left(array $changes, array $reverts): array
    {
        if (array_filter($reverts, static fn (ChangeSet $revert): bool => !$revert->describesFiles()) !== []) {
            return [];
        }
        $undone = array_merge([], ...array_map(static fn (ChangeSet $revert): array => array_column($revert->changes, 'page'), $reverts));

        return array_values(array_filter($changes, static fn (FieldChange $change): bool => !in_array($change->page, $undone, true)));
    }

    /**
     * Whether the history of $page offers to undo $live, its own() part of a set, or says that it is undone. Undoing the entry that created the
     * record would delete it, which nobody means by that.
     *
     * @param list<ChangeSet> $reverts those that undid it or a part of it
     * @return 'can'|'done'|null
     */
    public static function offer(ChangeSet $live, string $page, array $reverts): ?string
    {
        $scope = self::scope($live, $page);
        if ($scope !== [] && self::left($scope, $reverts) === []) {
            return 'done';
        }
        $isWhole = array_filter($live->changes, static fn (FieldChange $change): bool => $change->page === $page && in_array($change->field, ['$page', '$media'], true)) !== [];

        return $scope === [] || $isWhole ? null : 'can';
    }

    /** The folder whose Pages $order puts in order, null when the Page it starts with is gone. */
    private function folderOf(ChangeSet $order): ?string
    {
        $path = (new Pages($this->content, $this->files))->pathOf($order->changes[0]->page ?? '');

        return $path === null ? null : dirname($path);
    }

    /** @return ChangeSet|Refused a fresh revert of the set $id in the log, asked for on $page, at the format the Site is at */
    private function fromLog(string $author, string $page, string $id, bool $alone): ChangeSet|array
    {
        $log = new ChangeLog("$this->changes/log", $this->files);
        $seq = $log->seqOf($id);
        $live = $seq === null ? null : $log->changeSet($seq);
        if ($seq === null || $live === null) {
            return ['result' => 'unknown', 'id' => $id];
        }
        // A set that created, moved or deleted the Page reverts like any other: its inverse puts the Page
        // back, with the files the set deleted along with it.
        if ($alone) {
            $pages = new Pages($this->content, $this->files);
            $live = self::own($live, $page, $pages->pathOf($page) === null ? null : $pages->get($page));
        }
        $scope = self::scope($live, $page);
        if ($scope === []) {
            return ['result' => 'cannot', 'id' => $id];
        }
        $reverts = [];
        $folder = $live->ordersPages() ? $this->folderOf($live) : null;
        $head = $log->head();
        $steps = [];
        for ($next = $seq + 1; $next <= $head; $next++) {
            $later = $log->changeSet($next);
            if ($later?->reverts() === $id) {
                $reverts[] = $later;
                if (self::left($scope, $reverts) === []) {
                    return ['result' => 'alreadyReverted', 'id' => $id, 'seq' => $next];
                }
            }
            if ($folder !== null && $later?->ordersPages() === true && $this->folderOf($later) === $folder) {
                // It may have left every place this order gave, and still be another order.
                return ['result' => 'orderMoved', 'id' => $id];
            }
            if ($later?->erases() !== null && in_array($later->erases(), array_column($live->changes, 'page'), true)) {
                // Nothing is left of what it would bring back, or of one of several files that went together.
                return ['result' => 'cannot', 'id' => $id];
            }
            $to = $later?->migratesTo();
            if ($later !== null && $to !== null) {
                $last = end($steps);
                if ($last !== false && [$last[1], $last[2]] === [$to, $later->format]) {
                    // A rollback and the way forward again: the format is the one from before both.
                    array_pop($steps);
                } else {
                    $steps[] = [$later, $later->format, $to];
                }
            }
        }
        $live = $live->withChanges(self::left($scope, $reverts));
        foreach ($steps as [$step, $from, $to]) {
            $live = Migrations::shipped()->step($from, $to)->rewritten($live, $step);
            if ($live === null) {
                return ['result' => 'cannot', 'id' => $id];
            }
        }

        $revert = ChangeSet::revertOf($live, $this->publish->newId(), ChangeSet::siteFormat($this->changes), $author, TestHooks::now());

        $revert = $revert->withChanges($this->past($revert));
        // Asked before anyone hears what it would change.
        $this->publish->demand($revert->changes);

        return $revert;
    }

    /**
     * The changes of $revert against the Site as it is now: one that others changed around in the same text or list
     * since leaves that as it is, and conflicts only where they changed the same paragraph or entry.
     *
     * @return list<FieldChange>
     */
    private function past(ChangeSet $revert): array
    {
        $now = [];
        foreach ($this->sets->moved($revert) as $moved) {
            $now["{$moved['page']} {$moved['field']} " . ($moved['lang'] ?? '')] = $moved['now'];
        }
        $changes = [];
        foreach ($revert->changes as $change) {
            $at = "$change->page $change->field " . ($change->lang ?? '');
            // The value to go back to is what the change made of `after`, so undoing runs from there.
            $merged = array_key_exists($at, $now) && !$change->translates($this->schema->sourceLanguage()) ? Merge::without($change->after, $change->before, $now[$at]) : null;
            if ($merged === null) {
                $changes[] = $change;
            } elseif (!Json::equal($now[$at], $merged[0])) {
                $changes[] = new FieldChange($change->page, $change->field, $change->lang, $now[$at], $merged[0]);
            }
        }

        return $changes;
    }
}
