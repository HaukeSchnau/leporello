<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\AtomicFiles;
use Leporello\ContentError;
use Leporello\Media\Library;
use Leporello\Render\Redirects;
use Leporello\SiteFiles;

/**
 * Deletes the oldest history, once the Fleet has a copy of it: whole log buckets from the oldest end,
 * never the bucket that holds the head. History then reaches back to the oldest kept entry, and replay
 * from there still lands on `page.json`.
 *
 * Two things outlive the pruned entries. The old URLs only they know of are kept, so their redirects
 * stay. The media bytes of a version that only they name are deleted, because nothing kept can show
 * that version again; a version that a kept entry, a pending Change set or a file's record names
 * stays, so a draft that brings an old version back can still go live.
 *
 * Each step can be repeated, in this order: the URLs, the bytes, then the buckets, oldest first. So a
 * Prune cut short finishes when it runs again.
 *
 * @phpstan-type Answer array{pruned: list<string>, oldest: int, head: int, purged: list<string>}
 */
final readonly class Prune
{
    public function __construct(private SiteFiles $site, private Publish $publish) {}

    /**
     * @param int $through the newest seq that may go, such as the newest one the Fleet has
     * @return Answer the deleted buckets and media files, and the oldest and newest seq left
     */
    public function __invoke(int $through): array
    {
        return $this->publish->hold(function () use ($through): array {
            $log = new ChangeLog("{$this->site->content}/.changes/log", new AtomicFiles("{$this->site->content}/.changes/tmp"));
            // The end of a planned change asks who approved that change, which its entry says.
            foreach (glob("{$this->site->content}/.changes/pending/rv_*.json") ?: [] as $file) {
                $planned = $log->seqOf('cs_' . substr(basename($file, '.json'), 3));
                $through = min($through, $planned === null ? $through : $planned - 1);
            }
            $last = $log->prunableThrough($through);
            [$pruned, $purged] = [[], []];
            if ($last > 0) {
                Redirects::keepPruned($this->site, $last);
                $purged = $this->purgeMedia($log, $last);
                $pruned = $log->deleteThrough($last);
            }

            return ['pruned' => $pruned, 'oldest' => $log->oldest(), 'head' => $log->head(), 'purged' => $purged];
        });
    }

    /** @return list<string> the deleted media files, as paths in the Site, sorted */
    private function purgeMedia(ChangeLog $log, int $last): array
    {
        $library = Library::of($this->site);
        [$pruned, $kept] = [[], []];
        foreach ($log->entries() as [$seq, , $changes]) {
            foreach (array_filter($changes, MediaChanges::addresses(...)) as $change) {
                foreach (MediaChanges::versions($change) as $name) {
                    if ($seq <= $last) {
                        $pruned[$change->page][$name] = true;
                    } else {
                        $kept[$change->page][$name] = true;
                    }
                }
            }
        }
        foreach (glob("{$this->site->content}/.changes/pending/*.json") ?: [] as $file) {
            try {
                $set = ChangeSet::fromJson((string) file_get_contents($file), 'pending/' . basename($file), $this->site->schema()->sourceLanguage());
            } catch (ContentError) {
                // `check` reports a pending set that does not read, and pruning keeps no bytes for it.
                continue;
            }
            foreach (array_filter($set->changes, MediaChanges::addresses(...)) as $change) {
                foreach (MediaChanges::versions($change) as $name) {
                    $kept[$change->page][$name] = true;
                }
            }
        }
        foreach ($library->ids() as $id) {
            $current = $library->get($id)?->file()['name'];
            if ($current !== null) {
                $kept[$id][$current] = true;
            }
        }
        $purged = [];
        foreach ($pruned as $id => $names) {
            foreach (array_keys(array_diff_key($names, $kept[$id] ?? [])) as $name) {
                array_push($purged, ...$library->purge($id, (string) $name));
            }
        }
        sort($purged);

        return $purged;
    }
}
