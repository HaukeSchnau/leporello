<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\AtomicFiles;
use Leporello\Content\Pages;
use Leporello\Json;
use Leporello\Render\HtmlCache;

/**
 * Applies a pending Change set to the live Site. The panel button, accepting a Proposal, the
 * scheduler and the wake-up all go through this one function. On a webspace it also re-renders
 * the Pages it touched into the HTML cache.
 *
 * @phpstan-type Answer array{result: 'live'|'already', id: string, seq: int}
 *     |array{result: 'missing', id: string}
 *     |array{result: 'conflicted', id: string, conflicts: list<array{page: string, field: string, now: mixed}>}
 */
final readonly class Publish
{
    private string $changes;
    private AtomicFiles $files;
    private Pages $pages;
    private ChangeLog $log;

    /** @param string $content the Site's `content/` folder */
    public function __construct(string $content, private string $sourceLanguage, private ?HtmlCache $cache = null)
    {
        $this->changes = "$content/.changes";
        $this->files = new AtomicFiles("$this->changes/tmp");
        $this->pages = new Pages($content, $this->files);
        foreach (['pending', 'log', 'tmp'] as $folder) {
            $path = "$this->changes/$folder";
            if (!is_dir($path) && !mkdir($path, 0777, true) && !is_dir($path)) {
                throw new \RuntimeException("Could not create $path.");
            }
        }
        $this->log = new ChangeLog("$this->changes/log", $this->files);
    }

    /** @return Answer */
    public function __invoke(string $id): array
    {
        return SiteLock::hold($this->changes, function () use ($id): array {
            $answer = $this->locked($id);
            $this->cache?->refresh();

            return $answer;
        });
    }

    /** @return Answer */
    private function locked(string $id): array
    {
        $pending = "$this->changes/pending/$id.json";
        $json = @file_get_contents($pending);
        if ($json === false) {
            $seq = $this->log->seqOf($id);

            return $seq === null ? ['result' => 'missing', 'id' => $id] : ['result' => 'already', 'id' => $id, 'seq' => $seq];
        }
        $changeSet = ChangeSet::fromJson($json, "pending/$id.json");

        $conflicts = [];
        foreach ($changeSet->changes as $change) {
            $now = $this->pages->value($change, $this->sourceLanguage);
            if (!Json::equal($now, $change->before)) {
                $conflicts[] = ['page' => $change->page, 'field' => $change->field, 'now' => $now];
            }
        }
        if ($conflicts !== []) {
            $this->files->replace($pending, $changeSet->conflicted($conflicts)->toJson());

            return ['result' => 'conflicted', 'id' => $id, 'conflicts' => $conflicts];
        }

        $seq = $this->log->head() + 1;
        if (!$this->log->commit($seq, $changeSet->toLogEntry($seq, gmdate('Y-m-d\TH:i:s\Z')))) {
            throw new \RuntimeException("The log already has seq $seq, though the Site lock is held.");
        }
        $this->apply($changeSet);
        unlink($pending);

        return ['result' => 'live', 'id' => $id, 'seq' => $seq];
    }

    /** Idempotent per Field: a value equal to `after` is done, and any other gets `after`. */
    private function apply(ChangeSet $changeSet): void
    {
        $byPage = [];
        foreach ($changeSet->changes as $change) {
            $byPage[$change->page][] = $change;
        }
        foreach ($byPage as $id => $changes) {
            $page = $before = $this->pages->get($id);
            foreach ($changes as $change) {
                if (!Json::equal($page->field($change->field), $change->after)) {
                    $page = $page->withField($change->field, $change->after);
                }
            }
            if ($page !== $before) {
                $this->cache?->forget($this->pages->path($id));
                $this->pages->write($page);
            }
        }
    }
}
