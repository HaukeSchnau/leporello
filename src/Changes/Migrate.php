<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\AtomicFiles;
use Leporello\Content\Ids;
use Leporello\Content\Pages;
use Leporello\ContentError;
use Leporello\Json;
use Leporello\SiteFiles;
use Leporello\TestHooks;

/**
 * Brings the Site's Content to a format, one step at a time. Each step is one Change set by
 * `system:migrate` through the Publish journal, planned from the Pages as they are. A run cut short
 * before its commit leaves at most a plan, which the next run plans again. One cut short after the
 * commit is finished by the next lock holder, whoever it is. The answer's `setAside` names every pending
 * Change set the format has no place for (Migration::SET_ASIDE), each of its changes as `<Page ID> <field>`.
 *
 * @phpstan-type Step array{id: string, seq: int, from: int, to: int, pages: int}
 * @phpstan-type SetAside array{id: string, status: string, author: string, publishAt: ?string, changes: list<string>}
 * @phpstan-type Answer array{format: int, steps: list<Step>, setAside: list<SetAside>}
 */
final readonly class Migrate
{
    /**
     * In `storage/`: `{"release": <ID>}` names the release a rollback is taking the Content below the
     * format of. That release must not migrate it back up while it still answers requests.
     */
    public const string ROLLBACK_FILE = 'rollback.json';

    private string $changes;

    /** @param string $content the Site's `content/` folder */
    public function __construct(private string $content, private Publish $publish, private Migrations $migrations)
    {
        $this->changes = "$content/.changes";
    }

    /**
     * Whether the Content is at this release's format, once a request has migrated it if it was
     * behind: the first request after a Deploy does. Not while another process holds the Site lock,
     * most likely an earlier request migrating, nor when the migration fails, nor while a rollback
     * takes the Content back below this release's format.
     */
    public static function caughtUp(SiteFiles $site): bool
    {
        $migrations = Migrations::shipped();
        if (!self::isBehind($site->content, $migrations)) {
            return true;
        }
        try {
            return (new self($site->content, Publish::of($site, $site->schema()), $migrations))->ifFree($site) !== null;
        } catch (\Throwable $e) {
            error_log("Leporello: migrating the Content failed: $e");

            return false;
        }
    }

    /** Whether the Site's Content is at an older format than this release needs. */
    private static function isBehind(string $content, Migrations $migrations): bool
    {
        return ChangeSet::siteFormat("$content/.changes") < $migrations->format();
    }

    /**
     * @param ?int $target the format to go to, up or down; the release's own by default
     * @return Answer
     */
    public function __invoke(?int $target = null): array
    {
        return $this->publish->hold(fn (): array => $this->locked($target ?? $this->migrations->format()));
    }

    /**
     * Brings the Content to the release's format, unless another process holds the Site lock or a
     * rollback holds this release back. The rollback's mark is read under the lock, which the
     * rollback's own migration holds when it writes it.
     *
     * @return ?Answer null when the lock was taken or the release is held back
     */
    public function ifFree(SiteFiles $site): ?array
    {
        return $this->publish->holdIfFree(fn (): ?array => self::isHeldBack($site) ? null : $this->locked($this->migrations->format()))[0] ?? null;
    }

    /**
     * Takes the Content down to $target for a rollback away from the release that runs, which from
     * then on leaves it there.
     *
     * @return Answer
     */
    public function rollBack(SiteFiles $site, int $target): array
    {
        return $this->publish->hold(function () use ($site, $target): array {
            self::holdBack($site);

            return $this->locked($target);
        });
    }

    /** Keeps the release that runs from migrating the Content up again, since a rollback takes it below its format. */
    public static function holdBack(SiteFiles $site): void
    {
        (new AtomicFiles($site->storage('tmp')))->replace($site->storagePath(self::ROLLBACK_FILE), Json::encode(['release' => basename($site->code)]));
    }

    private static function isHeldBack(SiteFiles $site): bool
    {
        $mark = json_decode((string) @file_get_contents($site->storagePath(self::ROLLBACK_FILE)), true);

        return is_array($mark) && ($mark['release'] ?? null) === basename($site->code);
    }

    /** @return Answer */
    private function locked(int $target): array
    {
        if ($target < 1 || $target > $this->migrations->format()) {
            throw new ContentError("This release migrates Content between format 1 and {$this->migrations->format()}, not to $target.");
        }
        // Every step first, so one that cannot be reversed stops the run before it writes anything.
        $migrations = [];
        for ($from = ChangeSet::siteFormat($this->changes); $from !== $target; $from += $from < $target ? 1 : -1) {
            $migrations[] = $this->migrations->step($from, $from < $target ? $from + 1 : $from - 1);
        }
        foreach (glob("$this->changes/pending/mg_*.json") ?: [] as $plan) {
            if (!unlink($plan)) {
                throw new \RuntimeException("Could not delete the unfinished plan $plan.");
            }
        }
        $pages = new Pages($this->content, new AtomicFiles("$this->changes/tmp"));
        $steps = [];
        foreach ($migrations as $migration) {
            $plan = $migration->plan($pages, new ChangeLog("$this->changes/log", new AtomicFiles("$this->changes/tmp")), $this->changes, Ids::new('mg'), TestHooks::now());
            $seq = $this->publish->goLive($plan);
            $steps[] = ['id' => $plan->id, 'seq' => $seq, 'from' => $migration->from, 'to' => $migration->to, 'pages' => count($plan->changes)];
        }

        $setAside = array_map(static fn (ChangeSet $set): array => [
            'id' => $set->id,
            'status' => $set->status,
            'author' => $set->author,
            'publishAt' => $set->publishAt(),
            'changes' => array_map(static fn (FieldChange $change): string => "$change->page $change->field", $set->changes),
        ], array_values(Migration::sets("$this->changes/" . Migration::SET_ASIDE)));

        return ['format' => $target, 'steps' => $steps, 'setAside' => $setAside];
    }
}
