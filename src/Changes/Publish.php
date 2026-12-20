<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\AtomicFiles;
use Leporello\Content\Pages;
use Leporello\ContentError;
use Leporello\Json;
use Leporello\Schema\Site;

/**
 * Applies a pending Change set to the live Site. The panel button, accepting a Proposal, the
 * scheduler and the wake-up all go through this one function.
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
    public function __construct(string $content, private Site $schema)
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
            $now = $this->currentValue($change);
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
        if (!$this->log->commit($seq, $changeSet->toLogEntry($seq, gmdate('Y-m-d\TH:i:s\Z')))) {
            throw new \RuntimeException("The log already has seq $seq, though the Site lock is held.");
        }
        $this->apply($changeSet);
        unlink($pending);

        return ['result' => 'live', 'id' => $id, 'seq' => $seq];
    }

    /** Idempotent per Field: a value equal to `after` is done, and any other gets `after`. */
    private function apply(ChangeSet $changeSet): void
    {
        $byPage = [];
        foreach ($changeSet->changes as $change) {
            $byPage[$change->page][] = $change;
        }
        foreach ($byPage as $id => $changes) {
            $page = $before = $this->pages->get($id);
            foreach ($changes as $change) {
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

    private function currentValue(FieldChange $change): mixed
    {
        if ($change->lang !== null && $change->lang !== $this->schema->sourceLanguage()) {
            throw new ContentError("{$change->page} {$change->field}: publishing Translations ({$change->lang}) is not built yet.");
        }
        if (str_contains($change->field, '/') || str_starts_with($change->field, '$')) {
            throw new ContentError("{$change->page} {$change->field}: only top-level Field paths publish yet.");
        }

        return $this->pages->get($change->page)->field($change->field);
    }
}
