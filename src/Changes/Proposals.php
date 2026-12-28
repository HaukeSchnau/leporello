<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\AtomicFiles;
use Leporello\Content\Ids;
use Leporello\ContentError;
use Leporello\Schema\Site;
use Leporello\SiteFiles;
use Leporello\TestHooks;

/**
 * The Proposals of a Site's Assistants as a person decides on them. Accepting one is Publish's work
 * (Publish::accept()); this finds them, rejects them and resolves their conflicts. Every write
 * holds the Site lock, as every write to an existing pending file does.
 *
 * @phpstan-import-type Resolution from EditingChangeSets
 */
final readonly class Proposals
{
    private AtomicFiles $files;
    private string $changes;

    private function __construct(string $content, private Site $schema, private Publish $publish, private EditingChangeSets $sets)
    {
        $this->changes = "$content/.changes";
        $this->files = new AtomicFiles("$this->changes/tmp");
    }

    public static function of(SiteFiles $site): self
    {
        $schema = $site->schema();
        $publish = Publish::of($site, $schema);

        return new self($site->content, $schema, $publish, new EditingChangeSets($site->content, $schema, $publish));
    }

    /** @return list<ChangeSet> the Proposals that are neither live nor rejected, newest first */
    public function open(): array
    {
        $open = array_filter(iterator_to_array($this->sets->pending(), false), static fn (ChangeSet $set): bool => $set->isOpenProposal());
        usort($open, static fn (ChangeSet $a, ChangeSet $b): int => [$b->createdAt(), $b->id] <=> [$a->createdAt(), $a->id]);

        return $open;
    }

    /** @return ?array{ChangeSet, ?int} the Proposal $id, pending, or live with its seq */
    public function find(string $id): ?array
    {
        if (!Ids::isChangeSet($id)) {
            return null;
        }
        try {
            $set = $this->pending($id);
            $log = new ChangeLog("$this->changes/log", $this->files);
            $seq = $set === null ? $log->seqOf($id) : null;
            $set ??= $seq === null ? null : $log->changeSet($seq);
        } catch (ContentError) {
            return null;
        }

        return $set?->isProposal() === true ? [$set, $seq] : null;
    }

    /** Rejects the open Proposal $id. False when it is not open, such as one that went live meanwhile. */
    public function reject(string $id, string $by, ?string $reason): bool
    {
        return $this->publish->hold(function () use ($id, $by, $reason): bool {
            $set = $this->pending($id);
            if ($set?->isOpenProposal() !== true) {
                return false;
            }
            $this->publish->demand($set->changes);
            $this->write($set->rejected($by, TestHooks::now(), $reason));

            return true;
        });
    }

    /**
     * Resolves each Field of the open Proposal $id that moved on the live Site: keeping theirs drops the
     * change, keeping mine takes the live value as its new `before`. That changes its hash, so a person
     * accepts it once they saw what it became. When a live value moved again since the person chose,
     * nothing is resolved.
     *
     * @param string $hash of the Proposal the person saw
     * @param list<Resolution> $resolutions
     * @return 'resolved'|'revised'|'closed'|'movedAgain'|'nothing' `nothing` when no change would be left, and then it stays as it was
     */
    public function resolve(string $id, string $hash, array $resolutions): string
    {
        return $this->publish->hold(function () use ($id, $hash, $resolutions): string {
            $set = $this->pending($id);
            if ($set?->isOpenProposal() !== true) {
                return 'closed';
            }
            if (!hash_equals($set->hash(), $hash)) {
                return 'revised';
            }
            $this->publish->demand($set->changes);
            $resolved = $set->resolved($this->sets->moved($set), $resolutions, $this->schema->sourceLanguage());
            if ($resolved === null) {
                return 'movedAgain';
            }
            if ($resolved->changes === []) {
                return 'nothing';
            }
            $this->write($set->proposedAgain($resolved->changes));

            return 'resolved';
        });
    }

    private function pending(string $id): ?ChangeSet
    {
        $json = @file_get_contents("$this->changes/pending/$id.json");

        return $json === false ? null : ChangeSet::fromJson($json, "pending/$id.json", $this->schema->sourceLanguage());
    }

    private function write(ChangeSet $set): void
    {
        $this->files->replace("$this->changes/pending/$set->id.json", $set->toJson());
    }
}
