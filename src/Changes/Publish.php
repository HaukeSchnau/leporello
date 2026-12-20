<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\AtomicFiles;
use Leporello\Content\Pages;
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
 * @phpstan-type Answer array{result: 'live'|'already', id: string, seq: int}
 *     |array{result: 'missing', id: string}
 *     |array{result: 'conflicted', id: string, conflicts: list<array{page: string, field: string, now: mixed}>}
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

        $problems = [];
        $conflicts = [];
        foreach ($changeSet->changes as $change) {
            $now = $this->pages->value($change, $this->schema->sourceLanguage());
            foreach ($this->problems($change) as $message) {
                $problems[] = ['page' => $change->page, 'field' => $change->field, 'message' => $message];
            }
            if (!Json::equal($now, $change->before)) {
                $conflicts[] = ['page' => $change->page, 'field' => $change->field, 'now' => $now];
            }
        }
        // An invalid set is left as it is, so its author can fix it and publish again.
        if ($problems !== []) {
            return ['result' => 'invalid', 'id' => $id, 'problems' => $problems];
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

    /** @return list<string> what is wrong with the value the change sets */
    private function problems(FieldChange $change): array
    {
        $template = $this->pages->get($change->page)->template;

        return $this->schema->template($template)?->problems($change->field, $change->after)
            ?? ["the Page uses the Template $template, which the Schema does not declare"];
    }
}
