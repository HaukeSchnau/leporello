<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\AtomicFiles;
use Leporello\Backup\Snapshots;
use Leporello\Content\FieldPath;
use Leporello\Content\Ids;
use Leporello\Content\Page;
use Leporello\Content\Pages;
use Leporello\Content\StampTranslations;
use Leporello\Content\Translations;
use Leporello\ContentError;
use Leporello\Json;
use Leporello\Media\Library;
use Leporello\Media\Uses;
use Leporello\Render\HtmlCache;
use Leporello\Render\UrlState;
use Leporello\Render\UrlTree;
use Leporello\Schema\Field;
use Leporello\Schema\Fields;
use Leporello\Schema\File;
use Leporello\Schema\Image;
use Leporello\Schema\Sections;
use Leporello\Schema\Site;
use Leporello\Schema\Template;
use Leporello\Search\SearchIndex;
use Leporello\SiteFiles;
use Leporello\TestHooks;
use Leporello\Users\Access;
use Leporello\Users\NotYours;

/**
 * Applies a pending Change set to the live Site. The panel button, accepting a Proposal, the
 * scheduler and the wake-up all go through this one function. On a webspace it also lets go of
 * the cached Pages that show what it touched.
 *
 * It is a journal: the exclusive create of the seq file makes a Change set live, and deleting its
 * pending file marks it finished. A Publish that dies in between leaves the head half-applied,
 * and the next lock holder finishes it before anything else.
 *
 * @phpstan-import-type Conflict from TreeChanges
 * @phpstan-import-type Use from Uses
 * @phpstan-type Refusal array{result: 'conflicted', id: string, conflicts: list<Conflict>}
 *     |array{result: 'invalid', id: string, problems: list<Problem>}
 *     |array{result: 'format-mismatch', id: string, needs: int, site: int, changeSet: int}
 * @phpstan-import-type Answer from StampTranslations as StampAnswer
 * @phpstan-type Answer array{result: 'live'|'already', id: string, seq: int}
 *     |array{result: 'missing', id: string}
 *     |array{result: 'stale', id: string, rev: ?int}
 *     |Refusal
 * @phpstan-type Problem array{page: string, field?: string, lang?: string, code: string, message: string, uses?: list<Use>}
 */
