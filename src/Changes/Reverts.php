<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\AtomicFiles;
use Leporello\Content\Ids;
use Leporello\Content\Pages;
use Leporello\Schema\Site;
use Leporello\TestHooks;

/**
 * "Rückgängig" after a Publish: a new Change set that `reverts` one in the log, by the person who
 * asked, published at once. Its `before` values are the `after` values it undoes, so when a colleague
 * changed one of those Fields since, Publish finds it conflicted and nothing is overwritten. The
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
     * record, a migration, or an adoption, which would delete what it recorded, `cannot` be. An order of Pages is on no one record, so any Page will do.
     *
     * @param ?list<Resolution> $resolutions how $author resolves each Field that conflicts, if they did
     * @return Answer|Refused
     */
    public function revert(string $author, string $page, string $id, ?array $resolutions): array
    {
        return $this->publish->write(function () use ($author, $page, $id, $resolutions): ChangeSet|array {
            $set = $this->pending($author, $id) ?? $this->fromLog($author, $page, $id);
            if (!$set instanceof ChangeSet) {
                return $set;
            }
            if ($resolutions !== null) {
                $moved = $this->sets->moved($set);
                $resolved = $set->resolved($moved, $resolutions, $this->schema->sourceLanguage());
                if ($resolved === null) {
                    $conflicts = array_map(static fn (array $change): array => ['page' => $change['page'] ?? $page, 'field' => $change['field'], 'now' => $change['now']], $moved);
                    $this->files->replace("$this->changes/pending/$set->id.json", $set->conflicted($conflicts)->toJson());

                    return ['result' => 'conflicted', 'id' => $set->id, 'conflicts' => $conflicts];
                }
                $set = $resolved;
            }
            if ($set->changes === []) {
                if (is_file("$this->changes/pending/$set->id.json") && !unlink("$this->changes/pending/$set->id.json")) {
                    throw new \RuntimeException("Could not delete pending/$set->id.json.");
                }

                return ['result' => 'nothing', 'id' => $id];
            }

            return $set->approved($author);
        });
    }

    /** Drops $author's conflicted revert of $id, under the Site lock. Nothing on the live Site changes. */
    public function cancel(string $author, string $id): bool
    {
        return $this->publish->hold(function () use ($author, $id): bool {
            $set = $this->pending($author, $id);
            if ($set === null) {
                return false;
            }
            if (!unlink("$this->changes/pending/$set->id.json")) {
                throw new \RuntimeException("Could not delete pending/$set->id.json.");
            }

            return true;
        });
    }

    /** $author's pending revert of the Change set $id: one that conflicted. */
    public function pending(string $author, string $id): ?ChangeSet
    {
        foreach ($this->sets->pending() as $set) {
            if ($set->isRevertBy($author, $id)) {
                return $set;
            }
        }

        return null;
    }

    /**
     * $author's pending reverts of Change sets on the Page $page.
     *
     * @return list<ChangeSet>
     */
    public function on(string $author, string $page): array
    {
        $reverts = [];
        foreach ($this->sets->pending() as $set) {
            if ($set->reverts() !== null && $set->isRevertBy($author, $set->reverts()) && $set->edits($page)) {
                $reverts[] = $set;
            }
        }

        return $reverts;
    }

    /** The folder whose Pages $order puts in order, null when the Page it starts with is gone. */
    private function folderOf(ChangeSet $order): ?string
    {
        $path = (new Pages($this->content, $this->files))->pathOf($order->changes[0]->page ?? '');

        return $path === null ? null : dirname($path);
    }

    /** @return ChangeSet|Refused a fresh revert of the set $id in the log, at the format the Site is at */
    private function fromLog(string $author, string $page, string $id): ChangeSet|array
    {
        $log = new ChangeLog("$this->changes/log", $this->files);
        $seq = $log->seqOf($id);
        $live = $seq === null ? null : $log->changeSet($seq);
        if ($seq === null || $live === null) {
            return ['result' => 'unknown', 'id' => $id];
        }
        // A set that created, moved or deleted the Page reverts like any other: its inverse puts the Page
        // back, with the files the set deleted along with it.
        if ($live->migratesTo() !== null || ChangeSet::isAdoption($id) || !($live->edits($page) || $live->ordersPages() || $live->describesFiles())) {
            return ['result' => 'cannot', 'id' => $id];
        }
        $folder = $live->ordersPages() ? $this->folderOf($live) : null;
        $head = $log->head();
        $steps = [];
        for ($next = $seq + 1; $next <= $head; $next++) {
            $later = $log->changeSet($next);
            if ($later?->reverts() === $id) {
                return ['result' => 'alreadyReverted', 'id' => $id, 'seq' => $next];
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
        foreach ($steps as [$step, $from, $to]) {
            $live = Migrations::shipped()->step($from, $to)->rewritten($live, $step);
            if ($live === null) {
                return ['result' => 'cannot', 'id' => $id];
            }
        }

        return ChangeSet::revertOf($live, Ids::newChangeSet(), ChangeSet::siteFormat($this->changes), $author, TestHooks::now());
    }
}
