<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\AtomicFiles;
use Leporello\Content\Ids;
use Leporello\Content\Page;
use Leporello\Content\Pages;
use Leporello\Media\Library;
use Leporello\TestHooks;

/**
 * Records drift as a Change set by `sync`, with the log's value as `before` and the hand-edited
 * value as `after`. The edit is already in `page.json`, so committing the log entry is the whole
 * Publish: there is nothing to apply and no pending file to delete. It holds the lock through
 * Publish, so a half-applied head is finished first and never mistaken for drift.
 *
 * With `--all` it also records, in the same set, every Page and media file the log does not hold whole and
 * every Page's place it does not know, as an importer leaves them: from then on every hand edit and every
 * later import shows as drift. Such a set is an adoption, with an `ad_` ID (ChangeSet::isAdoption()).
 *
 * @phpstan-type Answer array{result: 'clean'}|array{result: 'live', id: string, seq: int, pages?: int, media?: int}
 */
final readonly class Adopt
{
    private string $changes;

    /** @param string $content the Site's `content/` folder */
    public function __construct(private string $content, private string $sourceLanguage, private Publish $publish)
    {
        $this->changes = "$content/.changes";
    }

    /** @return Answer with `$all`, how many Pages and media files the set records */
    public function __invoke(bool $all = false): array
    {
        return $this->publish->hold(function () use ($all): array {
            $log = new ChangeLog("$this->changes/log", new AtomicFiles("$this->changes/tmp"));
            $drift = array_map(
                static fn (array $finding) => new FieldChange($finding['page'], $finding['field'], $finding['lang'], $finding['after'], $finding['now']),
                (new Drift($this->content, $this->sourceLanguage))->find(),
            );
            $unknown = $all ? $this->unknownTo($log) : [];
            $changes = [...$drift, ...$unknown];
            if ($changes === []) {
                return ['result' => 'clean'];
            }
            $changeSet = ChangeSet::bySync($unknown === [] ? Ids::newChangeSet() : Ids::new('ad'), ChangeSet::siteFormat($this->changes), $changes);

            $seq = $log->head() + 1;
            if (!$log->commit($seq, $changeSet->toLogEntry($seq, TestHooks::now()))) {
                throw new \RuntimeException("The log already has seq $seq, though the Site lock is held.");
            }
            $records = array_unique(array_column($changes, 'page'));
            $media = count(array_filter($records, Ids::isMedia(...)));

            return ['result' => 'live', 'id' => $changeSet->id, 'seq' => $seq] + ($all ? ['pages' => count($records) - $media, 'media' => $media] : []);
        });
    }

    /**
     * Every Page and media file no entry holds whole, and every Page's place no entry names, as they are now.
     * A log may know some Fields of a Page that was there before it: those entries stay, and from here on it
     * knows the rest.
     *
     * @return list<FieldChange>
     */
    private function unknownTo(ChangeLog $log): array
    {
        $known = [];
        foreach ($log->seqs() as $seq) {
            unset($changes, $change);
            [, $changes] = $log->at($seq);
            foreach ($changes as $change) {
                if (in_array($change->field, ['$page', '$path', '$media'], true)) {
                    $known[$change->page][$change->field] = true;
                }
            }
        }
        $files = new AtomicFiles("$this->changes/tmp");
        $pages = new Pages($this->content, $files);
        $unknown = [];
        foreach ($pages->paths() as $id => $path) {
            // Each on its own: a content format step records a Page whole and says nothing of its place, a move the
            // reverse. The Site Fields have no address.
            if ($id !== Page::SITE && !isset($known[$id]['$path'])) {
                $unknown[] = new FieldChange($id, '$path', null, null, $path);
            }
            if (!isset($known[$id]['$page'])) {
                $unknown[] = new FieldChange($id, '$page', null, null, $pages->decoded($id));
            }
        }
        $library = new Library(dirname($this->content) . '/media', $files);
        foreach ($library->ids() as $id) {
            if (!isset($known[$id])) {
                $unknown[] = new FieldChange($id, '$media', null, null, $library->get($id)?->decoded());
            }
        }

        return $unknown;
    }
}