final readonly class Publish
{
    private string $changes;
    private AtomicFiles $files;
    private Pages $pages;
    private ChangeLog $log;
    private Schedule $schedule;
    private MediaChanges $media;
    private Uses $uses;
    private Pending $pending;

    /**
     * @param string $content the Site's `content/` folder
     * @param ?\Closure(\Closure(): void): void $later runs the build of the search index, for a caller that answers first
     * @param ?Access $access what the person it publishes for may change, null when it publishes for nobody who is there
     * @param ?\Closure(string): ?Access $accessOf what the person behind an author may change now, null for what no person did
     * @param ?string $as the ID that a person's press gave the set it makes (newId())
     */
    public function __construct(private string $content, private Site $schema, private SiteLock $lock, private ?HtmlCache $cache = null, private ?SearchIndex $search = null, bool $writes = true, private ?\Closure $later = null, private ?Access $access = null, private ?\Closure $accessOf = null, private ?string $as = null)
    {
        $this->changes = "$content/.changes";
        $this->files = new AtomicFiles("$this->changes/tmp");
        $this->pages = new Pages($content, $this->files);
        foreach ($writes ? ['pending', 'log', 'tmp'] : [] as $folder) {
            $path = "$this->changes/$folder";
            if (!is_dir($path) && !mkdir($path, 0777, true) && !is_dir($path)) {
                throw new \RuntimeException("Could not create $path.");
            }
        }
        $this->log = new ChangeLog("$this->changes/log", $this->files);
        $this->pending = new Pending($this->changes, $this->files, $this->log, $schema->sourceLanguage());
        $this->schedule = new Schedule("$this->changes/pending", $schema->sourceLanguage());
        $this->media = new MediaChanges(new Library(dirname($content) . '/media', $this->files), $schema);
        $this->uses = new Uses($content, $this->files);
    }

    /**
     * Gives each Translation without a `source` the hash of its source text now (StampTranslations). It writes
     * hand edits, as an import does, and no Change set: `adopt` records them.
     *
     * @return StampAnswer
     */
    public function stampTranslations(): array
    {
        return $this->hold(fn (): array => (new StampTranslations($this->pages, new Library(dirname($this->content) . '/media', $this->files), $this->schema))());
    }

    /** The Change sets that are not live. */
    public function pending(): Pending
    {
        return $this->pending;
    }

    /** The media changes of a Change set, against the library this Publish writes. */
    public function media(): MediaChanges
    {
        return $this->media;
    }

    /**
     * The Publish of the Site's live Content, which lets go of the cached Pages it touches when the Site has
     * an HTML cache, and rebuilds the search index.
     *
     * @param ?\Closure(\Closure(): void): void $later runs the build of the search index, for a caller that answers first
     */
    public static function of(SiteFiles $site, Site $schema, ?\Closure $later = null): self
    {
        return new self($site->content, $schema, SiteLock::of($site), HtmlCache::of($site), new SearchIndex($site), later: $later, access: $site->access, accessOf: static fn (string $author): ?Access => Access::behind($site, $author), as: $site->as);
    }

    /** For a caller that only asks, such as lost(): it creates no folder, so it works on Content nobody may write to. */
    public static function reading(SiteFiles $site, Site $schema): self
    {
        return new self($site->content, $schema, SiteLock::of($site), writes: false);
    }

    /**
     * Stops whoever is about to write $changes, to `pending/` or the log, unless the person they do it for may make
     * them. Call it under the Site lock, before the first write.
     *
     * @param list<FieldChange> $changes
     * @throws NotYours
     */
    public function demand(array $changes): void
    {
        $this->access?->demand($changes);
    }

    /** Whether $set would be held back at its time: whoever approved it may not change all of it any more. */
    public function holdsBack(ChangeSet $set): bool
    {
        return $set->isHeldBack() || $this->approverOf($set)?->covers($set->changes) === false;
    }

    /** Who answers for $set: who approved it, or, for the end of a planned change, who approved that change. */
    public function answersFor(ChangeSet $set): string
    {
        $planned = $set->isScheduledRevert() && $set->approvedBy() === null ? $this->log->seqOf((string) $set->reverts()) : null;

        return ($planned === null ? null : $this->log->changeSet($planned)?->answersFor()) ?? $set->answersFor();
    }

    private function approverOf(ChangeSet $set): ?Access
    {
        return $this->accessOf($this->answersFor($set));
    }

    /** What the person behind $author may change now, null for what no person did, and for a caller that only asks. */
    public function accessOf(string $author): ?Access
    {
        return $this->accessOf === null ? null : ($this->accessOf)($author);
    }

    /**
     * @param ?int $rev for an editing Change set, the autosave the editor saw: any other is `stale`, and nothing applies
     * @return Answer
     */
    public function __invoke(string $id, ?int $rev = null): array
    {
        return $this->hold(fn (): array => $this->locked($id, $rev));
    }

    /**
     * Accepts the Proposal $id on behalf of $by: approves it, so its log entry names who did, then
     * publishes it, unless its `publishAt` is still to come and the schedule publishes it then. A
     * Proposal that is invalid, or of another content format, stays as it was. A conflicted one stays
     * conflicted, for a person to resolve, and one with a `publishAt` to come is found conflicted now
     * rather than then. Accepting it again as the same $by changes nothing.
     *
     * A person accepts with the $hash of what they reviewed (ChangeSet::hash()). The set it is checked
     * against is the very one approved, under one hold of the Site lock, so a Proposal revised since is
     * `revised` and stays as it is. A person may also accept a conflicted one, which checks it again.
     *
     * @return Answer|array{result: 'approved', id: string}|array{result: 'not-proposed', id: string, status: string}|array{result: 'revised', id: string}
     */
    public function accept(string $id, string $by, ?string $hash = null): array
    {
        return $this->hold(function () use ($id, $by, $hash): array {
            $pending = "$this->changes/pending/$id.json";
            $json = @file_get_contents($pending);
            if ($json === false) {
                return $this->locked($id);
            }
            $proposal = ChangeSet::fromJson($json, "pending/$id.json", $this->schema->sourceLanguage());
            if ($hash !== null && !hash_equals($proposal->hash(), $hash)) {
                return ['result' => 'revised', 'id' => $id];
            }
            $waits = $proposal->status === 'proposed' || ($hash !== null && $proposal->status === 'conflicted');
            if (!$waits && !($proposal->status === 'approved' && $proposal->approvedBy() === $by)) {
                return ['result' => 'not-proposed', 'id' => $id, 'status' => $proposal->status];
            }
            $publishAt = $proposal->publishAt();

            return $this->onTheSpot(new Together($proposal->approved($by), was: $proposal), checkOnly: $publishAt !== null && strtotime($publishAt) > TestHooks::time());
        });
    }

    /**
     * Publishes a Change set made on the spot by $author, such as a CLI import. It goes through a pending
     * file like any other, so a crash after it went live is finished by the next lock holder. A set that
     * cannot go live, or whose write fails before it is, leaves no pending file behind.
     *
     * @param list<FieldChange> $changes
     * @return Answer
     */
    public function now(array $changes, string $author): array
    {
        return $this->hold(function () use ($changes, $author): array {
            $set = ChangeSet::editing($this->newId(), ChangeSet::siteFormat($this->changes), $author, TestHooks::now(), $this->log->head(), $changes);

            return $this->onTheSpot(new Together($set), mayWait: false);
        });
    }

    /**
     * The ID for the Change set that a person's press makes on the spot. The panel names it when the person presses,
     * so the same request, arriving again however late, makes the same set, which madeBefore() then finds.
     */
    public function newId(): string
    {
        return $this->as ?? Ids::newChangeSet();
    }

    /**
     * What the press that named the set $id made when it arrived before, under the Site lock: the set as it waits, or as
     * it is in the log with its seq. It may be a colleague's by now, who took it back from the schedule. Null for an ID
     * no press named, or one that arrives the first time.
     *
     * @return ?array{ChangeSet, ?int}
     * @throws PressAgain when the log was pruned up to the time of the press, so it can't say
     */
    public function madeBefore(string $id): ?array
    {
        if ($id !== $this->as) {
            return null;
        }
        // An ID holds the time of the press, give or take a day (PanelApi), so nothing went live under it before that.
        $since = gmdate('Y-m-d\TH:i:s\Z', Ids::madeAt($id) - 86400);
        $seq = $this->log->seqOf($id, $since);
        $set = $seq === null ? $this->pending->get($id) : $this->log->changeSet($seq);
        $oldest = $this->log->oldest();
        if ($set === null && $oldest > 1 && $this->log->changeSet($oldest)?->appliedAt > $since) {
            throw new PressAgain("The log no longer reaches back to the press $id.");
        }

        return $set === null ? null : [$set, $seq];
    }

    /**
     * Publishes the set of $what, and with it does what else belongs to that. A set that can't go live leaves
     * everything as it was, also when the process dies on the way (Pending).
     *
     * @param bool $mayWait whether a set that conflicts stays pending for a person to resolve
     * @return ($checkOnly is true ? Answer|array{result: 'approved', id: string} : Answer)
     */
    private function onTheSpot(Together $what, bool $mayWait = true, bool $checkOnly = false): array
    {
        $this->demand($what->set->changes);
        $before = $this->madeBefore($what->set->id);
        if ($before !== null && $before[0]->author !== $what->set->author && $before[1] === null) {
            throw new NotYours("The Change set {$what->set->id} is not {$what->set->author}'s to make.");
        }
        if ($before !== null) {
            // The press arrived before: it is that entry, whatever happened to it since. Another press made something else under that ID, which stays.
            return isset($before[1]) && $before[0]->changes == $what->set->changes ? ['result' => 'already', 'id' => $what->set->id, 'seq' => $before[1]] : ['result' => 'conflicted', 'id' => $what->set->id, 'conflicts' => []];
        }
        $this->pending->publishes($what->set, $what->was, $what->put, $what->drop);
        try {
            $answer = $this->locked($what->set->id, checkOnly: $checkOnly);
        } catch (\Throwable $e) {
            $this->pending->ends(false);
            throw $e;
        }
        $this->pending->ends($answer['result'] === 'approved' || ($mayWait && $answer['result'] === 'conflicted'));

        return $answer;
    }

    /**
     * Writes the Change set $make returns to `pending/` and publishes it, in one hold of the Site lock,
     * which $make runs under too. A set that conflicts stays pending as `conflicted`, for a person to
     * resolve; one that cannot go live for any other reason leaves everything as it was.
     *
     * @template T
     * @param \Closure(): (ChangeSet|Together|T) $make the set, alone or with what comes true together with it, or what to answer instead of publishing anything
     * @return Answer|T
     */
    public function write(\Closure $make): mixed
    {
        return $this->hold(function () use ($make): mixed {
            $made = $make();

            return match (true) {
                $made instanceof ChangeSet => $this->onTheSpot(new Together($made)),
                $made instanceof Together => $this->onTheSpot($made, $made->mayWait),
                default => $made,
            };
        });
    }

    /**
     * Publishes every approved Change set whose `publishAt` has come, scheduled reverts included,
     * earliest first. A revert that falls due during the run goes live in its place in that order.
     * The wake-up, the cron tick and `leporello due` call this.
     *
     * Each is asked for whoever approved it, with what they may change by now (vetted()). One they may not make any
     * more is held back, until someone who may gives it a time again.
     *
     * @return array{applied: list<Answer|array{result: 'heldBack', id: string}>, nextWakeUp: ?string} what each Publish answered, and the
     *     next wake-up in UTC: the earliest `publishAt` still pending, which has passed when a set
     *     could not go live, or on a webspace the earliest date boundary of a cached Page if that
     *     comes first
     */
    public function due(): array
    {
        [$applied, $wakeUp] = $this->held(function (): array {
            $now = TestHooks::time();
            $applied = [];
            $tried = [];
            do {
                $due = array_filter($this->schedule->sets(), static fn (array $set) => $set[0] <= $now && !isset($tried[$set[1]]));
                $next = reset($due);
                if ($next !== false) {
                    $tried[$next[1]] = true;
                    try {
                        $applied[] = $this->locked($next[1]);
                    } catch (NotYours) {
                        $applied[] = $this->heldBack($next[1]);
                    }
                }
            } while ($next !== false);

            return $applied;
        });
        $wakeUp = $this->cache === null ? $this->schedule->next() : $wakeUp;

        return ['applied' => $applied, 'nextWakeUp' => $wakeUp === null ? null : gmdate('Y-m-d\TH:i:s\Z', $wakeUp)];
    }

    /** @return array{result: 'heldBack', id: string} */
    private function heldBack(string $id): array
    {
        $set = $this->pending->get($id);
        if ($set !== null) {
            $this->pending->put($set->heldBack());
        }

        return ['result' => 'heldBack', 'id' => $id];
    }

    /**
     * Runs $work under the Site lock, once the head is finished and old temp files and replaced Content are gone, and
     * brings the HTML cache up to the log's head after it, and the search index once the lock is free. Every writer of
     * `page.json`, the log or an existing pending file goes through here.
     *
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    public function hold(\Closure $work): mixed
    {
        return $this->held($work)[0];
    }

    /**
     * The same as hold(), unless another process holds the Site lock: then it runs nothing.
     *
     * @template T
     * @param \Closure(): T $work
     * @return ?array{T} what $work returned, or null when the lock was taken
     */
    public function holdIfFree(\Closure $work): ?array
    {
        $held = $this->lock->holdIfFree($this->underLock($work));
        if ($held === null) {
            return null;
        }
        [[$result, , $rest]] = $held;
        $rest?->__invoke();

        return [$result];
    }

    /**
     * Runs $work under the Site lock, once the head is finished and the HTML cache is up to date, for a
     * visitor's request and whatever else only renders. Refreshing the cache without finishing the head
     * would render the Content from before a Publish that died and call it up to date with the log.
     *
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    public function onceCaughtUp(\Closure $work): mixed
    {
        return $this->lock->hold(function () use ($work): mixed {
            if ($this->recover()) {
                $this->search?->refresh($this->log->head())?->__invoke();
            }
            $this->cache?->refresh();

            return $work();
        });
    }

    /**
     * Writes a Change set that needs no checks to the log and applies it: a content format step,
     * which Migrate plans under the lock it holds through hold().
     *
     * @return int its seq
     */
    public function goLive(ChangeSet $changeSet): int
    {
        $this->files->replace("$this->changes/pending/$changeSet->id.json", $changeSet->toJson());
        TestHooks::crashPoint('planned');
        $seq = $this->log->head() + 1;
        if (!$this->log->commit($seq, $changeSet->toLogEntry($seq, TestHooks::now()))) {
            throw new \RuntimeException("The log already has seq $seq, though the Site lock is held.");
        }
        $this->finish($changeSet);

        return $seq;
    }

    /**
     * hold(), which also gives the next wake-up that the cache refresh wrote, or null without a cache.
     *
     * @template T
     * @param \Closure(): T $work
     * @return array{T, ?int}
     */
    private function held(\Closure $work): array
    {
        [$result, $wakeUp, $rest] = $this->lock->hold($this->underLock($work));
        if ($rest !== null && $this->later !== null) {
            ($this->later)($rest);
        } else {
            $rest?->__invoke();
        }

        return [$result, $wakeUp];
    }

    /**
     * What runs under the lock: finish the head, run $work, then refresh the cache once and see what the search
     * index lacks, which it gives back to run without the lock.
     *
     * @template T
     * @param \Closure(): T $work
     * @return \Closure(): array{T, ?int, ?\Closure(): void}
     */
    private function underLock(\Closure $work): \Closure
    {
        return function () use ($work): array {
            if (ChangeSet::startsEmpty($this->changes)) {
                $this->files->replace("$this->changes/format.json", Json::encode(['format' => Migrations::shipped()->format()]));
            }
            $this->files->deleteOldTemps();
            (new AtomicFiles(dirname($this->content) . '/storage/tmp'))->deleteOldTemps();
            (new Snapshots($this->content))->deleteOldReplaced();
            $this->recover();
            $from = $this->log->head();
            $result = $work();
            $wakeUp = $this->cache?->refresh();

            return [$result, $wakeUp, $this->search?->refresh($this->log->head(), $from)];
        };
    }

    /**
     * Everything wrong with $changes on the live Site, short of conflicts: each Field path against its
     * Template, and the value of each change whose path is sound once the changes apply. It writes
     * nothing, so it needs no lock.
     *
     * @param list<FieldChange> $changes
     * @return list<Problem>
     */
    public function problemsOf(array $changes): array
    {
        $source = $this->schema->sourceLanguage();
        $mediaChanges = array_values(array_filter($changes, MediaChanges::addresses(...)));
        $pageChanges = array_values(array_filter($changes, static fn (FieldChange $change) => !MediaChanges::addresses($change)));
        $schema = $this->schemaAfter($mediaChanges);
        $problems = $this->problems($pageChanges, TreeChanges::of($pageChanges), $schema);
        $sound = array_filter($pageChanges, static fn (FieldChange $change) => !in_array(
            [$change->page, $change->field, $change->translates($source) ? $change->lang : null],
            array_map(static fn (array $problem) => [$problem['page'], $problem['field'] ?? null, $problem['lang'] ?? null], $problems),
            true,
        ));
        $mediaProblems = $this->media->problems($mediaChanges);

        return [
            ...$problems,
            ...$mediaProblems,
            ...$this->valueProblems(array_values($sound), $schema),
            ...($mediaProblems === [] ? [...$this->media->valueProblems($mediaChanges), ...$this->altRequired($changes, fn (): array => Uses::merged($this->uses->now()))] : []),
            ...$this->missingMedia($changes),
            ...$this->placeProblems($pageChanges),
        ];
    }

    /**
     * Each Page the changes create or move to a folder where its Template lets none lie (Template::under()), and
     * each they create from a Template the Site has a Page of already (Template::once()).
     *
     * @param list<FieldChange> $changes
     * @return list<Problem>
     */
    private function placeProblems(array $changes): array
    {
        $created = [];
        foreach ($changes as $change) {
            if ($change->field === '$page' && $change->after !== null) {
                $created[$change->page] = Page::fromDecoded($change->after, "$change->page \$page")->template;
            }
        }
        $problems = [];
        foreach ($changes as $change) {
            if ($change->field !== '$path' || !is_string($change->after)) {
                continue;
            }
            $live = $this->pages->pathOf($change->page);
            $name = $created[$change->page] ?? ($live === null ? null : $this->pages->get($change->page)->template);
            $template = $name === null ? null : $this->schema->template($name);
            $folders = $template?->folders(array_values($this->pages->paths())) ?? [];
            $folder = dirname($change->after);
            if ($folders !== [] && !in_array($folder, $folders, true) && ($live === null || dirname($live) !== $folder)) {
                $problems[] = ['page' => $change->page, 'field' => '$path', 'message' => "is no place for the Template $name, whose Pages lie right under " . implode(' or ', $folders), 'code' => 'wrongPlace'];
            }
            if ($live !== null || $template?->isOnce() !== true) {
                continue;
            }
            $there = array_filter(array_keys($this->pages->paths()), fn (string $id): bool => $this->pages->get($id)->template === $name);
            if (count($there) + count(array_keys($created, $name, true)) > 1) {
                $problems[] = ['page' => $change->page, 'field' => '$page', 'message' => "is a second Page of the Template $name, of which a Site has one at most", 'code' => 'once'];
            }
        }

        return $problems;
    }

    /**
     * The approved Change sets whose `publishAt` has passed but that `due` cannot publish, with why:
     * they hold the wake-up in the past, so every visit reaches PHP until someone fixes or rejects
     * them. A set `due` can publish is not among them, even while no one has run `due` yet. It writes
     * nothing.
     *
     * @return list<array{id: string, file: string, publishAt: string, code: 'formatMismatch'|'invalid', message: string}>
     */
    public function overdue(): array
    {
        $needs = Migrations::shipped()->format();
        $site = ChangeSet::siteFormat($this->changes);
        $overdue = [];
        foreach ($this->schedule->sets() as [$time, $id]) {
            $json = $time > TestHooks::time() ? false : @file_get_contents("$this->changes/pending/$id.json");
            if ($json === false) {
                continue;
            }
            $set = ChangeSet::fromJson($json, "pending/$id.json", $this->schema->sourceLanguage());
            $problems = $site !== $needs || $set->format !== $needs ? [] : [
                ...$this->problemsOf($set->changes),
                ...$this->clashesAfter($set->changes, $this->approverOf($set)),
            ];
            $why = match (true) {
                $site !== $needs || $set->format !== $needs => ['formatMismatch', "is written for content format $set->format, but the Site is at $site and this release needs $needs; run leporello migrate"],
                $problems !== [] => ['invalid', implode('; ', array_map(static fn (array $problem) => trim(($problem['field'] ?? '') . ' ' . $problem['message']), $problems))],
                default => null,
            };
            if ($why !== null) {
                $overdue[] = ['id' => $id, 'file' => "pending/$id.json", 'publishAt' => (string) $set->publishAt(), 'code' => $why[0], 'message' => "was due at {$set->publishAt()}, but due cannot publish it: $why[1]"];
            }
        }

        return $overdue;
    }

    /**
     * @param bool $checkOnly checks the set as if it went live now, and answers `approved` in place of publishing it
     * @return ($checkOnly is true ? Answer|array{result: 'approved', id: string} : Answer)
     */
    private function locked(string $id, ?int $rev = null, bool $checkOnly = false): array
    {
        $pending = "$this->changes/pending/$id.json";
        $json = @file_get_contents($pending);
        if ($json === false) {
            $seq = $this->log->seqOf($id);

            return $seq === null ? ['result' => 'missing', 'id' => $id] : ['result' => 'already', 'id' => $id, 'seq' => $seq];
        }
        $changeSet = ChangeSet::fromJson($json, "pending/$id.json", $this->schema->sourceLanguage());
        if ($changeSet->status === 'rejected') {
            throw new ContentError("pending/$id.json is rejected, and a rejected Change set never goes live.");
        }
        if ($rev !== null && $changeSet->rev !== $rev) {
            return ['result' => 'stale', 'id' => $id, 'rev' => $changeSet->rev];
        }
        $vetted = $this->vetted($changeSet);
        if (!$vetted instanceof ChangeSet) {
            if ($vetted['result'] === 'conflicted') {
                $this->files->replace($pending, $changeSet->conflicted($vetted['conflicts'])->toJson());
            }

            return $vetted;
        }
        if ($checkOnly) {
            return ['result' => 'approved', 'id' => $id];
        }

        $seq = $this->log->head() + 1;
        if (!$this->log->commit($seq, $vetted->toLogEntry($seq, TestHooks::now()))) {
            throw new \RuntimeException("The log already has seq $seq, though the Site lock is held.");
        }
        $this->finish($vetted);

        return ['result' => 'live', 'id' => $id, 'seq' => $seq];
    }

    /**
     * What keeps $set from going live as the Site is now, or null when nothing does. It leaves the
     * pending file as it is, and runs under the Site lock.
     *
     * @return ?Refusal
     */
    public function refusal(ChangeSet $set): ?array
    {
        $vetted = $this->vetted($set);

        return $vetted instanceof ChangeSet ? null : $vetted;
    }

    /** @return ChangeSet|Refusal $changeSet as it goes live, or what keeps it from it */
    private function vetted(ChangeSet $changeSet): ChangeSet|array
    {
        $id = $changeSet->id;
        // Paths written at another format may point at Fields that no longer exist, or not yet.
        $needs = Migrations::shipped()->format();
        $site = ChangeSet::siteFormat($this->changes);
        if ($site !== $needs || $changeSet->format !== $needs) {
            return ['result' => 'format-mismatch', 'id' => $id, 'needs' => $needs, 'site' => $site, 'changeSet' => $changeSet->format];
        }

        // Nothing goes online unasked. Where nobody is there to be asked, as at a planned time, it is whoever approved the set.
        $access = $this->access ?? $this->approverOf($changeSet);
        $access?->demand($changeSet->changes);

        $mediaChanges = array_values(array_filter($changeSet->changes, MediaChanges::addresses(...)));
        $pageChanges = array_values(array_filter($changeSet->changes, static fn (FieldChange $change) => !MediaChanges::addresses($change)));
        $tree = TreeChanges::of($pageChanges);
        $schema = $this->schemaAfter($mediaChanges);
        $problems = [...$this->problems($pageChanges, $tree, $schema), ...$this->media->problems($mediaChanges)];
        // An invalid set is left as it is, so its author can fix it and publish again.
        if ($problems !== []) {
            return ['result' => 'invalid', 'id' => $id, 'problems' => $problems];
        }
        $conflicts = [...$this->conflicts($pageChanges, $tree), ...$this->media->conflicts($mediaChanges)];
        if ($conflicts !== []) {
            return ['result' => 'conflicted', 'id' => $id, 'conflicts' => $conflicts];
        }
        // A conflicted set that still conflicts gets its conflicts brought up to date. Once it no
        // longer does, it still waits for a person to approve it again.
        if ($changeSet->status === 'conflicted') {
            throw new ContentError("pending/$id.json is conflicted: a person resolves each conflict and approves it again before it can go live.");
        }
        // A revert puts back the bytes it undoes, a stale Translation's `source` included.
        if ($changeSet->reverts() === null) {
            $changeSet = $changeSet->withChanges($this->withoutOldPlaces($this->media->stamped($this->stamped($changeSet->changes))));
        }
        $this->uses->refresh();
        // A hand edit leaves no log entry for refresh() to follow, so what a file's deletion depends on is read from every Page.
        $uses = fn (): array => $this->uses->rebuild()['uses'];
        $problems = [
            ...array_filter(
                $this->valueProblems($changeSet->changes, $schema),
                // A person who takes back a language's own list gets the Translations of single items again that it replaced, as `check` names them.
                static fn (array $problem): bool => $changeSet->reverts() === null || !str_starts_with($problem['message'], Translations::INSIDE_OWN_LIST),
            ),
            ...$this->media->valueProblems($mediaChanges),
            ...$this->missingMedia($changeSet->changes),
            ...$this->altRequired($changeSet->changes, $uses),
            ...$this->stillUsed($changeSet->changes, $uses),
            ...$this->clashesAfter($changeSet->changes, $access),
            // A revert puts a Page back where it was, whatever the Schema says by now.
            ...($changeSet->reverts() === null ? $this->placeProblems($changeSet->changes) : []),
        ];
        if ($problems !== []) {
            return ['result' => 'invalid', 'id' => $id, 'problems' => $problems];
        }

        return $changeSet;
    }

    /**
     * The URLs two Pages would share once $changes apply, and those that count as taken for the person they are for.
     *
     * @param list<FieldChange> $changes
     * @param ?Access $access the person's, unless it is the one this publishes for
     * @return list<Problem>
     */
    public function clashesAfter(array $changes, ?Access $access = null): array
    {
        return array_map(static fn (array $clash) => $clash + ['code' => 'urlClash'], [
            ...UrlState::of($this->content, $this->schema)->clashesAfter($changes),
            ...($access ?? $this->access)?->takenFrom($changes) ?? [],
        ]);
    }

    /**
     * Step 2: finish the head if its pending file still exists, and then what a dead request began in `pending/`. The
     * head only ever rolls forward. Before a person's request goes on, each draft from an older release gets one record
     * (Pending::oneRecordEach()). What the CLI publishes by its ID goes online as it is written.
     *
     * @return bool whether there was a head to finish
     */
    private function recover(): bool
    {
        $isUnfinished = $this->finishHead();
        $this->pending->settle();
        if ($this->access !== null) {
            $this->pending->oneRecordEach();
        }

        return $isUnfinished;
    }

    private function finishHead(): bool
    {
        $head = $this->log->head();
        if ($head === 0) {
            return false;
        }
        $live = $this->log->changeSet($head);
        if ($live === null) {
            $this->log->dropUnreadableHead($head);

            return false;
        }
        if (!is_file("$this->changes/pending/$live->id.json")) {
            return false;
        }
        $this->finish($live);

        return true;
    }

    /** Steps 7 to 9 for a Change set that is live. Safe to repeat. */
    private function finish(ChangeSet $live): void
    {
        $to = $live->migratesTo();
        if ($to === null) {
            $this->apply($live->changes);
        } else {
            Migrations::shipped()->step($live->format, $to)->finish($live, $this->pages, $this->files, $this->changes);
        }
        TestHooks::crashPoint('applied');
        $revert = $live->scheduledRevert(TestHooks::now());
        if ($revert !== null && !is_file("$this->changes/pending/$revert->id.json") && $this->log->seqOf($revert->id) === null) {
            $this->files->replace("$this->changes/pending/$revert->id.json", $revert->toJson());
            TestHooks::crashPoint('revertWritten');
        }
        if (!unlink("$this->changes/pending/$live->id.json")) {
            throw new \RuntimeException("Could not delete pending/$live->id.json.");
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
            [$there, $now] = $this->pages->value($change, $this->schema->sourceLanguage());
            if (!$there || !Json::equal($now, $change->before)) {
                $conflicts[] = ['page' => $change->page, 'field' => $change->field, 'now' => $now];
            }
        }

        return $conflicts === [] ? $tree->conflicts($this->pages) : $conflicts;
    }

    /**
     * What is wrong with the changes before they are checked against the live Site: each Field path
     * against its Template, and every Field of a Page that a `$page` change creates.
     *
     * @param list<FieldChange> $changes
     * @return list<Problem>
     */
    private function problems(array $changes, TreeChanges $tree, Site $schema): array
    {
        $problems = [];
        foreach ($changes as $change) {
            if ($change->page === Page::SITE && str_starts_with($change->field, '$')) {
                $problems[] = ['page' => $change->page, 'field' => $change->field, 'message' => 'does not apply to the Site Fields, which have no address and no place and stay on the Site', 'code' => 'notAField'];
                continue;
            }
            if ($change->field === '$path') {
                $unreachable = is_string($change->after) ? UrlTree::unreachable($change->after, $this->schema->reservedSlugs()) : null;
                if ($unreachable !== null) {
                    $problems[] = ['page' => $change->page, 'field' => '$path', 'message' => $unreachable, 'code' => 'reservedPath'];
                }
                continue;
            }
            if ($change->field === Page::STATUS && $this->pages->pathOf($change->page) === 'home') {
                $problems[] = ['page' => $change->page, 'field' => Page::STATUS, 'message' => 'does not apply to the home Page, which visitors always see', 'code' => 'homeStatus'];
                continue;
            }
            if ($change->field === '$page' && $change->after === null) {
                continue;
            }
            if ($change->field !== '$page' && $tree->createsOrDeletes($change->page)) {
                throw new ContentError("{$change->page} {$change->field}: a Change set that creates or deletes a Page changes no Field of it.");
            }
            if ($change->lang !== null && $change->translates($this->schema->sourceLanguage())) {
                // Its path is held against the Page once the set applies, which may add the Section it names.
                if (!in_array($change->lang, $this->schema->translationLanguages(), true)) {
                    $problems[] = ['page' => $change->page, 'field' => $change->field, 'lang' => $change->lang, 'message' => "the Site does not translate into $change->lang", 'code' => 'unknownLanguage'];
                }
                continue;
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
                $template !== null && $template === $this->schema->siteFields() && $page->id !== Page::SITE => [['field' => $change->field, 'message' => 'uses the Template of the Site Fields, which a Site has once', 'code' => 'unknownTemplate']],
                $template === null => [['field' => $change->field, 'message' => "the Page uses the Template $page->template, which the Schema does not declare", 'code' => 'unknownTemplate']],
                $change->field === '$page' => array_map(static fn (array $problem) => [...$problem, 'code' => 'invalidValue'], [
                    ...$template->pageProblems((object) $page->fields(), $this->checkingChoices($schema)),
                    ...Translations::check($page, $template, $this->schema)[0],
                ]),
                default => self::pathProblems($change->field, $template),
            };
            foreach ($found as $problem) {
                $problems[] = ['page' => $change->page] + $problem;
            }
        }

        return $problems;
    }

    /**
     * The changes with each Translation's `source` taken from the source value this set publishes,
     * wherever the set also changes that value or a value around it. Hashing the source value from
     * before the set would leave the Translation stale the moment it goes live. A Translation the
     * set changes alone keeps the source its author made it from, which may be stale by now.
     *
     * @param list<FieldChange> $changes
     * @return list<FieldChange>
     */
    private function stamped(array $changes): array
    {
        $source = $this->schema->sourceLanguage();
        $pages = [];
        foreach ($this->byPage($changes) as $id => [$fieldChanges]) {
            if ($fieldChanges !== []) {
                [$pages[$id]] = self::applied($this->pages->get($id), $fieldChanges, []);
            }
        }

        return array_map(function (FieldChange $change) use ($changes, $pages, $source): FieldChange {
            if ($change->field === '$page') {
                return $this->stampedPage($change);
            }
            $page = $pages[$change->page] ?? null;
            $changesSource = static fn (FieldChange $other) => $other->page === $change->page && !$other->translates($source)
                && ($other->field === $change->field || str_starts_with($change->field, "$other->field/"));
            if ($page === null || !$change->translates($source) || array_filter($changes, $changesSource) === []) {
                return $change;
            }
            $after = $this->restamped($change->after, $change->field, $page);

            return $after === $change->after ? $change : $change->withAfter($after);
        }, $changes);
    }

    /**
     * The changes, and for each Page they move to another folder one that ends its `sort`, which said its
     * place among the Pages it leaves: it goes to the end of the new folder, and a revert gives it back.
     *
     * @param list<FieldChange> $changes
     * @return list<FieldChange>
     */
    private function withoutOldPlaces(array $changes): array
    {
        $placed = array_column(array_filter($changes, static fn (FieldChange $change): bool => $change->field === Page::SORT), 'page');
        foreach ($changes as $change) {
            if ($change->field !== '$path' || !is_string($change->before) || !is_string($change->after) || dirname($change->before) === dirname($change->after)) {
                continue;
            }
            $sort = $this->pages->pathOf($change->page) === null || in_array($change->page, $placed, true) ? null : $this->pages->get($change->page)->sort;
            if ($sort !== null) {
                $changes[] = new FieldChange($change->page, Page::SORT, null, $sort, null);
            }
        }

        return $changes;
    }

    /** A Page a `$page` change creates, with each of its Translations' `source` taken from its own Fields. */
    private function stampedPage(FieldChange $change): FieldChange
    {
        $after = $change->after;
        $translations = $after instanceof \stdClass ? $after->translations ?? null : null;
        if (!$after instanceof \stdClass || !$translations instanceof \stdClass) {
            return $change;
        }
        $page = Page::fromDecoded($after, "$change->page \$page");
        $translations = clone $translations;
        foreach (get_object_vars($translations) as $lang => $byPath) {
            if ($byPath instanceof \stdClass) {
                $byPath = clone $byPath;
                foreach (get_object_vars($byPath) as $path => $translation) {
                    $byPath->{$path} = $this->restamped($translation, (string) $path, $page);
                }
                $translations->{$lang} = $byPath;
            }
        }
        $after = clone $after;
        $after->translations = $translations;

        return $change->withAfter($after);
    }

    /** A Translation with its `source` replaced by the hash of the Page's source value at $path, if both are there. */
    private function restamped(mixed $translation, string $path, Page $page): mixed
    {
        $template = $this->schema->template($page->template);
        $hash = $template === null ? null : Translations::sourceOf($path, $page, $template, $this->schema);
        if ($hash === null || !$translation instanceof \stdClass || !property_exists($translation, 'source')) {
            return $translation;
        }
        $translation = clone $translation;
        $translation->source = $hash;

        return $translation;
    }

    /**
     * A file the set deletes while a Page still references it, or gets it back at a planned end, once the set applies: the set may take
     * the references away itself, as when a Page goes together with the files only it used.
     *
     * @param list<FieldChange> $changes
     * @param \Closure(): array<string, list<Use>> $live where each file is used on the live Site, read only when a file goes
     * @return list<Problem>
     */
    private function stillUsed(array $changes, \Closure $live): array
    {
        $deleted = MediaChanges::deletes($changes);
        if ($deleted === []) {
            return [];
        }
        $uses = $this->usesAfter($changes, $live());
        $gone = array_column(array_filter($changes, static fn (FieldChange $change): bool => $change->field === '$page' && $change->after === null), 'page');
        foreach ((new EditingChangeSets($this->content, $this->schema, $this))->needs() as [$file, $change, $set]) {
            // What a planned end puts back is as good as there. A draft says for itself that its file is gone.
            if ($set->isScheduledRevert() && !Ids::isMedia($change->page) && !in_array($change->page, $gone, true)) {
                $uses[$file][] = ['page' => $change->page, 'field' => $change->field];
            }
        }

        $problems = [];
        foreach ($deleted as $media) {
            $count = count($uses[$media] ?? []);
            if ($count > 0) {
                $places = $count === 1 ? 'one place' : "$count places";
                $problems[] = ['page' => $media, 'field' => '$media', 'message' => "is still used in $places; remove every reference first", 'code' => 'stillUsed', 'uses' => $uses[$media]];
            }
        }

        return $problems;
    }

    /**
     * Where each file is used once the changes apply, from where it is used on the live Site.
     *
     * @param list<FieldChange> $changes
     * @param array<string, list<Use>> $live
     * @return array<string, list<Use>>
     */
    private function usesAfter(array $changes, array $live): array
    {
        $byPage = Uses::byPage($live);
        foreach ($this->pagesAfter($changes) as $id => [, $after]) {
            $byPage[$id] = $after === null ? [] : Uses::inPage($after);
        }

        return Uses::merged($byPage);
    }

    /**
     * Each Page the changes create, delete or change, as it is live and as they leave it, null where
     * there is none. A Field change on a Page that is not live is a conflict, so it is left out.
     *
     * @param list<FieldChange> $changes
     * @return array<string, array{?Page, ?Page}>
     */
    private function pagesAfter(array $changes): array
    {
        $pages = [];
        foreach ($changes as $change) {
            if ($change->field === '$page' && !MediaChanges::addresses($change)) {
                $live = $this->pages->pathOf($change->page) === null ? null : $this->pages->get($change->page);
                try {
                    $pages[$change->page] = [$live, $change->after === null ? null : Page::fromDecoded($change->after, "$change->page \$page")];
                } catch (ContentError) {
                    // problems() reports a Page that does not read.
                    continue;
                }
            }
        }
        foreach ($this->byPage($changes) as $id => [$fieldChanges, $translationChanges]) {
            if (!isset($pages[$id]) && $this->pages->pathOf($id) !== null) {
                $live = $this->pages->get($id);
                $pages[$id] = [$live, self::applied($live, $fieldChanges, $translationChanges)[0]];
            }
        }

        return $pages;
    }

    /**
     * A reference the changes bring onto a Page to a media file the library will not hold once they
     * apply. A reference the Page already had is `check`'s to report.
     *
     * @param list<FieldChange> $changes
     * @return list<Problem>
     */
    private function missingMedia(array $changes): array
    {
        $library = $this->media->library($changes);
        $problems = [];
        foreach ($this->pagesAfter($changes) as $id => [$live, $after]) {
            $had = $live === null ? [] : Uses::inPage($live);
            foreach ($after === null ? [] : Uses::inPage($after) as $media => $uses) {
                foreach ($library->holds($media) ? [] : $uses as $use) {
                    if (!in_array($use, $had[$media] ?? [], true)) {
                        $problems[] = $use + ['message' => "references $media, which is not in the media library", 'code' => 'missingMedia'];
                    }
                }
            }
        }

        return $problems;
    }

    /**
     * A file whose alt text the changes empty while an image Field that requires alt text shows it,
     * once they apply. The problem sits at the file's `alt` and names the places that require it.
     *
     * @param list<FieldChange> $changes
     * @param \Closure(): array<string, list<Use>> $live where each file is used on the live Site, read only when an alt text goes
     * @return list<Problem>
     */
    private function altRequired(array $changes, \Closure $live): array
    {
        $source = $this->schema->sourceLanguage();
        $emptied = [];
        foreach ($changes as $change) {
            if (MediaChanges::addresses($change) && $change->field === 'alt' && !$change->translates($source) && $change->after === null) {
                $emptied[] = $change->page;
            }
        }
        if ($emptied === []) {
            return [];
        }
        $schema = $this->schemaAfter($changes);
        $after = $this->pagesAfter($changes);
        $problems = [];
        foreach ($this->usesAfter($changes, $live()) as $media => $uses) {
            $requiring = [];
            foreach (in_array($media, $emptied, true) ? $uses : [] as $use) {
                $page = array_key_exists($use['page'], $after) ? $after[$use['page']][1] : $this->pages->get($use['page']);
                $template = $page === null ? null : $schema->template($page->template);
                $found = match (true) {
                    $page === null || $template === null => [],
                    isset($use['lang']) => array_filter(Translations::check($page, $template, $schema)[0], static fn (array $problem): bool => $problem['lang'] === $use['lang'] && ($problem['field'] ?? null) === $use['field']),
                    default => $template->problems(explode('/', $use['field'])[0], (object) $page->fields(), $schema),
                };
                foreach ($found as $problem) {
                    if (str_contains($problem['message'], "$media " . Image::NO_ALT)) {
                        $requiring[] = $use;
                        break;
                    }
                }
            }
            if ($requiring !== []) {
                $problems[] = ['page' => $media, 'field' => 'alt', 'message' => 'is required where ' . (count($requiring) === 1 ? 'a Page shows' : count($requiring) . ' places show') . ' this file', 'code' => 'altRequired', 'uses' => $requiring];
            }
        }

        return $problems;
    }

    /**
     * The Schema with the library as $changes leave it, so an image Field takes a photo that gets its
     * alt text in the same Change set.
     *
     * @param list<FieldChange> $changes
     */
    private function schemaAfter(array $changes): Site
    {
        return (clone $this->schema)->withLibrary($this->media->library($changes));
    }

    /**
     * A change addresses a path its Page's Template has: a Field, or a place inside a sections Field.
     *
     * @return list<array{field: string, message: string, code: string}>
     */
    private static function pathProblems(string $field, Template $template): array
    {
        if (in_array($field, Page::OWN, true)) {
            return [];
        }
        try {
            $path = FieldPath::parse($field);
        } catch (ContentError $e) {
            return [['field' => $field, 'message' => $e->getMessage(), 'code' => 'unknownField']];
        }
        $declared = $template->field($path->field);
        $message = match (true) {
            $declared === null => "$path->field is not a Field of the Template $template->name",
            $path->isInsideSections() && !$declared instanceof Sections => "$path->field is not a sections Field",
            default => null,
        };

        return $message === null ? [] : [['field' => $field, 'message' => $message, 'code' => 'unknownField']];
    }

    /** A Page may have changed its Template since it was chosen. Only check new choices against of(). */
    private function checkingChoices(Site $schema, ?Page $before = null): Site
    {
        return $schema->withPageLookup(function (string $path, string $id) use ($before): ?string {
            $inside = explode('/', $path);
            $had = FieldPath::inside($before?->field(array_shift($inside)), $inside);
            if (is_array($had) && in_array($id, $had, true)) {
                return null;
            }

            return $this->pages->pathOf($id) === null ? null : $this->pages->get($id)->template;
        });
    }

    /**
     * What is wrong with the Pages once the Field changes apply. A problem counts when it sits at or
     * inside a path the set changes, or when the set brings it into a Field it touches; a problem the
     * Page already had elsewhere is not this set's to fix.
     *
     * @param list<FieldChange> $changes
     * @return list<Problem>
     */
    private function valueProblems(array $changes, Site $schema): array
    {
        $problems = [];
        foreach ($this->byPage($changes) as $id => [$fieldChanges, $translationChanges]) {
            $before = $this->pages->get($id);
            [$after, $cannot] = self::applied($before, $fieldChanges, $translationChanges);
            array_push($problems, ...$cannot);
            $template = $this->schema->template($before->template) ?? throw new \LogicException('problems() checks the Template.');
            // applied() already refused a `sort` that is no place and a status there is none of, and the Schema knows nothing of them.
            $touched = array_values(array_diff(array_unique(array_map(static fn (array $change) => $change[0]->field, $fieldChanges)), Page::OWN));
            $checked = $this->checkingChoices($schema, $before);
            foreach ($template->withDependents($touched) as $field) {
                $had = $template->problems($field, (object) $before->fields(), $this->schema);
                foreach ($template->problems($field, (object) $after->fields(), $checked) as $problem) {
                    $changed = array_filter($fieldChanges, static fn (array $change) => $change[0]->contains($problem['field']));
                    $inside = array_slice(explode('/', $problem['field']), 1);
                    $isNew = self::isLost($problem['message'])
                        ? !self::isLeftover(FieldPath::inside($before->field($field), $inside), FieldPath::inside($after->field($field), $inside))
                        : $changed !== [] || !in_array($problem, $had, true);
                    if ($isNew) {
                        $problems[] = ['page' => $id] + $problem + ['code' => self::codeOf($problem['message'])];
                    }
                }
            }
            [$had] = Translations::check($before, $template, $this->schema);
            foreach (Translations::check($after, $template, $this->schema)[0] as $problem) {
                $at = $problem['field'] ?? null;
                $changed = array_filter($translationChanges, static fn (array $change) => $change[0] === $problem['lang']
                    && $at !== null && ($at === $change[1]->field || str_starts_with($at, "{$change[1]->field}/")));
                $path = $changed === [] ? $at : reset($changed)[1]->field;
                if ($at !== $path && self::isLost($problem['message'])) {
                    // In a list or a rich text of the language's own, which is one Translation.
                    $inside = array_slice(explode('/', (string) $at), count(explode('/', (string) $path)));
                    $read = static function (Page $page) use ($problem, $path, $inside): mixed {
                        $translation = $page->translation($problem['lang'], (string) $path);

                        return FieldPath::inside($translation instanceof \stdClass ? $translation->value ?? null : null, $inside);
                    };
                    if (self::isLeftover($read($before), $read($after))) {
                        continue;
                    }
                }
                if ($changed !== [] || !in_array($problem, $had, true)) {
                    $problems[] = ['page' => $id] + $problem + ['code' => self::codeOf($problem['message'])];
                }
            }
        }

        return $problems;
    }

    /** Whether a problem is that a value has no Field, Section type or Embed any more, as after an update that removed it. */
    private static function isLost(string $message): bool
    {
        return str_contains($message, Fields::UNKNOWN) || str_contains($message, Field::NOT_ALLOWED) || str_contains($message, Translations::NO_TYPE);
    }

    /**
     * Whether a problem keeps a set from going live because an update removed what it fills.
     *
     * @param array{code: string, message: string, ...} $problem
     */
    private static function isGone(array $problem): bool
    {
        return in_array($problem['code'], ['unknownField', 'unknownLanguage'], true) || self::isLost($problem['message']);
    }

    /**
     * Whether what a set holds for a Field that is gone is only what lies on the live Page anyway, or
     * nothing. The rest of its list goes live then. What someone typed there does not: they hear of it first.
     */
    private static function isLeftover(mixed $live, mixed $after): bool
    {
        return $after === null || Json::equal($live, $after);
    }

    /** @return 'unknownField'|'wrongKind'|'invalidValue' */
    private static function codeOf(string $message): string
    {
        return match (true) {
            self::isLost($message) => 'unknownField',
            str_contains($message, File::WRONG_KIND) => 'wrongKind',
            default => 'invalidValue',
        };
    }

    /**
     * What keeps $changes from going live because an update removed its Field, Section type or language, however
     * well everything else fits.
     *
     * @param list<FieldChange> $changes
     * @return list<array{page: string, field: string, lang?: string, name: string}> each with what a person knows it by
     */
    public function lost(array $changes): array
    {
        $lost = [];
        try {
            $problems = $this->problemsOf($changes);
        } catch (ContentError) {
            // A set on a Page that is gone has another reason to wait.
            return [];
        }
        foreach ($problems as $problem) {
            if (self::isGone($problem)) {
                $field = $problem['field'] ?? '';
                // A Section or an Embed is named by its type, since its path ends in an ID, and a language by its name.
                $name = match (true) {
                    $problem['code'] === 'unknownLanguage' => ['en' => 'Englisch'][$problem['lang'] ?? ''] ?? strtoupper($problem['lang'] ?? ''),
                    preg_match('/\A"([^"]+)"/', $problem['message'], $type) === 1 => $type[1],
                    default => substr((string) strrchr("/$field", '/'), 1),
                };
                $lost[] = ['page' => $problem['page'], 'field' => $field] + (isset($problem['lang']) ? ['lang' => $problem['lang']] : []) + ['name' => $name];
            }
        }

        return $lost;
    }

    /**
     * Pages are created, moved and deleted first, then Fields change in path order. Each step is
     * idempotent: a value equal to `after` is done, and one equal to `before` gets `after`. When a
     * recovery finds any other value, someone edited it by hand since the crash. That value stays, and
     * `check` and `adopt` find it as drift, because the log says `after`. A Page's cached HTML goes
     * before its file changes, that of the Pages that show a media file before the file's record does, and a Page that moves, goes or changes a slug takes the cache below it
     * along.
     *
     * @param list<FieldChange> $changes
     */
    private function apply(array $changes): void
    {
        // Held against the Pages as they are now: a change can alter what another one of the set reads.
        $changes = array_values(array_filter($changes, $this->isUntouched(...)));
        foreach ($changes as $change) {
            $tree = in_array($change->field, ['$page', '$path', UrlTree::SLUG], true) ? $this->pages->pathOf($change->page) : null;
            if ($tree !== null) {
                $this->cache?->forgetTree($tree);
            }
        }
        TreeChanges::of($changes)->apply($this->pages);

        foreach ($this->byPage($changes) as $id => [$fieldChanges, $translationChanges]) {
            $before = $this->pages->get($id);
            [$page] = self::applied($before, $fieldChanges, $translationChanges);
            if ($page !== $before) {
                $this->cache?->forget($this->pages->pathOf($id) ?? throw new \LogicException("$id has no path."));
                $this->pages->write($page);
            }
        }
        $deleted = MediaChanges::deletes($changes);
        if ($deleted !== []) {
            // A Page may use the file by now, through a hand edit or because it stayed itself. Then the file stays too.
            $used = Uses::merged($this->uses->now());
            $changes = array_values(array_filter($changes, static fn (FieldChange $change): bool => !in_array($change->page, $deleted, true) || !isset($used[$change->page])));
        }
        foreach (array_filter($changes, MediaChanges::addresses(...)) as $change) {
            $this->cache?->forgetMedia($change->page);
        }
        $this->media->apply($changes);
    }

    /** Whether the Field or Translation $change addresses still holds its `before` or its `after`. Pages as a whole and media files are held against theirs where they apply. */
    private function isUntouched(FieldChange $change): bool
    {
        if ($change->field === '$page' || $change->field === '$path' || MediaChanges::addresses($change)) {
            return true;
        }
        if ($this->pages->pathOf($change->page) === null) {
            return false;
        }
        [$there, $now] = $this->pages->value($change, $this->schema->sourceLanguage());

        return $there && (Json::equal($now, $change->before) || Json::equal($now, $change->after));
    }

    /**
     * $page with the source Field changes and Translations of $changes applied in memory, in the order
     * and the way Publish applies them, each Translation with the `source` it would go live with. A
     * change that cannot apply is left out.
     *
     * @param list<FieldChange> $changes
     */
    public function preview(Page $page, array $changes): Page
    {
        $own = array_values(array_filter($changes, static fn (FieldChange $change) => $change->page === $page->id));
        [$fields, $translations] = $this->byPage($this->stamped($own))[$page->id] ?? [[], []];

        return self::applied($page, $fields, $translations)[0];
    }

    /**
     * $page with $changes of the log applied or undone in memory, each value as the log holds it, a Translation's
     * `source` included. A change that cannot apply, as after a hand edit, is left out.
     *
     * @param list<FieldChange> $changes
     */
    public function replayed(Page $page, array $changes): Page
    {
        [$fields, $translations] = $this->byPage($changes)[$page->id] ?? [[], []];

        return self::applied($page, $fields, $translations)[0];
    }

    /**
     * Every Page as $changes would leave it, applied in memory the way Publish applies them: Pages
     * created, moved and deleted first, then each Page's Field changes and Translations.
     *
     * @param array<int|string, Page> $pages by path in `content/`
     * @param list<FieldChange> $changes
     * @return array<int|string, Page> by path in `content/`
     */
    public function previewAll(array $pages, array $changes): array
    {
        $changes = $this->withoutOldPlaces($changes);
        $byPage = $this->byPage($changes);

        return array_map(
            static fn (Page $page): Page => isset($byPage[$page->id]) ? self::applied($page, ...$byPage[$page->id])[0] : $page,
            TreeChanges::of($changes)->after($pages),
        );
    }

    /**
     * A Page with Field changes and Translation changes applied in memory, and the problem of each
     * change that cannot apply.
     *
     * @param list<array{FieldPath, FieldChange}> $changes in apply order
     * @param list<array{string, FieldChange}> $translations each with its language
     * @return array{Page, list<Problem>}
     */
    private static function applied(Page $page, array $changes, array $translations): array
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
                $problems[] = ['page' => $change->page, 'field' => $change->field, 'message' => $e->getMessage(), 'code' => 'invalidValue'];
            }
        }
        foreach ($translations as [$lang, $change]) {
            if (!Json::equal($page->translation($lang, $change->field), $change->after)) {
                $page = $page->withTranslation($lang, $change->field, $change->after);
            }
        }

        return [$page, $problems];
    }

    /**
     * @param list<FieldChange> $changes
     * @return array<string, array{list<array{FieldPath, FieldChange}>, list<array{string, FieldChange}>}> the
     *     source Field changes of each Page in apply order, and its Translation changes with their language
     */
    private function byPage(array $changes): array
    {
        $source = $this->schema->sourceLanguage();
        $byPage = [];
        foreach (ChangeSet::inApplyOrder($changes, $source) as $change) {
            $byPage[$change[1]->page] ??= [[], []];
            $byPage[$change[1]->page][0][] = $change;
        }
        foreach ($changes as $change) {
            if ($change->lang !== null && $change->translates($source) && !MediaChanges::addresses($change)) {
                $byPage[$change->page] ??= [[], []];
                $byPage[$change->page][1][] = [$change->lang, $change];
            }
        }

        return $byPage;
    }
}
