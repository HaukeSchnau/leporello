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
 * A set no one saved for 90 days is discarded: it stays in `pending/` as a rejected set for 30 more
 * days, which tells its author, and pruning deletes it after that.
 *
 * @phpstan-type Edit array{field: string, lang: ?string, after: mixed}
 * @phpstan-type Resolution array{field: string, lang: ?string, keep: 'theirs'|'mine'}
 * @phpstan-type Problem array{field?: string, lang?: string, message: string, code: string}
 * @phpstan-type Saved array{result: 'saved', changeSet: ?ChangeSet}
 *     |array{result: 'stale', changeSet: ?ChangeSet}
 *     |array{result: 'invalid', problems: list<Problem>}
 */
final readonly class EditingChangeSets
{
    private const int DISCARD_AFTER_DAYS = 90;
    private const int RECORD_DAYS = 30;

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
        foreach ($this->pending() as $set) {
            if ($set->isEditingOf($author, $page)) {
                return $set;
            }
        }

        return null;
    }

    /**
     * Every pending Change set that reads. A file that does not is left out, so one broken set never
     * keeps the panel from every Page; `check` reports it.
     *
     * @return \Generator<ChangeSet>
     */
    public function pending(): \Generator
    {
        foreach (glob("$this->changes/pending/cs_*.json") ?: [] as $file) {
            $json = @file_get_contents($file);
            // Gone since the listing: published or emptied.
            if ($json === false) {
                continue;
            }
            try {
                yield ChangeSet::fromJson($json, 'pending/' . basename($file), $this->schema->sourceLanguage());
            } catch (ContentError) {
                continue;
            }
        }
    }

    /**
     * Replaces the changes of $author's editing Change set for $page with $edits, under the Site lock.
     *
     * A tab that closes while its autosave is still on the way sends its last edits at once, without
     * waiting for that autosave's `rev`. It names the edits of the autosave in flight as $inFlight,
     * and the server takes it on top of that autosave too, whichever of the two arrives first: the
     * autosave that arrives second is then stale.
     *
     * @param int $rev the `rev` the autosave builds on, 0 for none
     * @param list<Edit> $edits every Field change the editor holds for the Page
     * @param ?list<Edit> $inFlight the edits of the autosave at $rev still on its way, if any
     * @return Saved
     */
    public function save(string $author, string $page, int $rev, array $edits, ?array $inFlight = null): array
    {
        return $this->publish->hold(function () use ($author, $page, $rev, $edits, $inFlight): array {
            $set = $this->of($author, $page);
            if (($set->rev ?? 0) !== $rev && ($inFlight === null || !$this->holds($page, $set, $inFlight))) {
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
                if ($set !== null) {
                    $this->delete($set);
                }

                return ['result' => 'saved', 'changeSet' => null];
            }
            $next = $set?->edited($changes, TestHooks::now()) ?? ChangeSet::editing(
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

    /**
     * Resolves each Field of $author's editing set for $page that moved on the live Site, under the
     * Site lock: keeping theirs drops the Field from the set, keeping mine takes the live value as its
     * new `before`. Like an autosave, it moves `rev` on and makes a conflicted set editing again.
     *
     * @param list<Resolution> $resolutions
     * @return array{result: 'saved'|'stale', changeSet: ?ChangeSet}
     */
    public function resolve(string $author, string $page, int $rev, array $resolutions): array
    {
        return $this->publish->hold(function () use ($author, $page, $rev, $resolutions): array {
            $set = $this->of($author, $page);
            if ($set === null || $set->rev !== $rev) {
                return ['result' => 'stale', 'changeSet' => $set];
            }
            [$resolved] = $set->resolved($this->moved($set), $resolutions, $this->schema->sourceLanguage());
            if ($resolved->changes === []) {
                $this->delete($set);

                return ['result' => 'saved', 'changeSet' => null];
            }
            $next = $set->edited($resolved->changes, TestHooks::now());
            $this->files->replace("$this->changes/pending/$next->id.json", $next->toJson());

            return ['result' => 'saved', 'changeSet' => $next];
        });
    }

    /**
     * $author's drafts: their editing sets, and those a Publish found conflicted, by Page.
     *
     * @return array<string, ChangeSet>
     */
    public function drafts(string $author): array
    {
        $drafts = [];
        foreach ($this->pending() as $set) {
            $page = $set->changes[0]->page ?? null;
            if ($page !== null && $set->isEditingOf($author, $page)) {
                $drafts[$page] = $set;
            }
        }

        return $drafts;
    }

    /**
     * The records of $author's drafts that were discarded in the last 30 days.
     *
     * @return list<ChangeSet>
     */
    public function discarded(string $author): array
    {
        $records = [];
        foreach ($this->pending() as $set) {
            if ($set->author === $author && $set->status === 'rejected' && $set->rejectedBy() === ChangeSet::DISCARD) {
                $records[] = $set;
            }
        }
        usort($records, static fn (ChangeSet $a, ChangeSet $b) => [$b->rejectedAt(), $b->id] <=> [$a->rejectedAt(), $a->id]);

        return $records;
    }

    /**
     * Discards every draft no one saved for 90 days, and deletes the records of discards older than
     * 30 days. It takes the Site lock only when there is something to do.
     */
    public function discardOld(): void
    {
        $now = TestHooks::time();
        if (array_filter(iterator_to_array($this->pending(), false), fn (ChangeSet $set) => $this->isOld($set, $now) || $this->isExpiredRecord($set, $now)) === []) {
            return;
        }
        $this->publish->hold(function () use ($now): void {
            foreach ($this->pending() as $set) {
                if ($this->isOld($set, $now)) {
                    $this->files->replace("$this->changes/pending/$set->id.json", $set->discarded(TestHooks::now())->toJson());
                } elseif ($this->isExpiredRecord($set, $now)) {
                    $this->delete($set);
                }
            }
        });
    }

    /** Whether $set is a draft no one saved for 90 days. */
    private function isOld(ChangeSet $set, int $now): bool
    {
        $at = self::time($set->updatedAt());

        return $set->isDraft() && $at !== null && $now - $at >= self::DISCARD_AFTER_DAYS * 86400;
    }

    private function isExpiredRecord(ChangeSet $set, int $now): bool
    {
        $at = self::time($set->rejectedAt());

        return $set->status === 'rejected' && $set->rejectedBy() === ChangeSet::DISCARD && $at !== null && $now - $at >= self::RECORD_DAYS * 86400;
    }

    /** Whole days from $time until now, for a draft's age. */
    public static function days(?string $time): ?int
    {
        $at = self::time($time);

        return $at === null ? null : intdiv(max(0, TestHooks::time() - $at), 86400);
    }

    private static function time(?string $time): ?int
    {
        if ($time === null) {
            return null;
        }
        try {
            return (new \DateTimeImmutable($time))->getTimestamp();
        } catch (\Exception) {
            return null;
        }
    }

    private function delete(ChangeSet $set): void
    {
        if (!unlink("$this->changes/pending/$set->id.json")) {
            throw new \RuntimeException("Could not delete pending/$set->id.json.");
        }
    }

    /**
     * Whether $set is what saving $inFlight on top of it leaves, so the autosave in flight already
     * arrived: every Field it sends is held with that value, and the set holds no other. A set it
     * emptied is gone.
     *
     * @param list<Edit> $inFlight
     */
    private function holds(string $page, ?ChangeSet $set, array $inFlight): bool
    {
        [$changes, $problems] = $this->stamped($page, $set, $inFlight);
        if ($set === null || $problems !== []) {
            return $set === null && $changes === [];
        }

        return Json::equal($this->byAddress($changes), $this->byAddress($set->changes));
    }

    /**
     * @param list<FieldChange> $changes
     * @return array<string, array<string, mixed>> each change by its language and field
     */
    private function byAddress(array $changes): array
    {
        $byAddress = [];
        foreach ($changes as $change) {
            $byAddress[self::key($change->field, $change->lang, $this->schema->sourceLanguage())] = $change->toJson();
        }
        ksort($byAddress);

        return $byAddress;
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
                $problems[] = $at + ['message' => 'is changed twice; a Change set holds one change per Field', 'code' => 'changedTwice'];
                continue;
            }
            $seen[$key] = true;
            if (str_starts_with($field, '$')) {
                $problems[] = $at + ['message' => 'is not a Field path; Pages are created, moved and deleted elsewhere', 'code' => 'notAField'];
                continue;
            }
            $before = $held[$key]->before ?? null;
            if (!isset($held[$key])) {
                try {
                    [$there, $before] = $pages->value(new FieldChange($page, $field, $lang, null, $after), $source);
                } catch (ContentError $e) {
                    $problems[] = $at + ['message' => $e->getMessage(), 'code' => 'unknownField'];
                    continue;
                }
                if (!$there) {
                    $problems[] = $at + ['message' => 'is not on the Page', 'code' => 'unknownField'];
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
