<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\ContentError;
use Leporello\Json;

/** A live Change set as the Change log holds it. Only what recovery and lookups need is read. */
final readonly class LogEntry
{
    /** @param list<FieldChange> $changes */
    private function __construct(
        public int $seq,
        public string $id,
        public array $changes,
    ) {}

    /** @throws \JsonException when the file is not JSON, which a crash during a create by `fopen` leaves */
    public static function fromJson(string $json, string $path): self
    {
        $entry = Json::decode($json);
        if (
            !$entry instanceof \stdClass
            || !is_int($entry->seq ?? null)
            || !is_string($entry->id ?? null)
            || !is_array($entry->changes ?? null)
        ) {
            throw new ContentError("$path needs seq, id and changes.");
        }
        $changes = [];
        foreach (array_values($entry->changes) as $i => $change) {
            $changes[] = FieldChange::fromJson($change, "$path changes[$i]");
        }

        return new self($entry->seq, $entry->id, $changes);
    }
}
