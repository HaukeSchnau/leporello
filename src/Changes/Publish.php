<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\AtomicFiles;
use Leporello\Content\FieldPath;
use Leporello\Content\Page;
use Leporello\Content\Pages;
use Leporello\ContentError;
use Leporello\Json;
use Leporello\Schema\Sections;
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
        return SiteLock::hold($this->changes, fn () => $this->locked($id));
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

        // An invalid set is left as it is, so its author can fix it and publish again.
        $problems = $this->pathProblems($changeSet);
        if ($problems !== []) {
            return ['result' => 'invalid', 'id' => $id, 'problems' => $problems];
        }
        $conflicts = [];
        foreach ($changeSet->changes as $change) {
            [$there, $now] = $this->pages->value($change, $this->schema->sourceLanguage());
            if (!$there || !Json::equal($now, $change->before)) {
                $conflicts[] = ['page' => $change->page, 'field' => $change->field, 'now' => $now];
            }
        }
        if ($conflicts !== []) {
            $this->files->replace($pending, $changeSet->conflicted($conflicts)->toJson());

            return ['result' => 'conflicted', 'id' => $id, 'conflicts' => $conflicts];
        }
        $problems = $this->valueProblems($changeSet);
        if ($problems !== []) {
            return ['result' => 'invalid', 'id' => $id, 'problems' => $problems];
        }

        $seq = $this->log->head() + 1;
        if (!$this->log->commit($seq, $changeSet->toLogEntry($seq, gmdate('Y-m-d\TH:i:s\Z')))) {
            throw new \RuntimeException("The log already has seq $seq, though the Site lock is held.");
        }
        $this->apply($changeSet);
        unlink($pending);

        return ['result' => 'live', 'id' => $id, 'seq' => $seq];
    }

    /** Idempotent per Field path: a value equal to `after` is done, and any other gets `after`. */
    private function apply(ChangeSet $changeSet): void
    {
        foreach ($this->byPage($changeSet) as $id => $changes) {
            $before = $this->pages->get($id);
            [$page] = self::applied($before, $changes);
            if ($page !== $before) {
                $this->pages->write($page);
            }
        }
    }

    /**
     * A Page with changes applied in memory, and the problem of each change that cannot apply.
     *
     * @param list<array{FieldPath, FieldChange}> $changes in apply order
     * @return array{Page, list<array{page: string, field: string, message: string}>}
     */
    private static function applied(Page $page, array $changes): array
    {
        $problems = [];
        foreach ($changes as [$path, $change]) {
            $value = $page->field($path->field);
            if (Json::equal($path->read($value), [true, $change->after])) {
                continue;
            }
            try {
                $page = $page->withField($path->field, $path->write($value, $change->after));
            } catch (ContentError $e) {
                $problems[] = ['page' => $change->page, 'field' => $change->field, 'message' => $e->getMessage()];
            }
        }

        return [$page, $problems];
    }

    /** @return array<string, list<array{FieldPath, FieldChange}>> the changes of each Page, in apply order */
    private function byPage(ChangeSet $changeSet): array
    {
        $byPage = [];
        foreach (ChangeSet::inApplyOrder($changeSet->changes) as $change) {
            $byPage[$change[1]->page][] = $change;
        }

        return $byPage;
    }

    /**
     * Each change addresses a path its Page's Template has: a Field, or a place inside a sections Field.
     *
     * @return list<array{page: string, field: string, message: string}>
     */
    private function pathProblems(ChangeSet $changeSet): array
    {
        $problems = [];
        foreach ($changeSet->changes as $change) {
            $name = $this->pages->get($change->page)->template;
            $template = $this->schema->template($name);
            try {
                $path = FieldPath::parse($change->field);
                $field = $template?->field($path->field);
                $message = match (true) {
                    $template === null => "the Page uses the Template $name, which the Schema does not declare",
                    $field === null => "$path->field is not a Field of the Template $name",
                    $path->isInsideSections() && !$field instanceof Sections => "$path->field is not a sections Field",
                    default => null,
                };
            } catch (ContentError $e) {
                $message = $e->getMessage();
            }
            if ($message !== null) {
                $problems[] = ['page' => $change->page, 'field' => $change->field, 'message' => $message];
            }
        }

        return $problems;
    }

    /**
     * What is wrong with the Pages once the changes apply. A problem counts when it sits at or inside
     * a path the set changes, or when the set brings it into a Field it touches; a problem the Page
     * already had elsewhere is not this set's to fix.
     *
     * @return list<array{page: string, field: string, message: string}>
     */
    private function valueProblems(ChangeSet $changeSet): array
    {
        $problems = [];
        foreach ($this->byPage($changeSet) as $id => $changes) {
            $before = $this->pages->get($id);
            [$after, $cannot] = self::applied($before, $changes);
            array_push($problems, ...$cannot);
            $template = $this->schema->template($before->template) ?? throw new \LogicException('pathProblems() checks the Template.');
            foreach (array_unique(array_map(static fn (array $change) => $change[0]->field, $changes)) as $field) {
                $had = $template->problems($field, $before->field($field), $this->schema);
                foreach ($template->problems($field, $after->field($field), $this->schema) as $problem) {
                    $changed = array_filter($changes, static fn (array $change) => $change[0]->contains($problem['field']));
                    if ($changed !== [] || !in_array($problem, $had, true)) {
                        $problems[] = ['page' => $id] + $problem;
                    }
                }
            }
        }

        return $problems;
    }
}
