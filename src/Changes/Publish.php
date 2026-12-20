<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\AtomicFiles;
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
        return SiteLock::hold($this->changes, fn () => $this->locked($id));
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
        [, $id, $changes] = $this->log->entry($head);
        $pending = "$this->changes/pending/$id.json";
        if (!is_file($pending)) {
            return;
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
            if ($change->field !== '$page' && $change->field !== '$path') {
                if ($tree->createsOrDeletes($change->page)) {
                    throw new ContentError("{$change->page} {$change->field}: a Change set that creates or deletes a Page changes no Field of it.");
                }
                if ($this->pages->pathOf($change->page) === null) {
                    $conflicts[] = ['page' => $change->page, 'field' => $change->field, 'now' => null, 'reason' => 'noPage'];
                    continue;
                }
            }
            $now = $this->pages->value($change, $this->sourceLanguage);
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
}
