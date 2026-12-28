<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\AtomicFiles;
use Leporello\Content\FieldPath;
use Leporello\Content\Ids;
use Leporello\Content\Page;
use Leporello\Content\Pages;
use Leporello\Content\Translations;
use Leporello\ContentError;
use Leporello\Json;
use Leporello\Media\Focus;
use Leporello\Media\MediaFile;
use Leporello\Media\Uses;
use Leporello\Render\UrlTree;
use Leporello\Schema\Field;
use Leporello\Schema\Site;
use Leporello\TestHooks;

/**
 * Each editor's one editing Change set per Page, which the panel autosaves. It lives in `pending/`
 * like any other Change set, and Publish takes it live.
 *
 * An autosave sends every Field change the editor holds for the Page, each with its value after and
 * with `before`, the live value the person saw when they changed it. A Field enters the set with that
 * `before` and keeps it, so whatever a colleague published since the tab read the Page shows up as a
 * conflict instead of being overwritten. Nothing goes live on a made-up `before`: Publish holds each
 * against the live Page.
 * A Field whose value returns to its `before` drops out, and a set with no changes left is deleted.
 *
 * Besides Fields and Translations, a set moves its Page (`$path`), gives it a slug in another
 * language (`$slug` with that `lang`) or deletes it (`$page` and `$path` to null). A set that creates
 * a Page holds it as one `$page` change, as the spec requires, so the editor's Field changes on a new
 * Page fold into that change's `after`: from outside, every Field of a new Page changes from nothing.
 *
 * A media file has editing sets too, by its `md_` ID: its metadata Fields and their Translations,
 * a new version (`$file`), or its deletion (`$media` to null). A Page's set may also change media
 * files, which its edits name in `page`, such as deleting the files only that Page used together
 * with it. Which record a set edits is said when it begins (ChangeSet::record()) and stays, whatever is left of its
 * changes: a Page's set may come to hold nothing but the description of a photo in its gallery. A set is
 * deleted when it holds no change any more, and for no other reason but its author's.
 *
 * Every autosave names what it builds on: the set's ID and `rev`, or none and 0 when it starts a set.
 * Anything else is stale, so a second tab never overwrites what the first saved since, not even in a
 * new set after the first tab published the one both had open.
 *
 * An upload of several files has a set of its own, which adds each to the library (arriving()). It is no
 * draft of any record, and goes live by itself with the last file.
 *
 * A set no one saved for 90 days is discarded: it stays in `pending/` as a rejected set for 30 more
 * days, which tells its author, and pruning deletes it after that.
 *
 * A resolution's `now` is the live value the person chose against.
 *
 * @phpstan-type Edit array{page?: ?string, field: string, lang: ?string, before: mixed, after: mixed}
 * @phpstan-type Resolution array{page?: ?string, field: string, lang: ?string, keep: 'theirs'|'mine', now: mixed}
 * @phpstan-import-type Use from \Leporello\Media\Uses
 * @phpstan-import-type Version from \Leporello\Media\Upload
 * @phpstan-type Problem array{page?: string, field?: string, lang?: string, code: string, message: string, uses?: list<Use>}
 * @phpstan-type Saved array{result: 'saved', changeSet: ?ChangeSet}
 *     |array{result: 'stale', changeSet: ?ChangeSet}
 *     |array{result: 'invalid', problems: list<Problem>}
 */
