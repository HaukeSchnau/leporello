<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\AtomicFiles;
use Leporello\Content\Page;
use Leporello\Content\Pages;
use Leporello\ContentError;
use Leporello\Json;
use Leporello\Schema\Site;
use Leporello\TestHooks;

/**
 * Applies a pending Change set to the live Site. The panel button, accepting a Proposal, the
 * scheduler and the wake-up all go through this one function.
 *
 * It is a journal: the exclusive create of the seq file makes a Change set live, and deleting its
 * pending file marks it finished. A Publish that dies in between leaves the head half-applied,
 * and the next lock holder finishes it before anything else.
 *
 * @phpstan-import-type Conflict from TreeChanges
 * @phpstan-type Answer array{result: 'live'|'already', id: string, seq: int}
 *     |array{result: 'missing', id: string}
 *     |array{result: 'conflicted', id: string, conflicts: list<Conflict>}
 *     |array{result: 'invalid', id: string, problems: list<array{page: string, field: string, message: string}>}
 */
final readonly class Publish
{
    private string $changes;
    private AtomicFiles $files;
    private Pages $pages;
    private ChangeLog $log;

    /** @param string $content the Site's `content/` folder */
    public function __construct(string $content, private Site $schema, private SiteLock $lock)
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
        return $this->hold(fn (): array => $this->locked($id));
    }

    /**
     * Runs $work under the Site lock, once the head is finished and old temp files are gone. Every
     * writer of `page.json`, the log or an existing pending file goes through here.
     *
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    public function hold(\Closure $work): mixed
    {
        return $this->lock->hold(function () use ($work): mixed {
            $this->files->deleteOldTemps();
            $this->recover();

            return $work();
        });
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

        $tree = TreeChanges::of($changeSet->changes);
        $problems = $this->problems($changeSet->changes, $tree);
        // An invalid set is left as it is, so its author can fix it and publish again.
        if ($problems !== []) {
            return ['result' => 'invalid', 'id' => $id, 'problems' => $problems];
        }
        $conflicts = $this->conflicts($changeSet->changes, $tree);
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

            return;
        }
        [, $id, $changes] = $entry;
        if (is_file("$this->changes/pending/$id.json")) {
            $this->finish($id, $changes);
        }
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
     * Every `before` against the live Site, then the Pages the Change set creates, moves and deletes.
     *
     * @param list<FieldChange> $changes
     * @return list<Conflict>
     */
    private function conflicts(array $changes, TreeChanges $tree): array
    {
        $conflicts = [];
        foreach ($changes as $change) {
            if ($change->field !== '$page' && $change->field !== '$path') {
                if ($this->pages->pathOf($change->page) === null) {
                    $conflicts[] = ['page' => $change->page, 'field' => $change->field, 'now' => null, 'reason' => 'noPage'];
                    continue;
                }
            }
            $now = $this->pages->value($change, $this->schema->sourceLanguage());
            if (!Json::equal($now, $change->before)) {
                $conflicts[] = ['page' => $change->page, 'field' => $change->field, 'now' => $now];
            }
        }

        return $conflicts === [] ? $tree->conflicts($this->pages) : $conflicts;
    }

    /**
     * What is wrong with the values the changes set: each Field against its Template, and every Field of a
     * Page that a `$page` change creates.
     *
     * @param list<FieldChange> $changes
     * @return list<array{page: string, field: string, message: string}>
     */
    private function problems(array $changes, TreeChanges $tree): array
    {
        $problems = [];
        foreach ($changes as $change) {
            if ($change->field === '$path' || ($change->field === '$page' && $change->after === null)) {
                continue;
            }
            if ($change->field !== '$page' && $tree->createsOrDeletes($change->page)) {
                throw new ContentError("{$change->page} {$change->field}: a Change set that creates or deletes a Page changes no Field of it.");
            }
            $page = match (true) {
                $change->field === '$page' => Page::fromDecoded($change->after, "$change->page \$page"),
                $this->pages->pathOf($change->page) === null => null,
                default => $this->pages->get($change->page),
            };
            if ($page === null) {
                // A Field change on a missing Page is a conflict, not a problem.
                continue;
            }
            $template = $this->schema->template($page->template);
            $found = match (true) {
                $template === null => [['field' => $change->field, 'message' => "the Page uses the Template $page->template, which the Schema does not declare"]],
                $change->field === '$page' => $template->pageProblems($page->fields()),
                default => array_map(static fn (string $message) => ['field' => $change->field, 'message' => $message], $template->problems($change->field, $change->after)),
            };
            foreach ($found as $problem) {
                $problems[] = ['page' => $change->page] + $problem;
            }
        }

        return $problems;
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
