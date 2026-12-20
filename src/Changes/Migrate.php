<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\AtomicFiles;
use Leporello\Content\Ids;
use Leporello\Content\Pages;
use Leporello\ContentError;
use Leporello\SiteFiles;
use Leporello\TestHooks;

/**
 * Brings the Site's Content to a format, one step at a time. Each step is one Change set by
 * `system:migrate` through the Publish journal, planned from the Pages as they are. A run cut short
 * before its commit leaves at most a plan, which the next run plans again. One cut short after the
 * commit is finished by the next lock holder, whoever it is.
 *
 * @phpstan-type Step array{id: string, seq: int, from: int, to: int, pages: int}
 * @phpstan-type Answer array{format: int, steps: list<Step>}
 */
final readonly class Migrate
{
    private string $changes;

    /** @param string $content the Site's `content/` folder */
    public function __construct(private string $content, private Publish $publish, private Migrations $migrations)
    {
        $this->changes = "$content/.changes";
    }

    /**
     * Whether the Content is at this release's format, once a request has migrated it if it was
     * behind: the first request after a Deploy does. Not while another process holds the Site lock,
     * most likely an earlier request migrating, nor when the migration fails.
     */
    public static function caughtUp(SiteFiles $site): bool
    {
        $migrations = Migrations::shipped();
        if (!self::isBehind($site->content, $migrations)) {
            return true;
        }
        try {
            return (new self($site->content, Publish::of($site, $site->schema()), $migrations))->ifFree() !== null;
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
     * Brings the Content to the release's format, unless another process holds the Site lock.
     *
     * @return ?Answer null when the lock was taken
     */
    public function ifFree(): ?array
    {
        return $this->publish->holdIfFree(fn (): array => $this->locked($this->migrations->format()))[0] ?? null;
    }

    /** @return Answer */
    private function locked(int $target): array
    {
        if ($target < 1 || $target > $this->migrations->format()) {
            throw new ContentError("This release migrates Content between format 1 and {$this->migrations->format()}, not to $target.");
        }
        foreach (glob("$this->changes/pending/mg_*.json") ?: [] as $plan) {
            if (!unlink($plan)) {
                throw new \RuntimeException("Could not delete the unfinished plan $plan.");
            }
        }
        $pages = new Pages($this->content, new AtomicFiles("$this->changes/tmp"));
        $steps = [];
        while (($from = ChangeSet::siteFormat($this->changes)) !== $target) {
            $migration = $this->migrations->step($from, $from < $target ? $from + 1 : $from - 1);
            $plan = $migration->plan($pages, $this->changes, Ids::new('mg'), TestHooks::now());
            $seq = $this->publish->goLive($plan);
            $steps[] = ['id' => $plan->id, 'seq' => $seq, 'from' => $from, 'to' => $migration->to, 'pages' => count($plan->changes)];
        }

        return ['format' => $target, 'steps' => $steps];
    }
}
