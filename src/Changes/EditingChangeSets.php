<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\AtomicFiles;
use Leporello\Content\Ids;
use Leporello\Content\Pages;
use Leporello\ContentError;
use Leporello\Json;
use Leporello\Schema\Site;
use Leporello\TestHooks;

/**
 * Each editor's one editing Change set per Page, which the panel autosaves. It lives in `pending/`
 * like any other Change set, and Publish takes it live.
 *
 * An autosave sends every Field change the editor holds for the Page, each with its value after.
 * The server stamps `before` from the live Page the first time a Field enters the set and keeps it
 * from then on, so a colleague's later Publish shows up as a conflict instead of being overwritten.
 * A Field whose value returns to its `before` drops out, and a set with no changes left is deleted.
 *
 * Every autosave carries the `rev` it builds on: 0 when it starts a set, and the set's `rev` after
 * that. Any other is stale, so a second tab never overwrites what the first saved since.
 *
 * @phpstan-type Edit array{field: string, lang: ?string, after: mixed}
 * @phpstan-type Problem array{field?: string, lang?: string, message: string}
 * @phpstan-type Saved array{result: 'saved', changeSet: ?ChangeSet}
 *     |array{result: 'stale', changeSet: ?ChangeSet}
 *     |array{result: 'invalid', problems: list<Problem>}
 */
final readonly class EditingChangeSets
{
    private string $changes;
    private AtomicFiles $files;

    /** @param string $content the Site's `content/` folder */
    public function __construct(private string $content, private Site $schema, private Publish $publish)
    {
        $this->changes = "$content/.changes";
        $this->files = new AtomicFiles("$this->changes/tmp");
    }

    /** $author's editing Change set for the Page $page, if there is one. */
    public function of(string $author, string $page): ?ChangeSet
    {
        foreach (glob("$this->changes/pending/cs_*.json") ?: [] as $file) {
            $json = @file_get_contents($file);
            // Gone since the listing: published or emptied.
            if ($json === false) {
                continue;
            }
            $set = ChangeSet::fromJson($json, 'pending/' . basename($file), $this->schema->sourceLanguage());
            if ($set->isEditingOf($author, $page)) {
                return $set;
            }
        }

        return null;
    }

    /**
     * Replaces the changes of $author's editing Change set for $page with $edits, under the Site lock.
     *
     * @param int $rev the `rev` the autosave builds on, 0 for none
     * @param list<Edit> $edits every Field change the editor holds for the Page
     * @return Saved
     */
    public function save(string $author, string $page, int $rev, array $edits): array
    {
        return $this->publish->hold(function () use ($author, $page, $rev, $edits): array {
            $set = $this->of($author, $page);
            if (($set->rev ?? 0) !== $rev) {
                return ['result' => 'stale', 'changeSet' => $set];
            }
            [$changes, $problems] = $this->stamped($page, $set, $edits);
            foreach ($problems === [] ? $this->publish->problemsOf($changes) : [] as $problem) {
                unset($problem['page']);
                $problems[] = $problem;
            }
            if ($problems !== []) {
                return ['result' => 'invalid', 'problems' => $problems];
            }

            if ($changes === []) {
                if ($set !== null && !unlink("$this->changes/pending/$set->id.json")) {
                    throw new \RuntimeException("Could not delete pending/$set->id.json.");
                }

                return ['result' => 'saved', 'changeSet' => null];
            }
            $next = $set?->edited($changes) ?? ChangeSet::editing(
                Ids::newChangeSet(),
                ChangeSet::siteFormat($this->changes),
                $author,
                TestHooks::now(),
                $this->log()->head(),
                $changes,
            );
            $this->files->replace("$this->changes/pending/$next->id.json", $next->toJson());

            return ['result' => 'saved', 'changeSet' => $next];
        });
    }

    /**
     * The Field changes of $set whose live value is no longer their `before`: the ones a Publish
     * would find conflicted, because the live Site moved under the set or someone edited it by hand.
     *
     * @return list<array{field: string, lang?: string, now: mixed}>
     */
    public function moved(ChangeSet $set): array
    {
        $pages = $this->pages();
        $moved = [];
        foreach ($set->changes as $change) {
            try {
                [$there, $now] = $pages->value($change, $this->schema->sourceLanguage());
            } catch (ContentError) {
                [$there, $now] = [false, null];
            }
            if (!$there || !Json::equal($now, $change->before)) {
                $moved[] = ['field' => $change->field] + ($change->lang === null ? [] : ['lang' => $change->lang]) + ['now' => $now];
            }
        }

        return $moved;
    }

    /** The newest seq in the Change log. */
    public function head(): int
    {
        return $this->log()->head();
    }

    /**
     * $edits as Field changes: a Field the set already holds keeps its `before`, and a new one takes
     * the live value. A change whose value is its `before` is no change.
     *
     * @param list<Edit> $edits
     * @return array{list<FieldChange>, list<Problem>}
     */
    private function stamped(string $page, ?ChangeSet $set, array $edits): array
    {
        $source = $this->schema->sourceLanguage();
        $held = [];
        foreach ($set->changes ?? [] as $change) {
            $held[self::key($change->field, $change->lang, $source)] = $change;
        }
        $pages = $this->pages();
        [$changes, $problems, $seen] = [[], [], []];
        foreach ($edits as ['field' => $field, 'lang' => $lang, 'after' => $after]) {
            $at = ['field' => $field] + ($lang === null ? [] : ['lang' => $lang]);
            $key = self::key($field, $lang, $source);
            if (isset($seen[$key])) {
                $problems[] = $at + ['message' => 'is changed twice; a Change set holds one change per Field'];
                continue;
            }
            $seen[$key] = true;
            if (str_starts_with($field, '$')) {
                $problems[] = $at + ['message' => 'is not a Field path; Pages are created, moved and deleted elsewhere'];
                continue;
            }
            $before = $held[$key]->before ?? null;
            if (!isset($held[$key])) {
                try {
                    [$there, $before] = $pages->value(new FieldChange($page, $field, $lang, null, $after), $source);
                } catch (ContentError $e) {
                    $problems[] = $at + ['message' => $e->getMessage()];
                    continue;
                }
                if (!$there) {
                    $problems[] = $at + ['message' => 'is not on the Page'];
                    continue;
                }
            }
            if (!Json::equal($before, $after)) {
                $changes[] = new FieldChange($page, $field, $lang, $before, $after);
            }
        }

        return [$changes, $problems];
    }

    /** One Field change per (field, lang), where the source language and no language are the same. */
    private static function key(string $field, ?string $lang, string $source): string
    {
        return ($lang ?? $source) . " $field";
    }

    private function pages(): Pages
    {
        return new Pages($this->content, $this->files);
    }

    private function log(): ChangeLog
    {
        return new ChangeLog("$this->changes/log", $this->files);
    }
}
