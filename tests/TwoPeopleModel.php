<?php

declare(strict_types=1);

namespace Leporello\Tests;

/**
 * What must be there after each step of TwoPeopleTest: what is online, what each person's drafts hold, what waits for its
 * time, and what they discarded. It knows the rules a person knows and nothing of how the server keeps them.
 *
 * A change goes by its place, `<record> <field>`, and is its value before and after. Values are JSON.
 *
 * @phpstan-type Changes array<string, array{string, string}>
 * @phpstan-type Entry array{changes: Changes, reverts: ?int, undoable: bool}
 */
final class TwoPeopleModel
{
    /** @var array<string, string> by place */
    public array $live = [];

    /** @var array<string, array<string, Changes>> by person and record */
    public array $drafts = ['anna' => [], 'ben' => []];

    /** @var array<string, list<array{string, Changes}>> the drafts each person discarded, with their record, the last one last */
    public array $dropped = ['anna' => [], 'ben' => []];

    /** @var list<array{record: string, changes: Changes, start: ?int, end: ?int, reverts: ?int, isStuck: bool}> what waits for its time */
    public array $scheduled = [];

    /** @var list<Entry> what went online, the oldest first */
    public array $log = [];

    /** How many drafts were taken over, whose authors hear of it. */
    public int $taken = 0;

    /**
     * What someone types: a value for each place. One that was changed before keeps what it was changed from.
     *
     * @param array<string, string> $values
     */
    public function type(string $person, string $record, array $values): void
    {
        $changes = $this->drafts[$person][$record] ?? [];
        foreach ($values as $place => $value) {
            $changes[$place] = [$changes[$place][0] ?? $this->live[$place], $value];
        }
        $this->holds($person, $record, $changes);
    }

    /** @param Changes $changes what $person's draft of $record holds now */
    public function holds(string $person, string $record, array $changes): void
    {
        $changes = array_filter($changes, static fn (array $change): bool => $change[0] !== $change[1]);
        ksort($changes);
        unset($this->drafts[$person][$record]);
        if ($changes !== []) {
            $this->drafts[$person][$record] = $changes;
            ksort($this->drafts[$person]);
        }
    }

    /**
     * @param Changes $changes
     * @return list<string> the places where someone else changed what these start from
     */
    public function moved(array $changes): array
    {
        return array_keys(array_filter($changes, fn (array $change, string $place): bool => $this->live[$place] !== $change[0], ARRAY_FILTER_USE_BOTH));
    }

    /** @param Changes $changes */
    public function goesLive(array $changes, ?int $reverts = null, bool $undoable = true): void
    {
        foreach ($changes as $place => [, $after]) {
            $this->live[$place] = $after;
        }
        $this->log[] = ['changes' => $changes, 'reverts' => $reverts, 'undoable' => $undoable];
    }

    /**
     * $person takes over what the other has open on $record.
     *
     * @return bool whether anything moves: where both changed the same, each keeps their own
     */
    public function takesOver(string $person, string $other, string $record): bool
    {
        $own = $this->drafts[$person][$record] ?? [];
        $theirs = $this->drafts[$other][$record];
        $left = array_filter($theirs, static fn (array $change, string $place): bool => isset($own[$place]) && $own[$place][1] !== $change[1], ARRAY_FILTER_USE_BOTH);
        if ($left !== [] && array_diff_key($theirs, $own) === []) {
            return false;
        }
        $this->holds($person, $record, $own + $theirs);
        $this->holds($other, $record, $left);
        $this->taken++;

        return true;
    }

    /**
     * What undoing the entry $at from $record puts back: the other way round, what no undoing before has. One that only
     * described photos leaves the rest to be undone.
     *
     * @param ?string $only the record whose part of it alone is undone
     * @return Changes
     */
    public function inverse(int $at, ?string $only): array
    {
        $changes = $this->log[$at]['changes'];
        foreach ($this->log as $entry) {
            if ($entry['reverts'] === $at) {
                $isOfPhotos = array_filter(array_keys($entry['changes']), static fn (string $place): bool => str_starts_with($place, 'pg_') || str_ends_with($place, '$media')) === [];
                $changes = $isOfPhotos ? array_filter($changes, static fn (string $place): bool => str_starts_with($place, 'pg_'), ARRAY_FILTER_USE_KEY) : [];
            }
        }
        $changes = array_filter($changes, static fn (string $place): bool => $only === null || str_starts_with($place, "$only "), ARRAY_FILTER_USE_KEY);

        return array_map(static fn (array $change): array => [$change[1], $change[0]], $changes);
    }

    /** What a person can check, as text. */
    public function said(): string
    {
        $scheduled = array_map(static fn (array $set): array => [$set['record'], self::sorted($set['changes'])], $this->scheduled);
        usort($scheduled, self::inOrder(...));

        return (string) json_encode([
            'live' => self::sorted($this->live),
            'drafts' => array_map(static fn (array $drafts): \stdClass => (object) $drafts, $this->drafts),
            'dropped' => array_map(static function (array $dropped): array {
                $all = array_map(static fn (array $draft): array => [$draft[0], self::sorted($draft[1])], $dropped);
                usort($all, self::inOrder(...));

                return $all;
            }, $this->dropped),
            'scheduled' => $scheduled,
            'log' => count($this->log),
            'taken' => $this->taken,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** One order for what has none, since PHP can't compare two arrays with different keys. */
    private static function inOrder(mixed $a, mixed $b): int
    {
        return json_encode($a) <=> json_encode($b);
    }

    /**
     * @template T
     * @param array<string, T> $values
     * @return array<string, T>
     */
    public static function sorted(array $values): array
    {
        ksort($values);

        return $values;
    }
}
