<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\AtomicFiles;
use Leporello\Content\Pages;
use Leporello\ContentError;
use Leporello\Json;
use Leporello\TestHooks;

/**
 * Applies a pending Change set to the live Site. The panel button, accepting a Proposal, the
 * scheduler and the wake-up all go through this one function.
 *
 * It is a journal: the exclusive create of the seq file makes a Change set live, and deleting its
 * pending file marks it finished. A Publish that dies in between leaves the head half-applied,
 * and the next lock holder finishes it before anything else.
 *
 * @phpstan-type Answer array{result: 'live'|'already', id: string, seq: int}
 *     |array{result: 'missing', id: string}
 *     |array{result: 'conflicted', id: string, conflicts: list<array{page: string, field: string, now: mixed}>}
 */
final readonly class Publish
{
    private string $changes;
    private AtomicFiles $files;
    private Pages $pages;
    private ChangeLog $log;

    /** @param string $content the Site's `content/` folder */
    public function __construct(string $content, private string $sourceLanguage, private SiteLock $lock)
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
        return $this->lock->hold(function () use ($id): array {
            $this->files->deleteOldTemps();
            $this->recover();

            return $this->locked($id);
        });
    }

    /** Step 2: finish the head if its pending file still exists. Recovery only ever rolls forward. */
    private function recover(): void
    {
        $head = $this->log->head();
        if ($head === 0) {
            return;
        }
        $entry = $this->log->entry($head);
        if ($entry === null) {
            $this->log->dropUnreadableHead($head);
        } elseif (is_file("$this->changes/pending/$entry->id.json")) {
            $this->finish($entry->id, $entry->changes);
        }
    }

    /** @return Answer */
    private function locked(string $id): array
    {
        $pending = "$this->changes/pending/$id.json";
        $json = @file_get_contents($pending);
        if ($json === false) {
            $seq = $this->log->seqOf($id);

            return $seq === null ? ['result' => 'missing', 'id' => $id] : ['result' => 'already', 'id' => $id, 'seq' => $seq];
        }
        $changeSet = ChangeSet::fromJson($json, "pending/$id.json");

        $conflicts = [];
        foreach ($changeSet->changes as $change) {
            $now = $this->currentValue($change);
            if (!Json::equal($now, $change->before)) {
                $conflicts[] = ['page' => $change->page, 'field' => $change->field, 'now' => $now];
            }
        }
        if ($conflicts !== []) {
            $this->files->replace($pending, $changeSet->conflicted($conflicts)->toJson());

            return ['result' => 'conflicted', 'id' => $id, 'conflicts' => $conflicts];
        }

        $seq = $this->log->head() + 1;
        if (!$this->log->commit($seq, $changeSet->toLogEntry($seq, TestHooks::now()))) {
            throw new \RuntimeException("The log already has seq $seq, though the Site lock is held.");
        }
        $this->finish($id, $changeSet->changes);

        return ['result' => 'live', 'id' => $id, 'seq' => $seq];
    }

    /**
     * Steps 7 and 9 for a Change set that is live. Safe to repeat. Step 8, writing the scheduled
     * revert, is not built yet.
     *
     * @param list<FieldChange> $changes
     */
    private function finish(string $id, array $changes): void
    {
        $this->apply($changes);
        TestHooks::crashPoint('applied');
        if (!unlink("$this->changes/pending/$id.json")) {
            throw new \RuntimeException("Could not delete pending/$id.json.");
        }
        TestHooks::crashPoint('finished');
    }

    /**
     * Idempotent per Field: a value equal to `after` is done, and any other gets `after`.
     *
     * @param list<FieldChange> $changes
     */
    private function apply(array $changes): void
    {
        $byPage = [];
        foreach ($changes as $change) {
            $byPage[$change->page][] = $change;
        }
        foreach ($byPage as $id => $pageChanges) {
            $page = $before = $this->pages->get($id);
            foreach ($pageChanges as $change) {
                if (!Json::equal($page->field($change->field), $change->after)) {
                    $page = $page->withField($change->field, $change->after);
                }
            }
            if ($page !== $before) {
                $this->pages->write($page);
            }
        }
    }

    private function currentValue(FieldChange $change): mixed
    {
        if ($change->lang !== null && $change->lang !== $this->sourceLanguage) {
            throw new ContentError("{$change->page} {$change->field}: publishing Translations ({$change->lang}) is not built yet.");
        }
        if (str_contains($change->field, '/') || str_starts_with($change->field, '$')) {
            throw new ContentError("{$change->page} {$change->field}: only top-level Field paths publish yet.");
        }

        return $this->pages->get($change->page)->field($change->field);
    }
}
