<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\AtomicFiles;
use Leporello\Content\Ids;
use Leporello\ContentError;
use Leporello\Json;
use Leporello\TestHooks;

/**
 * Records drift as a Change set by `sync`, with the log's value as `before` and the hand-edited
 * value as `after`. The edit is already in `page.json`, so committing the log entry is the whole
 * Publish: there is nothing to apply and no pending file to delete. It holds the lock through
 * Publish, so a half-applied head is finished first and never mistaken for drift.
 *
 * @phpstan-type Answer array{result: 'clean'}|array{result: 'live', id: string, seq: int}
 */
final readonly class Adopt
{
    private string $changes;

    /** @param string $content the Site's `content/` folder */
    public function __construct(private string $content, private string $sourceLanguage, private Publish $publish)
    {
        $this->changes = "$content/.changes";
    }

    /** @return Answer */
    public function __invoke(): array
    {
        return $this->publish->hold(function (): array {
            $drift = (new Drift($this->content, $this->sourceLanguage))->find();
            if ($drift === []) {
                return ['result' => 'clean'];
            }
            $changeSet = ChangeSet::bySync(Ids::newChangeSet(), $this->format(), array_map(
                static fn (array $finding) => new FieldChange($finding['page'], $finding['field'], $finding['lang'], $finding['after'], $finding['now']),
                $drift,
            ));

            $log = new ChangeLog("$this->changes/log", new AtomicFiles("$this->changes/tmp"));
            $seq = $log->head() + 1;
            if (!$log->commit($seq, $changeSet->toLogEntry($seq, TestHooks::now()))) {
                throw new \RuntimeException("The log already has seq $seq, though the Site lock is held.");
            }

            return ['result' => 'live', 'id' => $changeSet->id, 'seq' => $seq];
        });
    }

    private function format(): int
    {
        $json = @file_get_contents("$this->changes/format.json");
        $format = $json === false ? null : Json::decode($json);
        if (!$format instanceof \stdClass || !is_int($format->format ?? null)) {
            throw new ContentError('content/.changes/format.json must hold the Site\'s content format.');
        }

        return $format->format;
    }
}
