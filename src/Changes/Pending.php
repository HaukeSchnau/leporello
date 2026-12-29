<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\AtomicFiles;
use Leporello\Content\Ids;
use Leporello\ContentError;
use Leporello\Json;
use Leporello\Media\Receipts;
use Leporello\TestHooks;

/**
 * The Change sets in `content/.changes/pending/`, a file each, and the one way to write several of them, or some with a
 * Publish, as one step.
 *
 * What belongs together goes into `content/.changes/together.json` first, and its `rename` is the moment all of it
 * holds. Then each file follows, and the plan goes. A request that dies in between leaves the plan, which the next
 * holder of the Site lock carries out (settle()), and until then whoever reads sees the sets as it says. A plan that
 * goes with a Publish holds from the moment that is in the Change log. When it never got there, the plan is void and
 * the set it was to publish is again what it was before, or gone when it was made on the spot.
 *
 * Every write runs under the Site lock. Reading needs none.
 *
 * A plan may also say that an upload is done (Receipts). The draft it wrote and that note then hold together, so the
 * same file sent again is known as done whatever became of the draft since.
 *
 * @phpstan-type Plan array{publishes: ?string, was: ?ChangeSet, put: list<ChangeSet>, drop: list<string>, follow: ?array{string, string}, done: ?array{string, string}}
 */
