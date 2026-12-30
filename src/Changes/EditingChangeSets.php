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
 * a new version (`$file`), or its deletion (`$media` to null).
 *
 * **A draft changes one record,** and a person has one of each. What they write on a Page about a file it shows, such
 * as the description of a photo in its gallery, goes into their draft of that file, the one the library shows as
 * well. So there is one place for it, whatever becomes of the Page's draft, and what no step here thinks of stays a
 * draft of the file: neither lost nor online. The one thing a Page's set says about files is that those which only it
 * used go together with it when it is deleted.
 *
 * The panel sees a Page's draft together with those of the files it shows (of()), while they change nothing but
 * Fields: a new version goes online at the file, where it shows on which Pages. Three steps take a draft out of the
 * person's hands, and all three take the whole of it as one set: publishing, scheduling and discarding. Two bring a
 * set back, taking it back from the schedule and restoring it, and both give each record its draft again (apart()).
 *
 * Whatever acts on a draft names what its tab builds on (Seen, isAsSeen()): the first part's ID and `rev`, or none
 * and 0 where there was no draft, and for the further parts either what the form holds of them or the `rev` of each.
 * Anything else is stale. So a second tab never overwrites what the first saved since, not even in a new set after
 * the first tab published the one both had open, and nothing goes online, into the schedule or into the trash but
 * what the form held. What a Page's autosave says about a file is set in the draft of the file and leaves the rest of
 * it: the panel sends what the person changed there since it last heard.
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
 * @phpstan-type Seen array{?string, int, array<string, int>, ?list<Edit>}
 * @phpstan-type Resolution array{page: string, field: string, lang: ?string, keep: 'theirs'|'mine', now: mixed}
 * @phpstan-type Moved array{page: string, field: string, lang?: string, now: mixed}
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

    /** $author's draft of the record $record alone, a Page or a media file, if there is one. */
    public function own(string $author, string $record): ?ChangeSet
    {
        return self::among($this->pending(), $author, $record);
    }

    /**
     * $author's draft of $record as the panel shows it, under the ID and `rev` of the first of its parts(): for a Page,
     * also what they have open about the files it shows.
     */
    public function of(string $author, string $record): ?ChangeSet
    {
        return self::whole($this->parts($author, $record));
    }

    /** $author's draft of the Page $page as whoever has a link to it sees it: without what they wrote on a file that they may not change any more. */
    public function linked(string $author, string $page): ?ChangeSet
    {
        $parts = $this->parts($author, $page);
        $access = $this->publish->accessOf($author);

        return self::whole(array_values(array_filter($parts, static fn (ChangeSet $part): bool => $part->record() === $page || $access?->covers($part->changes) !== false)));
    }

    /**
     * The drafts of $author's that make up their draft of $record: that of the record, and for a Page those of the
     * files it shows as that draft has it (goesWithAPage()). A file that a colleague took off the Page is not among
     * them any more, and neither is one whose new version waits.
     *
     * @return list<ChangeSet> that of the record first, then by the files' IDs
     */
    private function parts(string $author, string $record): array
    {
        $sets = $this->pending();
        $own = self::among($sets, $author, $record);
        $parts = $own === null ? [] : [$own];
        foreach ($this->shownBy($record, $own->changes ?? []) as $file) {
            $ofFile = self::among($sets, $author, $file);
            if ($ofFile !== null && $this->goesWithAPage($ofFile)) {
                $parts[] = $ofFile;
            }
        }

        return $parts;
    }

    /**
     * Whether a draft of a file is part of the draft of a Page that shows the file: while it changes nothing but
     * Fields, and holds nothing that an update of the Site removed. Anything else is settled at the file, where the
     * person sees all of it, and until then no Page says anything about the file.
     */
    private function goesWithAPage(ChangeSet $ofFile): bool
    {
        return $ofFile->changesFieldsOnly() && $this->publish->lost($ofFile->changes) === [];
    }

    /**
     * Whether $now, the draft of $record or null for none, is what a tab builds on. It is told by the ID and `rev` of
     * its first part. Of what it says about files, a tab that is about to put it online, into the schedule or into the
     * trash says what its form holds: the same places with the same `after`, so that nothing goes there which the
     * person did not have before them, whatever the panel heard of meanwhile. An autosave, and a panel that sends no
     * such list, names the `rev` of each further draft instead, and one that names none saw none.
     *
     * @param Seen $seen
     */
    public function isAsSeen(?ChangeSet $now, string $record, array $seen): bool
    {
        if (!ChangeSet::isAsSeen($now, $seen[0], $seen[1])) {
            return false;
        }
        if ($seen[3] === null) {
            return ($now->with ?? []) == $seen[2];
        }
        $about = static fn (FieldChange $change): bool => $change->page !== $record;
        $held = array_values(array_filter(array_map(static fn (array $edit): FieldChange => new FieldChange($edit['page'] ?? $record, $edit['field'], $edit['lang'], null, $edit['after']), $seen[3]), $about));
        $after = static fn (array $change): mixed => $change['after'];

        return Json::equal(array_map($after, $this->byAddress($held)), array_map($after, $this->byAddress(array_values(array_filter($now->changes ?? [], $about)))));
    }

    /** @param list<ChangeSet> $sets */
    private static function among(array $sets, string $author, string $record): ?ChangeSet
    {
        foreach ($sets as $set) {
            if ($set->isEditingOf($author, $record)) {
                return $set;
            }
        }

        return null;
    }

    private static function recordOf(ChangeSet $set): string
    {
        return (string) $set->record();
    }

    /** @param list<ChangeSet> $parts */
    private static function whole(array $parts): ?ChangeSet
    {
        return $parts === [] ? null : $parts[0]->joinedWith(array_slice($parts, 1));
    }

    /**
     * The files the Page $page shows once $changes of a draft of it apply, by their IDs. A Page that goes shows none.
     *
     * @param list<FieldChange> $changes
     * @return list<string>
     */
    private function shownBy(string $page, array $changes): array
    {
        $pages = $this->pages();
        $goes = array_filter($changes, static fn (FieldChange $change): bool => $change->page === $page && $change->field === '$page' && $change->after === null) !== [];
        $shown = match (true) {
            Ids::isMedia($page) || $goes => null,
            self::newPageIn($changes, $page) !== null => self::newPageIn($changes, $page),
            $pages->pathOf($page) === null => null,
            default => $this->publish->preview($pages->get($page), $changes),
        };
        $files = $shown === null ? [] : array_map(strval(...), array_keys(Uses::inPage($shown)));
        sort($files);

        return $files;
    }

    /**
     * The Page as $author's editing set for it would publish it, applied in memory: a Page the set
     * creates as its `$page` change holds it, a live one with the set's changes applied, and a live
     * one the set deletes as it is. Null when there is no such Page.
     */
    public function preview(string $author, string $page): ?Page
    {
        $set = $this->own($author, $page);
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

        return $this->publish->hold(fn (): array => $this->saved($author, $page, $edits, [$start]));
    }

    /**
     * Replaces the changes of $author's editing Change set for $page with $edits, under the Site lock.
     *
     * A tab that closes while its autosave is still on the way sends its last edits at once, without
     * waiting for that autosave's `rev`. It names the edits of the autosave in flight as $inFlight,
     * and the server takes it on top of that autosave too, whichever of the two arrives first: the
     * autosave that arrives second is then stale.
     *
     * @param Seen $seen the draft the autosave builds on
     * @param list<Edit> $edits every Field change the editor holds for the Page
     * @param ?list<Edit> $inFlight the edits of the autosave at that `rev` still on its way, if any
     * @return Saved
     */
    public function save(string $author, string $page, array $seen, array $edits, ?array $inFlight = null): array
    {
        return $this->publish->hold(function () use ($author, $page, $seen, $edits, $inFlight): array {
            $now = $this->of($author, $page);
            // The autosave in flight edits the set at hand, empties it, or starts one the tab has no ID of yet.
            $canHoldIt = $inFlight !== null && ($now === null || $seen[0] === null || $now->id === $seen[0]);
            if (!$this->isAsSeen($now, $page, $seen) && !($canHoldIt && $this->holds($author, $page, $inFlight, $seen[2]))) {
                return ['result' => 'stale', 'changeSet' => $now];
            }

            return $this->saved($author, $page, $edits);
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
     * @return list<Moved>
     */
    public function moved(ChangeSet $set): array
    {
        $pages = $this->pages();
        $moved = [];
        foreach ($set->changes as $change) {
            try {
                [$there, $now] = $this->now($pages, $change);
            } catch (ContentError) {
                [$there, $now] = [false, null];
            }
            if (!$there || !Json::equal($now, $change->before)) {
                $moved[] = ['page' => $change->page, 'field' => $change->field] + ($change->lang === null ? [] : ['lang' => $change->lang]) + ['now' => $now];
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
     * Resolves each Field of $author's draft of $page that moved on the live Site, under the
     * Site lock: keeping theirs drops the Field from the draft, keeping mine takes the live value as its
     * new `before`. A set left with no change is deleted. Like an autosave, it moves `rev` on
     * and makes a conflicted set editing again. When a live value moved again since the person chose, nothing
     * is resolved: the set is `movedAgain`.
     *
     * Who lets go of their photo for a colleague's keeps what they wrote about theirs, where it always was: in their
     * draft of that file, which the Page shows no more. `aside` names those files.
     *
     * @param Seen $was the draft as the person saw it
     * @param list<Resolution> $resolutions
     * @return array{result: 'saved'|'stale'|'movedAgain', changeSet: ?ChangeSet, aside?: list<string>}
     */
    public function resolve(string $author, string $page, array $was, array $resolutions): array
    {
        return $this->publish->hold(function () use ($author, $page, $was, $resolutions): array {
            $parts = $this->parts($author, $page);
            $seen = self::whole($parts);
            if ($seen === null || !$this->isAsSeen($seen, $page, $was)) {
                return ['result' => 'stale', 'changeSet' => $seen];
            }
            [$put, $drop, $answered] = [[], [], 0];
            foreach ($parts as $i => $part) {
                $about = array_values(array_filter($resolutions, static fn (array $resolution): bool => in_array($resolution['page'], array_column($part->changes, 'page'), true)));
                $resolved = $part->resolved($this->moved($part), $about, $this->schema->sourceLanguage());
                if ($resolved === null) {
                    return ['result' => 'movedAgain', 'changeSet' => $seen];
                }
                $answered += count($about);
                if ($resolved->changes === []) {
                    $drop[] = $part->id;
                } elseif ($i === 0 || $about !== []) {
                    $put[] = $part->edited($resolved->changes, TestHooks::now());
                }
            }
            if ($answered < count($resolutions)) {
                // One is about a file the draft holds no more.
                return ['result' => 'movedAgain', 'changeSet' => $seen];
            }
            $this->puts($put, $drop);
            $after = $this->parts($author, $page);
            $kept = array_filter($parts, static fn (ChangeSet $part): bool => !in_array($part->id, $drop, true));
            $aside = array_values(array_diff(array_map(self::recordOf(...), $kept), array_map(self::recordOf(...), $after), [$page]));

            return ['result' => 'saved', 'changeSet' => self::whole($after)] + ($aside === [] ? [] : ['aside' => $aside]);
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

    /** The record of the draft $id that $by took over from a colleague, which stays for RECORD_DAYS. */
    public function taken(string $id, string $by): ?ChangeSet
    {
        $set = $this->pendingSet($id);

        return $set !== null && $set->wasTaken() && $set->rejectedBy() === $by ? $set : null;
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
     * Discards $author's draft of $record as they saw it, as one set. Its record stays for RECORD_DAYS, and restore()
     * brings it back whole, a new Page and what conflicts in it included. Asked again after a lost answer, it says the same.
     *
     * @param Seen $seen
     * @return array{result: 'discarded', id: string}|array{result: 'stale', changeSet: ?ChangeSet}
     */
    public function discard(string $author, string $record, array $seen): array
    {
        return $this->publish->hold(function () use ($author, $record, $seen): array {
            $set = $this->of($author, $record);
            if ($set === null || !$this->isAsSeen($set, $record, $seen)) {
                $dropped = $seen[0] === null ? null : $this->pendingSet($seen[0]);

                return $dropped !== null && $dropped->isDroppedBy($author) && $dropped->rev === $seen[1]
                    ? ['result' => 'discarded', 'id' => $dropped->id]
                    : ['result' => 'stale', 'changeSet' => $set];
            }
            $this->leaves($author, $record, $set->droppedByAuthor(TestHooks::now()));

            return ['result' => 'discarded', 'id' => $set->id];
        });
    }

    /**
     * Makes the set $id that $author discarded their drafts again. When it is one already, all is well.
     *
     * @param ?int $rev the `rev` it was discarded at, as the person saw it: one that came back and was discarded again
     *     since is another, which a request from before does not bring back
     * @return array{result: 'restored'|'unknown'|'draftExists'}
     */
    public function restore(string $author, string $id, ?int $rev = null): array
    {
        return $this->publish->hold(function () use ($author, $id, $rev): array {
            $set = $this->pendingSet($id);
            if ($set !== null && $set->isEditingOf($author, (string) $set->record())) {
                return ['result' => 'restored'];
            }
            if ($set === null || !$set->isDroppedBy($author) || ($rev !== null && $set->rev !== $rev)) {
                return ['result' => 'unknown'];
            }
            $drafts = $this->apart($set->edited($set->changes, TestHooks::now()));
            if ($drafts === null) {
                return ['result' => 'draftExists'];
            }
            // What the person wrote on a file that is closed to them by now comes back too, for the panel to show them once
            // more. It goes no further, so it needs no right to.
            $access = $this->publish->accessOf($author);
            foreach ($drafts as $draft) {
                if (!Ids::isMedia((string) $draft->record()) || $draft->record() === $set->record() || $access?->covers($draft->changes) !== false) {
                    $this->publish->demand($draft->changes);
                }
            }
            $this->pending->together($drafts);

            return ['result' => 'restored'];
        });
    }

    /**
     * Takes $author's draft of $record out of their hands as $as, which it is from now on: scheduled or discarded. What
     * they have open about the files a Page shows is part of it (of()), so those drafts go in the same step. Call it
     * under the Site lock.
     */
    public function leaves(string $author, string $record, ChangeSet $as): void
    {
        $this->puts([$as], array_values(array_diff(array_column($this->parts($author, $record), 'id'), [$as->id])));
    }

    /**
     * $author's draft of $record to put online as one entry of the Change log, as they saw it. When it can't go
     * online, every draft is as it was.
     *
     * @param Seen $seen
     * @return Together|array{result: 'missing', id: string}|array{result: 'stale', id: string, rev: ?int}
     */
    public function toPublish(string $author, string $record, array $seen): Together|array
    {
        $parts = $this->parts($author, $record);
        $set = self::whole($parts);
        if ($set === null) {
            return ['result' => 'missing', 'id' => (string) $seen[0]];
        }
        if (!$this->isAsSeen($set, $record, $seen)) {
            return ['result' => 'stale', 'id' => $set->id, 'rev' => $set->rev];
        }

        // What an earlier Publish found conflicted is asked for again now, and held against the Site as it is now.
        return new Together($set->status === 'conflicted' ? $set->edited($set->changes, TestHooks::now()) : $set, was: $parts[0], drop: array_column(array_slice($parts, 1), 'id'), mayWait: false);
    }

    /**
     * $set, which is to be its author's draft again, as a draft of each record it changes: that of its own record
     * under its ID, so whoever asks again finds it.
     *
     * @return ?list<ChangeSet> null when its author has a draft of one of them already, which neither takes the place of
     */
    public function apart(ChangeSet $set): ?array
    {
        $drafts = [];
        foreach ($set->byRecord() as $record => $changes) {
            if ($this->own($set->author, (string) $record) !== null) {
                return null;
            }
            $drafts[] = $drafts === [] ? $set->withChanges($changes) : $set->leftWith(Ids::newChangeSet(), $changes);
        }

        return $drafts;
    }

    /**
     * $offline, which takes $page off the Website, and with it $author's draft of the Page once it is: the draft reads
     * its change of the Status against `draft`, so it says what the Page is to be once it is back, and nothing when
     * that was to go offline. Call it under the Site lock.
     */
    public function withOffline(ChangeSet $offline, string $author, string $page): Together
    {
        $set = $this->own($author, $page);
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
        return $this->ended(static fn (ChangeSet $set): bool => $set->isDroppedBy($author));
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
     * Whether $author's drafts are what saving $inFlight on top of what the tab knew leaves, so the autosave in flight
     * already arrived and nothing else did: every Field it sends is held with that value, the draft of the record
     * holds no other, and each further draft that it did not write is at the `rev` the tab named ($with). A set it
     * emptied is gone.
     *
     * @param list<Edit> $inFlight
     * @param array<string, int> $with
     */
    private function holds(string $author, string $page, array $inFlight, array $with): bool
    {
        $written = [$page => true] + array_fill_keys(array_filter(array_column($inFlight, 'page'), is_string(...)), true);
        foreach ($this->parts($author, $page) as $part) {
            if (!isset($written[self::recordOf($part)]) && ($with[$part->id] ?? null) !== $part->rev) {
                return false;
            }
        }
        [$drafts, $problems] = $this->planned($author, $page, $inFlight, $this->own($author, $page)->changes ?? []);
        foreach ($problems === [] ? $drafts : [] as [$set, $changes]) {
            if (!Json::equal($this->byAddress($changes), $this->byAddress($set->changes ?? []))) {
                return false;
            }
        }

        return $problems === [];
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
     * What $edits make of $author's drafts: of the record $page, whose changes they take the place of, and of each file
     * a Page's autosave names besides, where they are set and the rest of that draft stays.
     *
     * @param list<Edit> $edits
     * @param list<FieldChange> $start the start of a new Page's set
     * @return array{array<string, array{?ChangeSet, list<FieldChange>}>, list<Problem>} by record: the draft now, and the changes it is to hold
     */
    private function planned(string $author, string $page, array $edits, array $start): array
    {
        $sets = $this->pending();
        $source = $this->schema->sourceLanguage();
        $set = self::among($sets, $author, $page);
        $held = $set->changes ?? $start;
        $goes = array_filter($edits, static fn (array $edit): bool => ($edit['page'] ?? $page) === $page && $edit['field'] === '$page' && $edit['after'] === null) !== [];
        $byRecord = [$page => []];
        foreach ($edits as $edit) {
            $on = $edit['page'] ?? $page;
            // A Page that goes takes the files along that only it used, as one decision.
            $byRecord[$on === $page || Ids::isMedia($page) || !Ids::isMedia($on) || ($goes && $edit['field'] === '$media') ? $page : $on][] = $edit;
        }
        $new = self::newPageIn($held, $page);
        [$changes, $problems] = $new === null ? $this->stamped($page, $held, $byRecord[$page]) : $this->folded($page, $new, $byRecord[$page]);
        usort($changes, static fn (FieldChange $a, FieldChange $b): int => ($a->page !== $page) <=> ($b->page !== $page));
        $drafts = [$page => [$set, $changes]];
        foreach (array_diff_key($byRecord, [$page => true]) as $file => $onFile) {
            $ofFile = self::among($sets, $author, (string) $file);
            $sent = array_map(static fn (array $edit): string => self::key((string) $file, $edit['field'], $edit['lang'], $source), $onFile);
            $stays = array_values(array_filter($ofFile->changes ?? [], static fn (FieldChange $change): bool => !in_array(self::key($change->page, $change->field, $change->lang, $source), $sent, true)));
            [$said, $more] = match (true) {
                array_filter($onFile, static fn (array $edit): bool => str_starts_with($edit['field'], '$')) !== [] => [[], [['field' => '$file', 'code' => 'otherRecord', 'message' => 'is replaced or deleted in its own Change set, or deleted together with the Page that alone used it']]],
                $ofFile !== null && !$this->goesWithAPage($ofFile) => [[], [['field' => $onFile[0]['field'], 'code' => 'fileWaits', 'message' => 'is of a file whose own draft is settled first, where the file is: it holds a new version, or what an update removed']]],
                default => $this->stamped((string) $file, $ofFile->changes ?? [], array_map(static fn (array $edit): array => ['page' => null] + $edit, $onFile)),
            };
            array_push($problems, ...array_map(static fn (array $problem): array => ['page' => (string) $file] + $problem, $more));
            $drafts[(string) $file] = [$ofFile, [...$stays, ...$said]];
        }

        return [$drafts, $problems];
    }

    /**
     * Writes what $edits make of $author's drafts (planned()), once they are sound. Runs under the Site lock.
     *
     * @param list<Edit> $edits
     * @param list<FieldChange> $start the start of a new Page's set
     * @return Saved
     */
    private function saved(string $author, string $page, array $edits, array $start = []): array
    {
        [$drafts, $problems] = $this->planned($author, $page, $edits, $start);
        $held = array_merge($start, ...array_map(static fn (array $draft): array => $draft[0]->changes ?? [], array_values($drafts)));
        $changes = $drafts[$page][1];
        $isNew = self::newPageIn($changes, $page) !== null;
        if ($problems === []) {
            $problems = $this->treeProblems($changes);
        }
        if ($problems === []) {
            // What the Page goes online with: the files it then shows, as their drafts are once this is saved.
            $with = [];
            foreach ($this->shownBy($page, $changes) as $file) {
                $with[$file] = $drafts[$file][1] ?? $this->own($author, $file)->changes ?? [];
            }
            $all = array_merge($changes, ...array_values(array_map(static fn (array $draft): array => $draft[1], array_diff_key($drafts, [$page => true])) + $with));
            // What is wrong with a draft this autosave doesn't write is told where that is written.
            $own = array_map(strval(...), array_keys($drafts));
            // What someone typed in a Field an update removed or changed since never goes live. The set keeps it all the
            // same, for a browser that can keep nothing itself, until the person has read it, and the rest is saved.
            $known = null;
            foreach ($this->publish->problemsOf([...$all, ...$this->arriving($author)]) as $problem) {
                if (!in_array($problem['page'], $own, true)) {
                    continue;
                }
                if (in_array(self::told($problem), $known ??= $this->knownProblems($held), true)) {
                    continue;
                }
                // A new Page fills up over many autosaves. Publish still refuses it while a required Field is empty.
                if (!$isNew || $problem['message'] !== Field::REQUIRED) {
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
        [$put, $drop] = [[], []];
        foreach ($drafts as $record => [$set, $next]) {
            // What a Page's autosave says again about a file leaves that draft as it is, for a tab that is open on it.
            if ($record !== $page && Json::equal($this->byAddress($next), $this->byAddress($set->changes ?? []))) {
                continue;
            }
            if ($next !== []) {
                $put[] = $this->setWith($author, $set, $next);
            } elseif ($set !== null) {
                $drop[] = $set->id;
            }
        }
        $this->puts($put, $drop);

        return ['result' => 'saved', 'changeSet' => $this->of($author, $page)];
    }

    /**
     * Writes $author's draft $set with $changes in place of its own, or a fresh one, or deletes it when there are none.
     *
     * @param list<FieldChange> $changes
     * @param ?array{string, string} $done the upload that this is the end of (Pending::together())
     */
    private function write(string $author, ?ChangeSet $set, array $changes, ?array $done = null): void
    {
        $this->puts($changes === [] ? [] : [$this->setWith($author, $set, $changes)], $changes === [] && $set !== null ? [$set->id] : [], $done);
    }

    /**
     * The one way what a person does to their drafts is written, as one step: first it asks whether they may change
     * what each set holds that is theirs from then on (Publish::demand()), so no step here can forget to. A set
     * they give up asks nothing.
     *
     * @param list<ChangeSet> $put
     * @param list<string> $drop IDs
     * @param ?array{string, string} $done the upload that this is the end of (Pending::together())
     */
    private function puts(array $put, array $drop = [], ?array $done = null): void
    {
        foreach ($put as $set) {
            if ($set->status !== 'rejected') {
                $this->publish->demand($set->changes);
            }
        }
        $this->pending->together($put, $drop, done: $done);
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
     * @param ?string $upload the key of the upload that brought it, which is done with this and never chooses again (Receipts)
     * @return 'draft'|'same'|'gone' `same`: the version is online; `gone`: the file was deleted meanwhile
     */
    public function exchange(string $author, string $id, array $version, ?string $upload = null): string
    {
        return $this->publish->hold(function () use ($author, $id, $version, $upload): string {
            $live = $this->publish->media()->library([])->get($id);
            if ($live === null) {
                return 'gone';
            }
            $set = $this->own($author, $id);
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
            $this->write($author, $set, $changes, $upload === null ? null : [$upload, $author]);

            return $isOnline ? 'same' : 'draft';
        });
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
                $on !== $record && ($media || !Ids::isMedia($on)) => ['otherRecord', 'is on another record; a Change set edits one Page or file'],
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
     *
     * @param list<Edit> $edits
     * @return array{list<FieldChange>, list<Problem>}
     */
    private function folded(string $page, Page $new, array $edits): array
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
        $translated = [];
        foreach ($problems === [] ? $edits : [] as $edit) {
            ['field' => $field, 'lang' => $lang, 'after' => $after] = $edit;
            $at = ['field' => $field] + ($lang === null ? [] : ['lang' => $lang]);
            if (($edit['page'] ?? $page) !== $page) {
                $problems[] = ['page' => (string) ($edit['page'] ?? $page)] + $at + ['code' => 'otherRecord', 'message' => 'is on another record; a Change set edits one Page or file'];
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

        return [[new FieldChange($page, '$page', null, null, $after), new FieldChange($page, '$path', null, null, $path)], []];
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