final readonly class EditingChangeSets
{
    private const int DISCARD_AFTER_DAYS = 90;
    private const int RECORD_DAYS = 30;

    /** What a new Page's status counts as changed from, since it has none live. */
    private const string PLAIN_STATUS = 'listed';

    private string $changes;
    private AtomicFiles $files;
    private Pending $pending;

    /** @param string $content the Site's `content/` folder */
    public function __construct(private string $content, private Site $schema, private Publish $publish)
    {
        $this->pending = $publish->pending();
        $this->changes = "$content/.changes";
        $this->files = new AtomicFiles("$this->changes/tmp");
    }

    /** $author's editing Change set for the record $page, a Page or a media file, if there is one. */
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
     * The Page as $author's editing set for it would publish it, applied in memory: a Page the set
     * creates as its `$page` change holds it, a live one with the set's changes applied, and a live
     * one the set deletes as it is. Null when there is no such Page.
     */
    public function preview(string $author, string $page): ?Page
    {
        $set = $this->of($author, $page);
        $new = $set === null ? null : self::newPageIn($set->changes, $page);
        if ($new !== null) {
            return $new;
        }
        $pages = $this->pages();
        if ($pages->pathOf($page) === null) {
            return null;
        }
        $live = $pages->get($page);

        return $set === null ? $live : $this->publish->preview($live, $set->changes);
    }

    /**
     * The state of every Translation $page needs once $set, an editing set for it, is published: a
     * Translation the set changes together with its German is current, as Publish leaves it.
     *
     * @return array<string, array<string, 'current'|'stale'|'missing'>> by language, then path
     */
    public function translationStates(Page $page, ?ChangeSet $set = null): array
    {
        $after = $set === null ? $page : $this->publish->preview($page, $set->changes);
        $template = $this->schema->template($after->template);

        return $template === null ? [] : Translations::states($after, $template, $this->schema);
    }

    /** @return list<ChangeSet> every pending one that reads */
    public function pending(): array
    {
        return $this->pending->all();
    }

    /**
     * Each file that something still to come needs, once for every change that is on the file itself or puts it
     * somewhere. That is every set that may yet go online, with the ends of planned changes (`rv_`). This is the one answer
     * to whether a file may go or belongs to someone else's Page (FileDeletion, Publish, Users\Access).
     *
     * @return \Generator<array{string, FieldChange, ChangeSet}> the media ID, the change and its set
     */
    public function needs(): \Generator
    {
        $ends = array_map(fn (string $file): ?ChangeSet => $this->pendingSet(basename($file, '.json')), glob("$this->changes/pending/rv_*.json") ?: []);
        foreach ([...$this->pending(), ...array_filter($ends)] as $set) {
            foreach ($set->status === 'rejected' ? [] : $set->changes as $change) {
                foreach (array_unique(array_filter([$change->page, ...Mentions::in($change->after)], Ids::isMedia(...))) as $file) {
                    yield [$file, $change, $set];
                }
            }
        }
    }

    /**
     * The Pages $author's editing sets create, which are not live yet.
     *
     * @return array<string, array{string, Page}> page ID => its path and the Page as it would go live
     */
    public function created(string $author): array
    {
        $created = [];
        foreach ($this->pending() as $set) {
            foreach ($set->changes as $change) {
                $new = self::newPage($set, $change->page);
                if ($new !== null && $set->isEditingOf($author, $change->page)) {
                    $created[$change->page] = $new;
                }
            }
        }

        return $created;
    }

    /**
     * Starts $author's editing Change set that creates a Page from the Template $template at $path,
     * with every Field empty but those $edits set and those that start with a default ($now is on the Site's clock).
     *
     * @param list<Edit> $edits
     * @return Saved
     */
    public function create(string $author, string $template, string $path, array $edits, \DateTimeImmutable $now): array
    {
        $declared = $this->schema->template($template);
        if ($declared === null) {
            return ['result' => 'invalid', 'problems' => [['field' => 'template', 'code' => 'template', 'message' => "the Schema declares no Template $template"]]];
        }
        $page = Ids::new('pg');
        $start = new FieldChange($page, '$page', null, null, (object) [
            'format' => ChangeSet::siteFormat($this->changes),
            'id' => $page,
            'template' => $template,
            'status' => self::PLAIN_STATUS,
            'fields' => new \stdClass(),
        ]);
        foreach (array_diff_key($declared->defaults($now), array_column($edits, 'after', 'field')) + ['$path' => $path, Page::STATUS => UrlTree::newStatus($path)] as $field => $after) {
            $edits[] = ['field' => (string) $field, 'lang' => null, 'before' => null, 'after' => $after];
        }

        return $this->publish->hold(fn (): array => $this->saved($author, $page, null, [$start], $edits));
    }

    /**
     * Replaces the changes of $author's editing Change set for $page with $edits, under the Site lock.
     *
     * A tab that closes while its autosave is still on the way sends its last edits at once, without
     * waiting for that autosave's `rev`. It names the edits of the autosave in flight as $inFlight,
     * and the server takes it on top of that autosave too, whichever of the two arrives first: the
     * autosave that arrives second is then stale.
     *
     * @param ?string $id the set the autosave builds on, null for none
     * @param int $rev its `rev`, 0 for none
     * @param list<Edit> $edits every Field change the editor holds for the Page
     * @param ?list<Edit> $inFlight the edits of the autosave at $rev still on its way, if any
     * @return Saved
     */
    public function save(string $author, string $page, ?string $id, int $rev, array $edits, ?array $inFlight = null): array
    {
        return $this->publish->hold(function () use ($author, $page, $id, $rev, $edits, $inFlight): array {
            $set = $this->of($author, $page);
            // The autosave in flight edits the set at hand, empties it, or starts one the tab has no ID of yet.
            $canHoldIt = $inFlight !== null && ($set === null || $id === null || $set->id === $id);
            if (!ChangeSet::isAsSeen($set, $id, $rev) && !($canHoldIt && $this->holds($page, $set, $inFlight))) {
                return ['result' => 'stale', 'changeSet' => $set];
            }

            return $this->saved($author, $page, $set, $set->changes ?? [], $edits);
        });
    }

    /**
     * The changes of $set as the editor sees them: a Page the set creates shows each of its Fields and
     * Translations set from nothing, its `$path`, and its status unless it is PLAIN_STATUS; any other set
     * shows its changes as they are.
     *
     * @return list<FieldChange>
     */
    public function shown(ChangeSet $set): array
    {
        $shown = [];
        foreach ($set->changes as $change) {
            if ($change->field !== '$page' || $change->before !== null) {
                $shown[] = $change;
                continue;
            }
            $page = Page::fromDecoded($change->after, "$change->page \$page");
            if ($page->status !== self::PLAIN_STATUS) {
                $shown[] = new FieldChange($change->page, Page::STATUS, null, self::PLAIN_STATUS, $page->status);
            }
            foreach ($page->fields() as $name => $value) {
                if ($value !== null) {
                    $shown[] = new FieldChange($change->page, $name, null, null, $value);
                }
            }
            foreach ($page->translations() as $lang => $byPath) {
                foreach ($byPath instanceof \stdClass ? get_object_vars($byPath) : [] as $path => $translation) {
                    $shown[] = new FieldChange($change->page, (string) $path, $lang, null, $translation);
                }
            }
        }

        return $shown;
    }

    /**
     * The Field changes of $set whose live value is no longer their `before`: the ones a Publish
     * would find conflicted, because the live Site moved under the set or someone edited it by hand.
     *
     * @return list<array{page?: string, field: string, lang?: string, now: mixed}> each names its `page` when it is not the set's own record
     */
    public function moved(ChangeSet $set): array
    {
        $pages = $this->pages();
        $record = $set->record();
        $moved = [];
        foreach ($set->changes as $change) {
            try {
                [$there, $now] = $this->now($pages, $change);
            } catch (ContentError) {
                [$there, $now] = [false, null];
            }
            if (!$there || !Json::equal($now, $change->before)) {
                $moved[] = ($change->page === $record ? [] : ['page' => $change->page]) + ['field' => $change->field] + ($change->lang === null ? [] : ['lang' => $change->lang]) + ['now' => $now];
            }
        }

        return $moved;
    }

    /**
     * The live value a change addresses, on its Page or in the media library, and whether it is there.
     *
     * @return array{bool, mixed}
     */
    private function now(Pages $pages, FieldChange $change): array
    {
        return MediaChanges::addresses($change) ? $this->publish->media()->now($change) : $pages->value($change, $this->schema->sourceLanguage());
    }

    /**
     * Resolves each Field of $author's editing set for $page that moved on the live Site, under the
     * Site lock: keeping theirs drops the Field from the set, keeping mine takes the live value as its
     * new `before`. A set left with no change is deleted. Like an autosave, it moves `rev` on
     * and makes a conflicted set editing again. When a live value moved again since the person chose, nothing
     * is resolved: the set is `movedAgain`.
     *
     * Who lets go of their photo for a colleague's keeps what they wrote about theirs: when nothing else is left of the
     * draft, that becomes their draft of the file, which the Page has no place for any more. `aside` names those files.
     *
     * @param list<Resolution> $resolutions
     * @return array{result: 'saved'|'stale'|'movedAgain', changeSet: ?ChangeSet, aside?: list<string>}
     */
    public function resolve(string $author, string $page, ?string $id, int $rev, array $resolutions): array
    {
        return $this->publish->hold(function () use ($author, $page, $id, $rev, $resolutions): array {
            $set = $this->of($author, $page);
            if ($set === null || !ChangeSet::isAsSeen($set, $id, $rev)) {
                return ['result' => 'stale', 'changeSet' => $set];
            }
            $resolved = $set->resolved($this->moved($set), $resolutions, $this->schema->sourceLanguage());
            if ($resolved === null) {
                return ['result' => 'movedAgain', 'changeSet' => $set];
            }
            $this->publish->demand($resolved->changes);
            $byFile = [];
            foreach ($resolved->changes as $change) {
                $byFile[$change->page][] = $change;
            }
            if ($byFile === [] || isset($byFile[$page]) || $this->describesPhotosOn($page, $resolved->changes, []) || in_array('$media', array_column($resolved->changes, 'field'), true)) {
                return ['result' => 'saved', 'changeSet' => $this->write($author, $page, $set, $resolved->changes)];
            }
            $aside = [];
            foreach ($byFile as $file => $changes) {
                $own = $this->of($author, $file);
                $has = array_column($own->changes ?? [], 'field');
                $more = array_values(array_filter($changes, static fn (FieldChange $change): bool => !in_array($change->field, $has, true)));
                $aside[] = $this->setWith($author, $own, [...$own->changes ?? [], ...$more]);
            }
            $this->pending->together($aside, [$set->id]);

            return ['result' => 'saved', 'changeSet' => null, 'aside' => array_keys($byFile)];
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
            $page = $set->record();
            if ($page !== null && $set->isEditingOf($author, $page)) {
                $drafts[$page] = $set;
            }
        }

        return $drafts;
    }

    /**
     * Everyone's drafts, the one saved last first.
     *
     * @return list<ChangeSet>
     */
    public function allDrafts(): array
    {
        $drafts = [];
        foreach ($this->pending() as $set) {
            $page = $set->record();
            if ($page !== null && str_starts_with($set->author, 'user:') && $set->isEditingOf($set->author, $page)) {
                $drafts[] = $set;
            }
        }
        usort($drafts, static fn (ChangeSet $a, ChangeSet $b): int => [self::time($b->updatedAt()), $b->id] <=> [self::time($a->updatedAt()), $a->id]);

        return $drafts;
    }

    /** The draft $id, whoever's it is, or null when it is published, discarded or in other hands. */
    public function draft(string $id): ?ChangeSet
    {
        $set = $this->pendingSet($id);

        return $set !== null && $set->isEditingOf($set->author, $set->record() ?? '') ? $set : null;
    }

    /** Who took the draft $id over from $author, or null when nobody did. */
    public function takenBy(string $author, ?string $id): ?string
    {
        $set = $id === null ? null : $this->pendingSet($id);

        return $set !== null && $set->author === $author && $set->wasTaken() ? $set->rejectedBy() : null;
    }

    /** @return ?array{string, ChangeSet} who wrote the draft $id that $by took over, and $by's own draft it went into, while that is one */
    public function takenBefore(string $id, string $by): ?array
    {
        $set = $this->pendingSet($id);
        $own = $set !== null && $set->wasTaken() && $set->rejectedBy() === $by ? $this->of($by, (string) $set->record()) : null;

        return $set === null || $own === null ? null : [$set->author, $own];
    }

    private function pendingSet(string $id): ?ChangeSet
    {
        try {
            return $this->pending->get($id);
        } catch (ContentError) {
            return null;
        }
    }

    /**
     * The files $author is sending, each stored already, until the last is there and all go live as one. The
     * person's drafts may use them meanwhile. One that lost its bytes is of no use to them, and is not among them.
     *
     * @return list<FieldChange>
     */
    public function arriving(string $author): array
    {
        return $this->waiting($author)[1];
    }

    /**
     * What $author's sets of waiting files hold, a file once. There is one such set, and another for files whose
     * bytes are gone while the person has not heard of it: a restore or a copy of `pending/` brings a set back without them.
     *
     * @return array{list<ChangeSet>, list<FieldChange>, list<FieldChange>} the sets, the files that can go online, and those that can't
     */
    private function waiting(string $author): array
    {
        $sets = [];
        $whole = [];
        $broken = [];
        foreach ($this->pending() as $set) {
            if ($set->author === $author && $set->status === 'editing' && str_starts_with($author, 'user:') && $set->addsFiles()) {
                $sets[] = $set;
                foreach ($set->changes as $change) {
                    if ($this->publish->media()->problems([$change]) === []) {
                        $whole[$change->page] = $change;
                    } else {
                        $broken[$change->page] = $change;
                    }
                }
            }
        }

        return [$sets, array_values($whole), array_values($broken)];
    }

    /**
     * Makes the files $author sent ready to go online in one set. Those that lost their bytes go into a set of their
     * own, so they hold up none of the others, and stay there until forgetLost().
     *
     * @return array{?string, list<array{id: string, title: string}>} the ID of the set that can go online, and the files that can't
     */
    public function partArriving(string $author): array
    {
        return $this->publish->hold(function () use ($author): array {
            [$sets, $whole, $broken] = $this->waiting($author);
            if ($whole !== [] && $broken !== []) {
                $this->pending->together([$this->setWith($author, $sets[1] ?? null, $broken), $this->setWith($author, $sets[0], $whole)]);
            }

            return [$whole === [] ? null : $sets[0]->id, array_map(static fn (FieldChange $change): array => ['id' => $change->page, 'title' => self::fileTitle($change)], $broken)];
        });
    }

    /**
     * Drops those of $files that lost their bytes, once the person has read it.
     *
     * @param list<string> $files their IDs
     */
    public function forgetLost(string $author, array $files): void
    {
        $this->publish->hold(function () use ($author, $files): void {
            [$sets, , $broken] = $this->waiting($author);
            $gone = array_intersect(array_column($broken, 'page'), $files);
            $put = [];
            $drop = [];
            foreach ($sets as $set) {
                $left = array_values(array_filter($set->changes, static fn (FieldChange $change): bool => !in_array($change->page, $gone, true)));
                if ($left === []) {
                    $drop[] = $set->id;
                } elseif (count($left) < count($set->changes)) {
                    $put[] = $this->setWith($author, $set, $left);
                }
            }
            $this->pending->together($put, $drop);
        });
    }

    private static function fileTitle(FieldChange $change): string
    {
        $title = $change->after instanceof \stdClass && ($change->after->fields ?? null) instanceof \stdClass ? $change->after->fields->title ?? null : null;

        return is_string($title) ? $title : 'Datei ohne Titel';
    }

    /**
     * $set with $changes, or a fresh one when there is none.
     *
     * @param list<FieldChange> $changes
     */
    private function setWith(string $author, ?ChangeSet $set, array $changes): ChangeSet
    {
        return $set?->edited($changes, TestHooks::now())
            ?? ChangeSet::editing(Ids::newChangeSet(), ChangeSet::siteFormat($this->changes), $author, TestHooks::now(), $this->log()->head(), $changes);
    }

    /** Adds a stored file to the set that gathers $author's. */
    public function arrive(string $author, MediaFile $file): void
    {
        $this->publish->hold(function () use ($author, $file): void {
            $set = $this->waiting($author)[0][0] ?? null;
            $this->pending->put($this->setWith($author, $set, [...$set->changes ?? [], new FieldChange($file->id, '$media', null, null, $file->decoded())]));
        });
    }

    /**
     * Discards $author's draft on $record as they saw it. Its record stays for RECORD_DAYS, and restore() brings
     * it back whole, a new Page and what conflicts in it included. Asked again after a lost answer, it says the same.
     *
     * @return array{result: 'discarded', id: string}|array{result: 'stale', changeSet: ?ChangeSet}
     */
    public function discard(string $author, string $record, ?string $id, int $rev): array
    {
        return $this->publish->hold(function () use ($author, $record, $id, $rev): array {
            $set = $this->of($author, $record);
            if ($set === null || !ChangeSet::isAsSeen($set, $id, $rev)) {
                $seen = $id === null ? null : $this->pendingSet($id);

                return $seen !== null && $seen->isDroppedBy($author, $record) && $seen->rev === $rev
                    ? ['result' => 'discarded', 'id' => $seen->id]
                    : ['result' => 'stale', 'changeSet' => $set];
            }
            $this->pending->put($set->droppedByAuthor(TestHooks::now()));

            return ['result' => 'discarded', 'id' => $set->id];
        });
    }

    /**
     * Makes the draft $id that $author discarded their draft on $record again. When it is that already, all is well.
     *
     * @return array{result: 'restored'|'unknown'|'draftExists'}
     */
    public function restore(string $author, string $record, string $id): array
    {
        return $this->publish->hold(function () use ($author, $record, $id): array {
            $now = $this->of($author, $record);
            if ($now?->id === $id) {
                return ['result' => 'restored'];
            }
            $set = $this->pending->get($id);
            if ($set === null || !$set->isDroppedBy($author, $record)) {
                return ['result' => 'unknown'];
            }
            if ($now !== null) {
                return ['result' => 'draftExists'];
            }
            $this->publish->demand($set->changes);
            $this->pending->put($set->edited($set->changes, TestHooks::now()));

            return ['result' => 'restored'];
        });
    }

    /**
     * $offline, which takes $page off the Website, and with it $author's draft of the Page once it is: the draft reads
     * its change of the Status against `draft`, so it says what the Page is to be once it is back, and nothing when
     * that was to go offline. Call it under the Site lock.
     */
    public function withOffline(ChangeSet $offline, string $author, string $page): Together
    {
        $set = $this->of($author, $page);
        if ($set === null || !in_array(Page::STATUS, array_column($set->changes, 'field'), true)) {
            return new Together($offline);
        }
        $changes = [];
        foreach ($set->changes as $change) {
            if ($change->field !== Page::STATUS) {
                $changes[] = $change;
            } elseif ($change->after !== 'draft') {
                $changes[] = new FieldChange($change->page, Page::STATUS, null, 'draft', $change->after);
            }
        }

        return $changes === [] ? new Together($offline, drop: [$set->id]) : new Together($offline, put: [$set->edited($changes, TestHooks::now())]);
    }

    /**
     * Discards $author's draft on $page, as the Page is deleted, so that restore() brings it back once the Page is
     * there again. Call it under the Site lock.
     *
     * @return ?string its ID, or null when there was none
     */
    public function goesWithItsPage(string $author, string $page): ?string
    {
        $set = $this->of($author, $page);
        if ($set !== null) {
            $this->files->replace("$this->changes/pending/$set->id.json", $set->droppedByAuthor(TestHooks::now())->toJson());
        }

        return $set?->id;
    }

    /**
     * The records of $author's drafts that ended without them in the last 30 days: no one saved one, or a colleague took it over.
     *
     * @return list<ChangeSet>
     */
    public function discarded(string $author): array
    {
        return $this->ended(static fn (ChangeSet $set): bool => $set->author === $author && ($set->wasTaken() || ($set->status === 'rejected' && $set->rejectedBy() === ChangeSet::DISCARD)));
    }

    /**
     * The drafts $author discarded in the last 30 days, which restore() brings back.
     *
     * @return list<ChangeSet>
     */
    public function dropped(string $author): array
    {
        return $this->ended(static fn (ChangeSet $set): bool => $set->isDroppedBy($author, (string) $set->record()));
    }

    /**
     * @param \Closure(ChangeSet): bool $which
     * @return list<ChangeSet> the last one first
     */
    private function ended(\Closure $which): array
    {
        $records = array_values(array_filter($this->pending(), $which));
        usort($records, static fn (ChangeSet $a, ChangeSet $b) => [$b->rejectedAt(), $b->id] <=> [$a->rejectedAt(), $a->id]);

        return $records;
    }

    /**
     * Discards every draft no one saved for 90 days, and deletes the records of discarded drafts and
     * rejected Proposals older than 30 days. It takes the Site lock only when there is something to do.
     */
    public function discardOld(): void
    {
        $now = TestHooks::time();
        if (array_filter($this->pending(), fn (ChangeSet $set) => $this->isOld($set, $now) || $this->isExpiredRecord($set, $now)) === []) {
            return;
        }
        $this->publish->hold(function () use ($now): void {
            foreach ($this->pending() as $set) {
                if ($this->isOld($set, $now)) {
                    $this->pending->put($set->discarded(TestHooks::now()));
                } elseif ($this->isExpiredRecord($set, $now)) {
                    $this->pending->drop($set->id);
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

        return $set->status === 'rejected' && $at !== null && $now - $at >= self::RECORD_DAYS * 86400;
    }

    /**
     * What is wrong with a set as the server holds it.
     *
     * @param list<FieldChange> $held
     * @return list<list<?string>> each as told() says it
     */
    private function knownProblems(array $held): array
    {
        try {
            return array_map(self::told(...), $this->publish->problemsOf($held));
        } catch (ContentError) {
            // The start of a new Page has no address yet, and holds nothing anyone typed.
            return [];
        }
    }

    /**
     * What a problem says and where, to know it again.
     *
     * @param array{page?: string, field?: string, lang?: string, message: string, ...} $problem
     * @return list<?string>
     */
    private static function told(array $problem): array
    {
        return [$problem['page'] ?? null, $problem['field'] ?? null, $problem['lang'] ?? null, $problem['message']];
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

    /**
     * Whether $set is what saving $inFlight on top of it leaves, so the autosave in flight already
     * arrived: every Field it sends is held with that value, and the set holds no other. A set it
     * emptied is gone.
     *
     * @param list<Edit> $inFlight
     */
    private function holds(string $page, ?ChangeSet $set, array $inFlight): bool
    {
        $held = $set->changes ?? [];
        $new = self::newPageIn($held, $page);
        [$changes, $problems] = $new === null ? $this->stamped($page, $held, $inFlight) : $this->folded($page, $new, $held, $inFlight);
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
            $byAddress[self::key($change->page, $change->field, $change->lang, $this->schema->sourceLanguage())] = $change->toJson();
        }
        ksort($byAddress);

        return $byAddress;
    }

    /** The title of the record $set edits: a Page's or a file's, live or as the set creates it. */
    public function titleOf(ChangeSet $set): ?string
    {
        $pages = $this->pages();
        foreach ($set->changes as $change) {
            if ($change->page === Page::SITE) {
                return $this->schema->siteFields()?->label;
            }
            $record = match (true) {
                Ids::isMedia($change->page) => $this->publish->media()->library([])->get($change->page),
                $change->field === '$page' && $change->before === null && $change->after !== null => Page::fromDecoded($change->after, "$change->page \$page"),
                $pages->pathOf($change->page) !== null => $pages->get($change->page),
                default => null,
            };
            $title = $record?->field('title');
            if (is_string($title)) {
                return $title;
            }
        }

        return null;
    }

    /** @return Version|null the version $set exchanges its file's current one for, when it is a draft of a file that does */
    public function exchanges(ChangeSet $set): ?array
    {
        foreach ($set->changes as $change) {
            if ($change->field === '$file' && $change->page === $set->record()) {
                return MediaFile::version($change->after, "$change->page \$file");
            }
        }

        return null;
    }

    /** The newest seq in the Change log. */
    public function head(): int
    {
        return $this->log()->head();
    }

    /**
     * Writes $set with $edits in place of its changes, or deletes it when none are left, once they are
     * sound. Runs under the Site lock.
     *
     * @param list<FieldChange> $held the set's changes so far, or the start of a new Page's
     * @param list<Edit> $edits
     * @return Saved
     */
    private function saved(string $author, string $page, ?ChangeSet $set, array $held, array $edits): array
    {
        $new = self::newPageIn($held, $page);
        [$changes, $problems] = $new === null ? $this->stamped($page, $held, $edits) : $this->folded($page, $new, $held, $edits);
        usort($changes, static fn (FieldChange $a, FieldChange $b): int => ($a->page !== $page) <=> ($b->page !== $page));
        if ($problems === [] && $changes !== [] && $changes[0]->page !== $page && !$this->describesPhotosOn($page, $changes, $held)) {
            $problems[] = ['code' => 'mediaAlone', 'message' => 'changes media files without changing the Page; a file is edited in its own Change set'];
        }
        if ($problems === []) {
            $problems = $this->treeProblems($changes);
        }
        if ($problems === []) {
            $own = array_column($changes, 'page');
            // What someone typed in a Field an update removed or changed since never goes live. The set keeps it all the
            // same, for a browser that can keep nothing itself, until the person has read it, and the rest is saved.
            $known = null;
            foreach ($this->publish->problemsOf([...$changes, ...$this->arriving($author)]) as $problem) {
                if (!in_array($problem['page'], $own, true)) {
                    continue;
                }
                if (in_array(self::told($problem), $known ??= $this->knownProblems($held), true)) {
                    continue;
                }
                // A new Page fills up over many autosaves. Publish still refuses it while a required Field is empty.
                if ($new === null || $problem['message'] !== Field::REQUIRED) {
                    if ($problem['page'] === $page) {
                        unset($problem['page']);
                    }
                    $problems[] = $problem;
                }
            }
        }
        if ($problems !== []) {
            return ['result' => 'invalid', 'problems' => $problems];
        }

        return ['result' => 'saved', 'changeSet' => $this->write($author, $page, $set, $changes)];
    }

    /**
     * Writes $author's set for the record $page with $changes in place of its own, or deletes it when there are none.
     *
     * @param list<FieldChange> $changes
     */
    private function write(string $author, string $page, ?ChangeSet $set, array $changes): ?ChangeSet
    {
        $this->publish->demand($changes);
        if ($changes === []) {
            if ($set !== null) {
                $this->pending->drop($set->id);
            }

            return null;
        }
        $next = $set?->edited($changes, TestHooks::now()) ?? ChangeSet::editing(
            Ids::newChangeSet(),
            ChangeSet::siteFormat($this->changes),
            $author,
            TestHooks::now(),
            $this->log()->head(),
            $changes,
        );
        $next = $next->on($page);
        $this->pending->put($next);

        return $next;
    }

    /**
     * Has $author's draft of the file $id exchange its current version for $version, whose bytes are in its folder. It
     * takes the place of one they chose before, against what was online then, and what else the draft says stays. The version online now is no
     * change, so choosing that one leaves the draft without an exchange.
     *
     * The photo's point goes when the new version has another shape: see Focus::survives(). That holds for the one online,
     * and for one the draft chose on the version it shows.
     *
     * @param Version $version
     * @return 'draft'|'same'|'gone' `same`: the version is online; `gone`: the file was deleted meanwhile
     */
    public function exchange(string $author, string $id, array $version): string
    {
        return $this->publish->hold(function () use ($author, $id, $version): string {
            $live = $this->publish->media()->library([])->get($id);
            if ($live === null) {
                return 'gone';
            }
            $set = $this->of($author, $id);
            $changes = array_values(array_filter($set->changes ?? [], static fn (FieldChange $change): bool => !in_array($change->field, ['$file', '$media', Focus::NAME], true)));
            $isOnline = $live->file()['name'] === $version['name'];
            if (!$isOnline) {
                // One a colleague put online since the draft began shows as a conflict, like any other value.
                $began = array_values(array_filter($set->changes ?? [], static fn (FieldChange $change): bool => $change->field === '$file' && !Json::equal($change->before, (object) $version)))[0]->before ?? (object) $live->file();
                $changes[] = new FieldChange($id, '$file', null, $began, (object) $version);
            }
            $online = $live->field(Focus::NAME);
            $chosen = array_values(array_filter($set->changes ?? [], static fn (FieldChange $change): bool => $change->field === Focus::NAME && $change->after !== null))[0] ?? null;
            $shown = ($set === null ? null : $this->exchanges($set)) ?? $live->file();
            if ($chosen !== null && Focus::survives($chosen->after, $shown, $version)) {
                $changes[] = $chosen;
            } elseif ($online !== null && !Focus::survives($online, $live->file(), $version)) {
                $changes[] = new FieldChange($id, Focus::NAME, null, $online, null);
            }
            $this->write($author, $id, $set, $changes);

            return $isOnline ? 'same' : 'draft';
        });
    }

    /**
     * Whether $changes only say something about files that the live Page $page shows, such as the description of a
     * photo in its gallery. The person did that on the Page, so it is part of their draft of it. One that $held says
     * something about already was shown there, in the draft or before a colleague took it off, and what is typed stays.
     *
     * @param list<FieldChange> $changes
     * @param list<FieldChange> $held
     */
    private function describesPhotosOn(string $page, array $changes, array $held): bool
    {
        $pages = $this->pages();
        if ($changes === [] || $pages->pathOf($page) === null || in_array('$media', array_column($changes, 'field'), true)) {
            return false;
        }

        return array_diff(array_column($changes, 'page'), array_keys(Uses::inPage($pages->get($page))), array_column($held, 'page')) === [];
    }

    /**
     * $edits as Field changes on the live record $record, a Page or a media file, and on the media
     * files an edit names in `page`: a Field the set already holds keeps its `before`, and a new one
     * takes the live value the person saw. A change whose value is its `before` is no change.
     *
     * @param list<FieldChange> $held
     * @param list<Edit> $edits
     * @return array{list<FieldChange>, list<Problem>}
     */
    private function stamped(string $record, array $held, array $edits): array
    {
        $source = $this->schema->sourceLanguage();
        $media = Ids::isMedia($record);
        $byKey = [];
        foreach ($held as $change) {
            $byKey[self::key($change->page, $change->field, $change->lang, $source)] = $change;
        }
        $whole = $media ? '$media' : '$page';
        $deletes = array_filter($edits, static fn (array $edit) => ($edit['page'] ?? $record) === $record && $edit['field'] === $whole && $edit['after'] === null) !== [];
        $pages = $this->pages();
        $german = null;
        [$changes, $problems] = [[], self::twice($record, $edits, $source)];
        foreach ($problems === [] ? $edits : [] as $edit) {
            ['field' => $field, 'lang' => $lang, 'after' => $after] = $edit;
            $on = $edit['page'] ?? $record;
            $at = ($on === $record ? [] : ['page' => $on]) + ['field' => $field] + ($lang === null ? [] : ['lang' => $lang]);
            $refusal = match (true) {
                $on !== $record && ($media || !Ids::isMedia($on)) => ['otherRecord', 'is on another record; a Change set edits one Page or file, and a Page\'s set the media files it uses'],
                Ids::isMedia($on) => $this->mediaRefusal($on === $record ? $deletes : false, $field, $after),
                $field === '$page' && $after !== null => ['notAField', 'is set to null to delete the Page; a new Page is created with POST pages'],
                $field === UrlTree::SLUG && ($lang === null || $lang === $source) => ['slug', "is a slug in another language; the $source slug is the last segment of \$path"],
                str_starts_with($field, '$') && !in_array($field, ['$page', '$path', UrlTree::SLUG, Page::STATUS], true) => ['notAField', 'is not a Field path'],
                $deletes && !in_array($field, ['$page', '$path'], true) => ['deletedPage', 'changes on a Page that this Change set deletes'],
                default => null,
            };
            if ($refusal !== null) {
                $problems[] = $at + ['code' => $refusal[0], 'message' => $refusal[1]];
                continue;
            }
            $key = self::key($on, $field, $lang, $source);
            $before = $byKey[$key]->before ?? null;
            if (!isset($byKey[$key])) {
                try {
                    [$there, $live] = $this->now($pages, new FieldChange($on, $field, $lang, null, $after));
                } catch (ContentError $e) {
                    $problems[] = $at + ['code' => 'unknownField', 'message' => $e->getMessage()];
                    continue;
                }
                if (!$there) {
                    $problems[] = $at + ['code' => 'unknownField', 'message' => Ids::isMedia($on) ? 'is not in the media library' : 'is not on the Page'];
                    continue;
                }
                // JSON.stringify writes 1.0 as 1, so what the person saw keeps its live spelling while it is the same.
                $before = Json::canonical($live) === Json::canonical($edit['before']) ? $live : $edit['before'];
            }
            if ($field === UrlTree::SLUG) {
                $after = self::slugWithSource($after, $before, $this->slugOf($record, $edits));
            } elseif ($lang !== null && $lang !== $source && Translations::lacksSource($after)) {
                $after = self::madeFrom($after, Ids::isMedia($on)
                    ? Translations::source($this->sourceOf($record, $on, $field, $edits))
                    : $this->sourceHash($field, $german ??= $this->withSourceEdits($record, $edits)));
            }
            if (!Json::equal($before, $after)) {
                $changes[] = new FieldChange($on, $field, $lang, $before, $after);
            }
        }

        return [array_map(function (FieldChange $change) use ($pages, $changes): FieldChange {
            // An order made on a tab that lacks a colleague's Section, or still shows one that is gone, is read against the Sections there are now.
            $now = str_ends_with($change->field, '/$order') ? $this->now($pages, $change)[1] : $change->before;

            return Json::equal($now, $change->before) ? $change : ChangeSet::orderedOnto($change, $now, $changes);
        }, $changes), $problems];
    }

    /**
     * Why an edit of a media file is refused, or null: a set deletes the file whole, or changes its
     * metadata Fields and its version.
     *
     * @return ?array{string, string}
     */
    private function mediaRefusal(bool $deletes, string $field, mixed $after): ?array
    {
        return match (true) {
            $field === '$media' && $after !== null => ['notAField', 'is set to null to delete the file; a new file is uploaded with PUT media'],
            str_starts_with($field, '$') && !in_array($field, ['$media', '$file'], true) => ['notAField', 'is not a Field of a media file'],
            $deletes && $field !== '$media' => ['deletedMedia', 'changes a file that this Change set deletes'],
            default => null,
        };
    }

    /**
     * The source-language value of a media file's Field once $edits apply, which a Translation of it
     * is made from.
     *
     * @param list<Edit> $edits
     */
    private function sourceOf(string $record, string $media, string $field, array $edits): mixed
    {
        $source = $this->schema->sourceLanguage();
        foreach ($edits as $edit) {
            if (($edit['page'] ?? $record) === $media && $edit['field'] === $field && ($edit['lang'] ?? $source) === $source) {
                return $edit['after'];
            }
        }

        return $this->publish->media()->now(new FieldChange($media, $field, null, null, null))[1];
    }

    /**
     * The live Page once the source-language Field changes among $edits apply, which its Translations
     * are made from. An edit that names no Field changes nothing here; it is refused at its own place.
     *
     * @param list<Edit> $edits
     */
    private function withSourceEdits(string $record, array $edits): Page
    {
        $source = $this->schema->sourceLanguage();
        $page = $this->pages()->get($record);
        $changes = [];
        foreach ($edits as $edit) {
            if (($edit['page'] ?? $record) === $record && ($edit['lang'] ?? $source) === $source && !str_starts_with($edit['field'], '$')) {
                $changes[] = new FieldChange($record, $edit['field'], null, null, $edit['after']);
            }
        }
        try {
            return $this->publish->preview($page, $changes);
        } catch (ContentError) {
            return $page;
        }
    }

    /** The hash of $page's source value at a Translation path. A path that names no translatable Field gets the hash of nothing, and Publish's rules refuse it. */
    private function sourceHash(string $path, Page $page): string
    {
        $template = $this->schema->template($page->template);

        return ($template === null ? null : Translations::sourceOf($path, $page, $template, $this->schema)) ?? Translations::source(null);
    }

    /**
     * $edits on a Page the set creates, folded into its `$page` change: each Field and Translation is
     * set on the Page with every Field empty, `$path` places it and `$status` says who sees it. No edits left discard the new Page.
     * An edit of a media file, such as its alt text, stays a change of its own.
     *
     * @param list<FieldChange> $held
     * @param list<Edit> $edits
     * @return array{list<FieldChange>, list<Problem>}
     */
    private function folded(string $page, Page $new, array $held, array $edits): array
    {
        if ($edits === []) {
            return [[], []];
        }
        $source = $this->schema->sourceLanguage();
        $template = $this->schema->template($new->template) ?? throw new ContentError("$page uses the Template $new->template, which the Schema does not declare.");
        $fields = new \stdClass();
        foreach ($template->toDump()['fields'] as $field) {
            $fields->{$field['name']} = null;
        }
        $translations = new \stdClass();
        [$path, $status, $problems] = [null, self::PLAIN_STATUS, self::twice($page, $edits, $source)];
        [$translated, $onFiles] = [[], []];
        foreach ($problems === [] ? $edits : [] as $edit) {
            ['field' => $field, 'lang' => $lang, 'after' => $after] = $edit;
            $at = ['field' => $field] + ($lang === null ? [] : ['lang' => $lang]);
            $on = $edit['page'] ?? $page;
            if ($on !== $page) {
                $onFiles[] = $edit;
                continue;
            }
            if ($field === '$path' && $lang === null) {
                $path = $after;
                continue;
            }
            if ($lang !== null && $lang !== $source) {
                $translated[] = [$lang, $field, $after, $at];
                continue;
            }
            if ($field === Page::STATUS) {
                try {
                    $status = Page::status($after);
                } catch (ContentError $e) {
                    $problems[] = $at + ['code' => 'invalidValue', 'message' => $e->getMessage()];
                }
                continue;
            }
            if (str_starts_with($field, '$')) {
                $problems[] = $at + ['code' => 'notAField', 'message' => 'is not a Field path on a new Page, which its $page change holds whole'];
                continue;
            }
            try {
                $parsed = FieldPath::parse($field);
                if (!property_exists($fields, $parsed->field) && $after !== null && array_key_exists($parsed->field, $new->fields())) {
                    // What the draft holds of a Field an update removed stays until the person has read it.
                    $fields->{$parsed->field} = $after;
                    continue;
                }
                if (!property_exists($fields, $parsed->field)) {
                    throw new ContentError("$parsed->field is not a Field of the Template $template->name");
                }
                $fields->{$parsed->field} = $parsed->write($fields->{$parsed->field}, $after);
            } catch (ContentError $e) {
                $problems[] = ['field' => $field, 'code' => 'unknownField', 'message' => $e->getMessage()];
            }
        }
        if ($path === null && $problems === []) {
            $problems[] = ['field' => '$path', 'code' => 'missingPath', 'message' => 'places the new Page; an autosave of a new Page always sends it'];
        }
        $slug = is_string($path) ? self::lastSegment($path) : null;
        foreach ($translated as [$lang, $field, $after, $at]) {
            if ($after === null) {
                continue;
            }
            $translations->{$lang} ??= new \stdClass();
            $translations->{$lang}->{$field} = $field === UrlTree::SLUG ? self::slugWithSource($after, null, $slug) : $after;
        }
        [$fileChanges, $fileProblems] = $this->stamped($page, $held, $onFiles);
        array_push($problems, ...$fileProblems);
        if ($problems !== []) {
            return [[], $problems];
        }
        $after = (object) ['format' => $new->format, 'id' => $page, 'template' => $new->template, 'status' => $status, 'fields' => $fields];
        $german = Page::fromDecoded($after, "$page \$page");
        foreach (get_object_vars($translations) as $byPath) {
            foreach ($byPath instanceof \stdClass ? get_object_vars($byPath) : [] as $field => $translation) {
                if (Translations::lacksSource($translation)) {
                    $byPath->{$field} = self::madeFrom($translation, $this->sourceHash((string) $field, $german));
                }
            }
        }
        if (get_object_vars($translations) !== []) {
            $after->translations = $translations;
        }

        return [[new FieldChange($page, '$page', null, null, $after), new FieldChange($page, '$path', null, null, $path), ...$fileChanges], []];
    }

    /**
     * What keeps the set's `$path` and `$slug` changes from going live, each with a `code` the panel
     * words for the person: a slug that is no URL segment (`slug`), a path the webspace or a language
     * uses (`reservedPath`) or under the home Page (`underHome`), each reason a move cannot run (TreeChanges),
     * and a URL another Page has (`urlClash`).
     *
     * @param list<FieldChange> $changes
     * @return list<Problem>
     */
    private function treeProblems(array $changes): array
    {
        $problems = [];
        foreach ($changes as $change) {
            if ($change->field === '$path' && is_string($change->after)) {
                $unreachable = Pages::isPath($change->after) ? UrlTree::unreachable($change->after, $this->schema->reservedSlugs()) : 'is not lower-case URL segments joined by /';
                if ($unreachable !== null) {
                    $code = match (true) {
                        !Pages::isPath($change->after) => 'slug',
                        str_starts_with($change->after, 'home/') => 'underHome',
                        default => 'reservedPath',
                    };
                    $problems[] = ['field' => '$path', 'code' => $code, 'message' => $unreachable];
                }
            }
            $slug = $change->field === UrlTree::SLUG && $change->after instanceof \stdClass ? $change->after->value ?? null : null;
            if ($change->field === UrlTree::SLUG && $change->after !== null && !(is_string($slug) && preg_match(UrlTree::SEGMENT, $slug) === 1)) {
                $problems[] = ['field' => UrlTree::SLUG, 'lang' => (string) $change->lang, 'code' => 'slug', 'message' => 'a slug is lower-case letters and digits joined by single hyphens'];
            }
        }
        if ($problems !== []) {
            return $problems;
        }
        try {
            $tree = TreeChanges::of($changes);
        } catch (ContentError $e) {
            return [['field' => '$page', 'code' => 'invalidValue', 'message' => $e->getMessage()]];
        }
        foreach ($tree->conflicts($this->pages()) as $conflict) {
            $reason = $conflict['reason'] ?? 'taken';
            $problems[] = ['field' => $reason === 'hasChildren' ? '$page' : '$path', 'code' => $reason, 'message' => "cannot move: $reason"];
        }
        if ($problems !== []) {
            return $problems;
        }
        foreach ($this->publish->clashesAfter($changes) as $clash) {
            unset($clash['page']);
            $problems[] = ['code' => 'urlClash'] + $clash;
        }

        return $problems;
    }

    private static function madeFrom(mixed $translation, string $source): \stdClass
    {
        return (object) ['value' => $translation instanceof \stdClass ? $translation->value ?? null : null, 'source' => $source];
    }

    /**
     * A slug with a `source`: the one it is sent with, else the one it had, else the hash of the
     * source-language slug. A slug names a Page, so its source is never compared.
     */
    private static function slugWithSource(mixed $after, mixed $before, ?string $slug): mixed
    {
        if (!$after instanceof \stdClass || property_exists($after, 'source')) {
            return $after;
        }

        return self::madeFrom($after, $before instanceof \stdClass && is_string($before->source ?? null) ? $before->source : Translations::source($slug));
    }

    /**
     * The source-language slug the Page has once $edits apply: the last segment of its `$path`.
     *
     * @param list<Edit> $edits
     */
    private function slugOf(string $page, array $edits): ?string
    {
        foreach ($edits as ['field' => $field, 'after' => $after]) {
            if ($field === '$path' && is_string($after)) {
                return self::lastSegment($after);
            }
        }
        $path = $this->pages()->pathOf($page);

        return $path === null ? null : self::lastSegment($path);
    }

    private static function lastSegment(string $path): string
    {
        return substr($path, (int) strrpos("/$path", '/'));
    }

    /**
     * A Field sent twice in one autosave.
     *
     * @param list<Edit> $edits
     * @return list<Problem>
     */
    private static function twice(string $record, array $edits, string $source): array
    {
        [$seen, $problems] = [[], []];
        foreach ($edits as $edit) {
            ['field' => $field, 'lang' => $lang] = $edit;
            $key = self::key($edit['page'] ?? $record, $field, $lang, $source);
            if (isset($seen[$key])) {
                $problems[] = ['field' => $field] + ($lang === null ? [] : ['lang' => $lang]) + ['code' => 'changedTwice', 'message' => 'is changed twice; a Change set holds one change per Field'];
            }
            $seen[$key] = true;
        }

        return $problems;
    }

    /**
     * The path and Page that $set creates for $page, when it does.
     *
     * @return ?array{string, Page}
     */
    public static function newPage(ChangeSet $set, string $page): ?array
    {
        $new = self::newPageIn($set->changes, $page);
        if ($new === null) {
            return null;
        }
        foreach ($set->changes as $change) {
            if ($change->page === $page && $change->field === '$path' && is_string($change->after)) {
                return [$change->after, $new];
            }
        }

        return null;
    }

    /** @param list<FieldChange> $changes */
    private static function newPageIn(array $changes, string $page): ?Page
    {
        foreach ($changes as $change) {
            if ($change->page === $page && $change->field === '$page' && $change->before === null && $change->after !== null) {
                return Page::fromDecoded($change->after, "$page \$page");
            }
        }

        return null;
    }


    /** One Field change per (record, field, lang), where the source language and no language are the same. */
    private static function key(string $record, string $field, ?string $lang, string $source): string
    {
        return "$record " . ($lang ?? $source) . " $field";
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