final readonly class Pending
{
    private string $folder;
    private string $plan;

    /** @param string $changes the Site's `content/.changes` folder */
    public function __construct(private string $changes, private AtomicFiles $files, private ChangeLog $log, private string $sourceLanguage)
    {
        $this->folder = "$changes/pending";
        $this->plan = "$changes/together.json";
    }

    public static function in(string $content, string $sourceLanguage): self
    {
        $files = new AtomicFiles("$content/.changes/tmp");

        return new self("$content/.changes", $files, new ChangeLog("$content/.changes/log", $files), $sourceLanguage);
    }

    /**
     * Every set that reads, by ID. A file that does not is left out, so one broken set never keeps
     * the panel from every Page; `check` reports it.
     *
     * @param string $kind what the IDs start with: `cs_` for those of people and Assistants, '' for a scheduled revert or a migration too
     * @return list<ChangeSet>
     */
    public function all(string $kind = 'cs_'): array
    {
        do {
            $plan = $this->bytes();
            $sets = [];
            foreach (glob("$this->folder/$kind*.json") ?: [] as $file) {
                try {
                    $sets[basename($file, '.json')] = $this->read(basename($file, '.json'));
                } catch (ContentError) {
                    continue;
                }
            }
            // Written since: the files may be some from before it and some from after.
        } while ($plan !== $this->bytes());
        foreach ($plan === null ? [] : $this->changed($this->decoded($plan)) as $id => $set) {
            $sets[$id] = $set;
        }
        ksort($sets);

        return array_values(array_filter($sets, static fn (?ChangeSet $set): bool => $set !== null && str_starts_with($set->id, $kind)));
    }

    /**
     * The set $id, or null when it is not pending.
     *
     * @throws ContentError when its file does not read
     */
    public function get(string $id): ?ChangeSet
    {
        do {
            $plan = $this->bytes();
            $changed = $plan === null ? [] : $this->changed($this->decoded($plan));
            $set = array_key_exists($id, $changed) ? $changed[$id] : $this->read($id);
        } while ($plan !== $this->bytes());

        return $set;
    }

    public function put(ChangeSet $set): void
    {
        $this->files->replace("$this->folder/$set->id.json", $set->toJson());
    }

    /** @param ?string $id null for none; one that isn't there is gone already */
    public function drop(?string $id): void
    {
        if ($id !== null && is_file("$this->folder/$id.json") && !unlink("$this->folder/$id.json")) {
            throw new \RuntimeException("Could not delete pending/$id.json.");
        }
    }

    /**
     * Writes and drops several sets as one step.
     *
     * @param list<ChangeSet> $put
     * @param list<string> $drop IDs
     * @param ?array{string, string} $follow the draft that preview links show, and the one they are to show from now on
     * @param ?array{string, string} $done the key of the upload that this is the end of, and who sent it
     */
    public function together(array $put, array $drop = [], ?array $follow = null, ?array $done = null): void
    {
        if ($follow === null && $done === null && count($put) + count($drop) <= 1) {
            array_map($this->put(...), $put);
            array_map($this->drop(...), $drop);

            return;
        }
        $this->write(['publishes' => null, 'was' => null, 'put' => $put, 'drop' => $drop, 'follow' => $follow, 'done' => $done]);
        $this->settle();
    }

    /**
     * Begins the Publish of $set, which was not pending or was $was, and with which $put and $drop come true.
     * ends() ends it.
     *
     * @param list<ChangeSet> $put
     * @param list<string> $drop
     */
    public function publishes(ChangeSet $set, ?ChangeSet $was, array $put = [], array $drop = []): void
    {
        $this->write(['publishes' => $set->id, 'was' => $was, 'put' => $put, 'drop' => $drop, 'follow' => null, 'done' => null]);
        $this->put($set);
    }

    /** Ends what publishes() began: carried out when the set is live, void when it is not. One that $waits stays as the Publish left it, such as with its conflicts. */
    public function ends(bool $waits): void
    {
        if ($waits) {
            unlink($this->plan);
        } else {
            $this->settle();
        }
    }

    /** Carries out what a plan says, or what is left of it. Safe to repeat. */
    public function settle(): void
    {
        $bytes = $this->bytes();
        if ($bytes === null) {
            return;
        }
        $plan = $this->decoded($bytes);
        foreach ($this->changed($plan) as $id => $set) {
            if ($set === null) {
                $this->drop($id);
            } else {
                $this->put($set);
            }
        }
        if ($plan['follow'] !== null) {
            PreviewLinks::beside(dirname($this->changes), $this)->follow(...$plan['follow']);
        }
        if ($plan['done'] !== null) {
            Receipts::done(dirname($this->changes, 2), ...$plan['done']);
        }
        TestHooks::crashPoint('together');
        unlink($this->plan);
    }

    /**
     * Gives every draft one record. A release from before 2027 kept what a person wrote on a Page about the files it
     * shows in their draft of the Page. It is their draft of each file, and where they had one already that says
     * something else at the same place, the one saved last holds, as it does from now on. What it beats is theirs in
     * the trash, like a draft they discarded, so nothing they saved is gone.
     *
     * A draft keeps its ID and its `rev`, so a tab that is open on it saves on.
     */
    public function oneRecordEach(): void
    {
        $drafts = [];
        foreach ($this->all() as $set) {
            if ($set->isDraft() && $set->reverts() === null && !$set->addsFiles()) {
                $drafts[$set->id] = $set;
            }
        }
        // When what holds in a file's draft was saved, once a later one joined it.
        [$put, $drop, $savedAt] = [[], [], []];
        foreach ($drafts as $draft) {
            $byRecord = $draft->byRecord();
            $own = array_shift($byRecord) ?? [];
            foreach ($byRecord as $file => $changes) {
                $ofFile = array_values(array_filter($put + $drafts, static fn (ChangeSet $set): bool => $set->isEditingOf($draft->author, (string) $file)))[0] ?? null;
                $isLater = strcmp((string) $draft->updatedAt(), $savedAt[$ofFile?->id] ?? (string) $ofFile?->updatedAt()) > 0;
                if ($isLater && $ofFile !== null) {
                    $savedAt[$ofFile->id] = (string) $draft->updatedAt();
                }
                [$held, $beaten] = self::joined($ofFile->changes ?? [], $changes, $isLater);
                $next = $ofFile === null ? $draft->leftWith(Ids::newChangeSet(), $changes) : $ofFile->withChanges($held);
                $put[$next->id] = $next;
                if ($beaten !== []) {
                    $lost = ($isLater && $ofFile !== null ? $ofFile : $draft)->leftWith(Ids::newChangeSet(), $beaten)->droppedByAuthor(TestHooks::now());
                    $put[$lost->id] = $lost;
                }
            }
            if ($byRecord !== [] && $own === []) {
                $drop[] = $draft->id;
            } elseif ($byRecord !== []) {
                $put[$draft->id] = $draft->withChanges($own);
            }
        }
        if ($put !== [] || $drop !== []) {
            $this->together(array_values($put), $drop);
        }
    }

    /**
     * @param list<FieldChange> $changes
     * @param list<FieldChange> $more
     * @param bool $isLater whether $more holds where both change the same
     * @return array{list<FieldChange>, list<FieldChange>} all of both, and of the one that does not hold what says something else at the same place
     */
    private static function joined(array $changes, array $more, bool $isLater): array
    {
        $at = static fn (FieldChange $change): string => "$change->field $change->lang";
        $byPlace = array_combine(array_map($at, $changes), $changes);
        $beaten = [];
        foreach ($more as $change) {
            $there = $byPlace[$at($change)] ?? null;
            if ($there !== null && !Json::equal($there->after, $change->after)) {
                $beaten[] = $isLater ? $there : $change;
            }
            if ($isLater || $there === null) {
                $byPlace[$at($change)] = $there === null ? $change : new FieldChange($change->page, $change->field, $change->lang, $there->before, $change->after);
            }
        }

        return [array_values(array_filter($byPlace, static fn (FieldChange $change): bool => !Json::equal($change->before, $change->after))), $beaten];
    }

    /**
     * What $plan makes of the sets it names.
     *
     * @param Plan $plan
     * @return array<string, ?ChangeSet> by ID, null for one that is not pending
     */
    private function changed(array $plan): array
    {
        if ($plan['publishes'] !== null && !$this->isHead($plan['publishes'])) {
            return [$plan['publishes'] => $plan['was']];
        }

        return array_combine(array_column($plan['put'], 'id'), $plan['put']) + array_fill_keys($plan['drop'], null) + ($plan['publishes'] === null ? [] : [$plan['publishes'] => null]);
    }

    /** Whether the set $id went live. Nothing else did since: whoever holds the Site lock settles a plan before anything goes to the log. */
    private function isHead(string $id): bool
    {
        $head = $this->log->head();

        return $head > 0 && $this->log->changeSet($head)?->id === $id;
    }

    /** @param Plan $plan */
    private function write(array $plan): void
    {
        $json = static fn (ChangeSet $set): mixed => Json::decode($set->toJson());
        $this->files->replace($this->plan, Json::encode(['was' => $plan['was'] === null ? null : $json($plan['was']), 'put' => array_map($json, $plan['put'])] + $plan));
    }

    private function bytes(): ?string
    {
        $bytes = is_file($this->plan) ? @file_get_contents($this->plan) : false;

        return $bytes === false ? null : $bytes;
    }

    /** @return Plan */
    private function decoded(string $bytes): array
    {
        $plan = Json::decode($bytes);
        if (!$plan instanceof \stdClass) {
            throw new ContentError('content/.changes/together.json is not a JSON object.');
        }
        $set = fn (mixed $json): ChangeSet => ChangeSet::fromJson(Json::encode($json), 'together.json', $this->sourceLanguage);
        $strings = static fn (mixed $list): array => array_values(array_filter(is_array($list) ? $list : [], is_string(...)));
        $follow = $strings($plan->follow ?? null);
        $done = $strings($plan->done ?? null);

        return [
            'publishes' => is_string($plan->publishes ?? null) ? $plan->publishes : null,
            'was' => isset($plan->was) ? $set($plan->was) : null,
            'put' => array_map($set, array_values(is_array($plan->put ?? null) ? $plan->put : [])),
            'drop' => $strings($plan->drop ?? null),
            'follow' => isset($follow[0], $follow[1]) ? [$follow[0], $follow[1]] : null,
            'done' => isset($done[0], $done[1]) ? [$done[0], $done[1]] : null,
        ];
    }

    private function read(string $id): ?ChangeSet
    {
        $json = @file_get_contents("$this->folder/$id.json");

        return $json === false ? null : ChangeSet::fromJson($json, "pending/$id.json", $this->sourceLanguage);
    }
}
