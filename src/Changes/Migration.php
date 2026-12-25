<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\AtomicFiles;
use Leporello\Content\Ids;
use Leporello\Content\Page;
use Leporello\Content\Pages;
use Leporello\ContentError;
use Leporello\Json;
use Leporello\TestHooks;

/**
 * One content format step in one direction. Its Change set replaces each Page at `from` whole: a
 * `$page` change whose `before` and `after` are both Pages. So a Field it renames leaves no key
 * behind, and the Page reads exactly as the migration wrote it.
 */
final readonly class Migration
{
    /**
     * In `content/.changes/`: the pending Change sets a step down took out of `pending/`, whole and as they
     * were, because the older format has no place for something they change. The step up puts them back.
     * One whose time came meanwhile then waits for a person, so nothing goes live late by surprise.
     */
    public const string SET_ASIDE = 'set-aside';

    public function __construct(
        public string $name,
        public int $from,
        public int $to,
        private \Closure $page,
        private \Closure $path,
    ) {}

    /**
     * The step's Change set, derived from the Pages as they are now. It also rewrites every pending
     * Change set once in memory, so a migration that throws does so before anything is written.
     *
     * On the way up it hands each Page as it was before a rollback took it down this step, so the step can
     * put back what the older format had no place for.
     *
     * @param string $changes the Site's `content/.changes` folder
     * @throws ContentError when the migration throws or makes something that is not a Page
     */
    public function plan(Pages $pages, ChangeLog $log, string $changes, string $id, string $now): ChangeSet
    {
        $replaced = [];
        $was = $this->isDown() ? [] : $this->beforeRollback($log);
        foreach (array_keys($pages->paths()) as $page) {
            [, $before] = $pages->value(new FieldChange($page, '$page', null, null, null), '');
            if ($before instanceof \stdClass && ($before->format ?? null) === $this->from) {
                $replaced[] = new FieldChange($page, '$page', null, $before, $this->migrated($before, $was[$page] ?? null));
            }
        }
        $plan = ChangeSet::migration($id, $this->name, $this->from, $this->to, $now, $replaced);
        foreach ($this->pending($changes) as $set) {
            $this->rewritten($set, $plan);
        }

        return $plan;
    }

    private function isDown(): bool
    {
        return $this->to < $this->from;
    }

    /**
     * Each Page as the log's newest step back from `to` to `from` found it, without those moved to
     * another folder since, where the place they had says nothing.
     *
     * @return array<string, mixed> by Page ID
     */
    private function beforeRollback(ChangeLog $log): array
    {
        $moved = [];
        $oldest = max(1, $log->oldest());
        for ($seq = $log->head(); $seq >= $oldest; $seq--) {
            $set = $log->changeSet($seq);
            if ($set?->format === $this->to && $set->migratesTo() === $this->from) {
                return array_diff_key(array_column($set->changes, 'before', 'page'), $moved);
            }
            foreach ($set->changes ?? [] as $change) {
                if ($change->field === '$path' && !(is_string($change->before) && is_string($change->after) && dirname($change->before) === dirname($change->after))) {
                    $moved[$change->page] = true;
                }
            }
        }

        return [];
    }

    /**
     * Applies the step once it is live, and finishes with the Site's format, so the format moves on
     * only after every Page and pending Change set has. Safe to repeat. A Page someone edited by hand
     * between a crash and its recovery migrates as it is now, or stays when it is at the new format
     * already, and `check` and `adopt` find the edit as drift. The cached HTML stays until
     * the cache catches up with the log: a format step changes how Content is stored, not what a
     * visitor sees.
     */
    public function finish(ChangeSet $live, Pages $pages, AtomicFiles $files, string $changes): void
    {
        foreach ($live->changes as $change) {
            if ($pages->pathOf($change->page) === null) {
                continue;
            }
            $now = $pages->decoded($change->page);
            if ($now instanceof \stdClass && ($now->format ?? null) === $this->from) {
                $after = Json::equal($now, $change->before) ? $change->after : $this->migrated($now, $change->after);
                $pages->write(Page::fromDecoded($after, "$live->id $change->page"));
            }
        }
        $aside = "$changes/" . self::SET_ASIDE;
        foreach ($this->pending($changes) as $file => $set) {
            $rewritten = $this->rewritten($set, $live);
            if ($this->isDown() && (count($rewritten->changes ?? []) < count($set->changes) || $this->dropsKeys($set))) {
                // Whole, since a set goes live as one unit or not at all.
                if ((!is_dir($aside) && !mkdir($aside) && !is_dir($aside)) || !rename($file, "$aside/" . basename($file))) {
                    throw new \RuntimeException("Could not move $file to $aside.");
                }
                TestHooks::crashPoint('setAside');
            } elseif ($rewritten !== null) {
                $files->replace($file, $rewritten->toJson());
            } elseif (!unlink($file)) {
                throw new \RuntimeException("Could not delete $file, which holds nothing at format $this->to.");
            }
        }
        foreach ($this->isDown() ? [] : self::sets($aside) as $file => $set) {
            if ($set->format !== $this->to) {
                continue;
            }
            $isLate = $set->status === 'approved' && (Schedule::instant((string) $set->publishAt()) ?? PHP_INT_MAX) <= TestHooks::time();
            // A conflicted set never goes live before a person approves it again.
            $files->replace("$changes/pending/$set->id.json", ($isLate ? $set->conflicted([]) : $set)->toJson());
            if (!unlink($file)) {
                throw new \RuntimeException("Could not delete $file, which is pending again.");
            }
        }
        $files->replace("$changes/format.json", Json::encode(['format' => $this->to]));
        TestHooks::crashPoint('formatWritten');
    }

    /**
     * The Fields at `from` that this step gives the path $path, of a Page as it was before the step.
     * More than one when the step merged them, and $path itself when the step leaves that path alone,
     * such as for a Section that was removed before it.
     *
     * @return list<string>
     */
    public function fieldsBecoming(string $path, \stdClass $before): array
    {
        $paths = [$path];
        foreach ($before->fields instanceof \stdClass ? get_object_vars($before->fields) : [] as $name => $value) {
            $paths[] = (string) $name;
            foreach (is_array($value) ? $value : [] as $section) {
                if ($section instanceof \stdClass && Ids::is('se', $section->id ?? null) && ($section->fields ?? null) instanceof \stdClass) {
                    array_push($paths, ...array_map(static fn (int|string $field): string => "$name/$section->id/$field", array_keys(get_object_vars($section->fields))));
                }
            }
        }

        return array_values(array_filter(array_unique($paths), fn (string $old): bool => $this->rewrittenPath($old, $before) === $path));
    }

    /**
     * The pending Change sets still at `from`.
     *
     * @return array<string, ChangeSet> by file
     */
    private function pending(string $changes): array
    {
        return array_filter(self::sets("$changes/pending"), fn (ChangeSet $set): bool => $set->format === $this->from);
    }

    /**
     * The Change sets in $folder. A file that does not read as one is left as it is.
     *
     * @return array<string, ChangeSet> by file
     */
    public static function sets(string $folder): array
    {
        $sets = [];
        foreach (glob("$folder/*.json") ?: [] as $file) {
            if (str_starts_with(basename($file), 'mg_')) {
                continue;
            }
            try {
                // The source language only tells two changes to one value apart, which a rewrite never needs.
                $sets[$file] = ChangeSet::fromJson((string) file_get_contents($file), basename($folder) . '/' . basename($file), '');
            } catch (ContentError) {
                continue;
            }
        }

        return $sets;
    }

    /**
     * A Change set at the new format: each Field path rewritten, and each whole Page it creates or
     * deletes migrated too. Null when it held only changes the format has no place for. A change to a media file stays as it is, since a content format step
     * migrates Pages and a media file's Fields are the library's own. An editing set's `rev` moves on,
     * so a panel tab holding the old paths is told its set changed.
     *
     * @param ChangeSet $step this step as it went live, which holds each Page as it was before
     */
    public function rewritten(ChangeSet $set, ChangeSet $step): ?ChangeSet
    {
        $before = [];
        foreach ($step->changes as $change) {
            $before[$change->page] = $change->before;
        }
        $changes = [];
        foreach ($set->changes as $change) {
            if ($change->field === '$page') {
                $changes[] = new FieldChange($change->page, '$page', null, $this->migratedOrNull($change->before), $this->migratedOrNull($change->after));
                continue;
            }
            $path = MediaChanges::addresses($change) || $change->field === '$path' ? $change->field : $this->rewrittenPath($change->field, $before[$change->page] ?? null, $change->page);
            if ($path !== null) {
                $changes[] = new FieldChange($change->page, $path, $change->lang, $change->before, $change->after);
            }
        }

        return $changes === [] && $set->changes !== [] ? null : $set->migrated($this->to, $changes);
    }

    /**
     * @param ?string $id the Page a pending change is on, which may have no file yet
     * @return ?string null when the new format has no place for $field
     */
    private function rewrittenPath(string $field, mixed $page, ?string $id = null): ?string
    {
        $path = $this->call($this->path, $field, $field, $page, $id);

        return $path === null || is_string($path) ? $path : throw new ContentError("The migration $this->name turned the path $field into something that is not a path.");
    }

    /** Whether a Page that $set creates or deletes has a key of its own, such as its place in the order, that the new format has none for. */
    private function dropsKeys(ChangeSet $set): bool
    {
        foreach ($set->changes as $change) {
            foreach ($change->field === '$page' ? [$change->before, $change->after] : [] as $page) {
                if ($page instanceof \stdClass && array_diff_key(get_object_vars($page), get_object_vars($this->migrated($page))) !== []) {
                    return true;
                }
            }
        }

        return false;
    }

    private function migratedOrNull(mixed $page): mixed
    {
        return $page instanceof \stdClass ? $this->migrated($page) : $page;
    }

    /**
     * The Page at the new format, in page.json's key order.
     *
     * @param mixed $was the Page as it was at that format before a rollback, if it was
     */
    private function migrated(\stdClass $before, mixed $was = null): \stdClass
    {
        $id = is_string($before->id ?? null) ? $before->id : '?';
        $after = $this->call($this->page, $id, Json::decode(Json::encode($before)), $was instanceof \stdClass ? $was : null);
        if (!$after instanceof \stdClass) {
            throw new ContentError("The migration $this->name turned $id into something that is not a Page.");
        }
        $after->format = $this->to;
        $page = Page::fromDecoded($after, "The migration $this->name's $id");
        if ($page->id !== $id) {
            throw new ContentError("The migration $this->name turned $id into $page->id.");
        }
        $normalized = Json::decode($page->toJson());

        return $normalized instanceof \stdClass ? $normalized : throw new \LogicException('A Page encodes as an object.');
    }

    /** Runs the migration's own code, so whatever it throws names the step and what it worked on. */
    private function call(\Closure $code, string $on, mixed ...$arguments): mixed
    {
        try {
            return $code(...$arguments);
        } catch (\Throwable $e) {
            throw new ContentError("The migration $this->name failed on $on: {$e->getMessage()}");
        }
    }
}
