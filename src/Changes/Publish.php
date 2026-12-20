<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\AtomicFiles;
use Leporello\Content\Page;
use Leporello\Content\Pages;
use Leporello\ContentError;
use Leporello\Json;

/**
 * Applies a pending Change set to the live Site. The panel button, accepting a Proposal, the
 * scheduler and the wake-up all go through this one function.
 *
 * @phpstan-import-type Conflict from TreeChanges
 * @phpstan-type Answer array{result: 'live'|'already', id: string, seq: int}
 *     |array{result: 'missing', id: string}
 *     |array{result: 'conflicted', id: string, conflicts: list<Conflict>}
 */
final readonly class Publish
{
    private string $changes;
    private AtomicFiles $files;
    private Pages $pages;
    private ChangeLog $log;

    /** @param string $content the Site's `content/` folder */
    public function __construct(string $content, private string $sourceLanguage)
    {
        $this->changes = "$content/.changes";
        $this->files = new AtomicFiles("$this->changes/tmp");
        $this->pages = new Pages($content, $this->files);
        foreach (['pending', 'log', 'tmp'] as $folder) {
            $path = "$this->changes/$folder";
            if (!is_dir($path) && !mkdir($path, 0777, true) && !is_dir($path)) {
                throw new \RuntimeException("Could not create $path.");
            }
        }
        $this->log = new ChangeLog("$this->changes/log", $this->files);
    }

    /** @return Answer */
    public function __invoke(string $id): array
    {
        $lock = fopen("$this->changes/lock", 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new \RuntimeException('Could not take the Site lock.');
        }
        try {
            return $this->locked($id);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return Answer */
    private function locked(string $id): array
    {
        $this->recover();

        $pending = "$this->changes/pending/$id.json";
        $json = @file_get_contents($pending);
        if ($json === false) {
            $seq = $this->log->seqOf($id);

            return $seq === null ? ['result' => 'missing', 'id' => $id] : ['result' => 'already', 'id' => $id, 'seq' => $seq];
        }
        $changeSet = ChangeSet::fromJson($json, "pending/$id.json");

        $conflicts = $this->conflicts($changeSet->changes);
        if ($conflicts !== []) {
            $this->files->replace($pending, $changeSet->conflicted($conflicts)->toJson());

            return ['result' => 'conflicted', 'id' => $id, 'conflicts' => $conflicts];
        }

        $seq = $this->log->head() + 1;
        if (!$this->log->commit($seq, $changeSet->toLogEntry($seq, gmdate('Y-m-d\TH:i:s\Z')))) {
            throw new \RuntimeException("The log already has seq $seq, though the Site lock is held.");
        }
        $this->apply($changeSet->changes);
        unlink($pending);

        return ['result' => 'live', 'id' => $id, 'seq' => $seq];
    }

    /** Step 2: a head entry whose pending file still exists went live but did not finish, so finish it. */
    private function recover(): void
    {
        $head = $this->log->head();
        if ($head === 0) {
            return;
        }
        $entry = $this->log->entry($head);
        $pending = is_string($entry->id ?? null) ? "$this->changes/pending/$entry->id.json" : throw new ContentError("The log entry seq $head has no id.");
        if (!is_file($pending)) {
            return;
        }
        if (!is_array($entry->changes ?? null)) {
            throw new ContentError("The log entry seq $head has no changes.");
        }
        $changes = [];
        foreach (array_values($entry->changes) as $i => $change) {
            $changes[] = FieldChange::fromJson($change, "log seq $head changes[$i]");
        }
        $this->apply($changes);
        unlink($pending);
    }

    /**
     * Every `before` against the live Site, then the Pages the Change set creates, moves and deletes.
     *
     * @param list<FieldChange> $changes
     * @return list<Conflict>
     */
    private function conflicts(array $changes): array
    {
        $tree = TreeChanges::of($changes);
        $conflicts = [];
        foreach ($changes as $change) {
            if ($change->field === '$page') {
                $now = $this->pages->value($change->page);
            } elseif ($change->field === '$path') {
                $now = $this->pages->pathOf($change->page);
            } else {
                if ($tree->createsOrDeletes($change->page)) {
                    throw new ContentError("{$change->page} {$change->field}: a Change set that creates or deletes a Page changes no Field of it.");
                }
                $page = $this->pages->find($change->page);
                if ($page === null) {
                    $conflicts[] = ['page' => $change->page, 'field' => $change->field, 'now' => null, 'reason' => 'noPage'];
                    continue;
                }
                $now = $this->fieldValue($page, $change);
            }
            if (!Json::equal($now, $change->before)) {
                $conflicts[] = ['page' => $change->page, 'field' => $change->field, 'now' => $now];
            }
        }

        return $conflicts === [] ? $tree->conflicts($this->pages) : $conflicts;
    }

    /**
     * Pages are created, moved and deleted first, then Fields change. Each step is idempotent: a Field equal to
     * `after` is done, and any other gets `after`.
     *
     * @param list<FieldChange> $changes
     */
    private function apply(array $changes): void
    {
        TreeChanges::of($changes)->apply($this->pages);

        $byPage = [];
        foreach ($changes as $change) {
            if ($change->field !== '$page' && $change->field !== '$path') {
                $byPage[$change->page][] = $change;
            }
        }
        foreach ($byPage as $id => $fieldChanges) {
            $page = $before = $this->pages->get($id);
            foreach ($fieldChanges as $change) {
                if (!Json::equal($page->field($change->field), $change->after)) {
                    $page = $page->withField($change->field, $change->after);
                }
            }
            if ($page !== $before) {
                $this->pages->write($page);
            }
        }
    }

    private function fieldValue(Page $page, FieldChange $change): mixed
    {
        if ($change->lang !== null && $change->lang !== $this->sourceLanguage) {
            throw new ContentError("{$change->page} {$change->field}: publishing Translations ({$change->lang}) is not built yet.");
        }
        if (str_contains($change->field, '/') || str_starts_with($change->field, '$')) {
            throw new ContentError("{$change->page} {$change->field}: only top-level Field paths, \$page and \$path publish yet.");
        }

        return $page->field($change->field);
    }
}
