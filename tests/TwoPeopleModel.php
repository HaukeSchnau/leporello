<?php

declare(strict_types=1);

namespace Leporello\Tests;

/**
 * What must be there after each step of TwoPeopleTest: what is online, what each person's drafts hold, what waits for its
 * time, what they discarded, and which undoings wait for an answer. It knows the rules a person knows and nothing of
 * how the server keeps them.
 *
 * A change goes by its place, `<record> <field>`, and is its value before and after. Values are JSON. A person has one
 * draft of each record. What they write on the Page about a photo it shows is their draft of the photo.
 *
 * @phpstan-type Changes array<string, array{string, string}>
 * @phpstan-type Entry array{changes: Changes, reverts: ?int, undoable: bool, by: string}
 * @phpstan-type Waiting array{changes: Changes, start: ?int, end: ?int, reverts: ?int, isStuck: bool}
 */
class TwoPeopleModel
{
    /** @var array<string, string> by place */
    public array $live = [];

    /** @var array<string, array<string, Changes>> by person and record */
    public array $drafts = ['anna' => [], 'ben' => []];

    /** @var array<string, list<Changes>> what each person discarded, a press each, the last one last */
    public array $dropped = ['anna' => [], 'ben' => []];

    /** @var list<Waiting> what waits for its time */
    public array $scheduled = [];

    /** @var list<Entry> what went online, the oldest first */
    public array $log = [];

    /** How many drafts were taken over, whose authors hear of it. */
    public int $taken = 0;

    /** @var array<string, array<int, Changes>> the undoings that wait for each person's answer, by the entry they undo: what each puts back */
    public array $asked = ['anna' => [], 'ben' => []];

    /**
     * @param string $page the Page they work on
     * @param list<string> $files the photos it may show, and the document
     */
    public function __construct(public readonly string $page, public readonly array $files) {}

    public static function recordOf(string $place): string
    {
        return explode(' ', $place)[0];
    }

    public static function isFile(string $record): bool
    {
        return str_starts_with($record, 'md_');
    }

    /**
     * @param Changes $changes
     * @return array<string, Changes> by record, that of the first change first
     */
    public static function byRecord(array $changes): array
    {
        $byRecord = [];
        foreach ($changes as $place => $change) {
            $byRecord[self::recordOf($place)][$place] = $change;
        }

        return $byRecord;
    }

    /** @return list<string> the photos the Page shows as $person's draft of it has it */
    public function shown(string $person): array
    {
        $place = "$this->page bild";
        $photo = json_decode($this->drafts[$person][$this->page][$place][1] ?? $this->live[$place]);

        return is_string($photo) ? [$photo] : [];
    }

    /** @return list<string> the records whose drafts make up $person's draft of $record as their panel shows it, that of the record first */
    public function parts(string $person, string $record): array
    {
        $files = $record === $this->page ? $this->shown($person) : [];
        sort($files);

        return array_values(array_filter([$record, ...$files], fn (string $part): bool => isset($this->drafts[$person][$part]) && ($part === $record || !$this->changesItsFile($this->drafts[$person][$part]))));
    }

    /** @return Changes $person's draft of $record as their panel shows it: for the Page, with what they have open about the photo it shows */
    public function whole(string $person, string $record): array
    {
        return array_merge([], ...array_map(fn (string $part): array => $this->drafts[$person][$part], $this->parts($person, $record)));
    }

    /**
     * Whether a draft exchanges or deletes its file. Then it goes online there, and no Page says anything about the file meanwhile.
     *
     * @param Changes $changes
     */
    public function changesItsFile(array $changes): bool
    {
        return array_filter(array_keys($changes), static fn (string $place): bool => str_contains($place, ' $')) !== [];
    }

    /**
     * What someone types at $record: a value for each place. On the Page that may be a place of a photo, which is
     * their draft of the photo. A place that was changed before keeps what it was changed from.
     *
     * @param array<string, string> $values
     * @return bool whether it is saved: nothing is while the photo has a new version waiting
     */
    public function type(string $person, string $record, array $values): bool
    {
        foreach ($values as $place => $value) {
            $at = self::recordOf($place);
            if ($at !== $record && $this->changesItsFile($this->drafts[$person][$at] ?? [])) {
                return false;
            }
        }
        foreach ($values as $place => $value) {
            $at = self::recordOf($place);
            $changes = $this->drafts[$person][$at] ?? [];
            $changes[$place] = [$changes[$place][0] ?? $this->live[$place], $value];
            $this->holds($person, $at, $changes);
        }

        return true;
    }

    /** What a change that $person makes at $place builds on: what they changed there before was changed from, else what is online. */
    public function before(string $person, string $record, string $place): string
    {
        return $this->drafts[$person][self::recordOf($place)][$place][0] ?? $this->live[$place];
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
     * $person's draft of $record leaves their hands as one set: it goes online, waits for its time or is discarded.
     *
     * @return Changes
     */
    public function leaves(string $person, string $record): array
    {
        $changes = $this->whole($person, $record);
        foreach ($this->parts($person, $record) as $part) {
            unset($this->drafts[$person][$part]);
        }

        return $changes;
    }

    /**
     * A set is $person's drafts again, one of each record it changes.
     *
     * @param Changes $changes
     * @return bool whether it is: not while they have a draft of one of those records
     */
    public function comesBack(string $person, array $changes): bool
    {
        $byRecord = self::byRecord($changes);
        if (array_intersect_key($byRecord, $this->drafts[$person]) !== []) {
            return false;
        }
        foreach ($byRecord as $record => $of) {
            $this->holds($person, $record, $of);
        }

        return true;
    }

    /**
     * $person has chosen at each place of their draft of $record that a colleague changed since, and $changes is what
     * is left of it: of each record its part. What they wrote about a photo they let go of stays where it was.
     *
     * @param Changes $changes
     * @return bool whether it is decided
     */
    public function resolves(string $person, string $record, array $changes): bool
    {
        foreach ($this->parts($person, $record) as $part) {
            $this->holds($person, $part, array_filter($changes, static fn (string $place): bool => self::recordOf($place) === $part, ARRAY_FILTER_USE_KEY));
        }

        return true;
    }

    /**
     * The record a set is about that left a person's hands: that of its first change.
     *
     * @param Changes $changes
     */
    public function about(array $changes): string
    {
        return self::recordOf((string) array_key_first($changes));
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
    public function goesLive(array $changes, string $by, ?int $reverts = null, bool $undoable = true): void
    {
        foreach ($changes as $place => [, $after]) {
            $this->live[$place] = $after;
        }
        $this->log[] = ['changes' => $changes, 'reverts' => $reverts, 'undoable' => $undoable, 'by' => $by];
    }

    /**
     * $person takes over what the other has open on $record.
     *
     * @return ?Changes what stays with the other, since both changed the same there; null when that is all of it, and nothing moves
     */
    public function takesOver(string $person, string $other, string $record): ?array
    {
        $own = $this->drafts[$person][$record] ?? [];
        $theirs = $this->drafts[$other][$record];
        $left = array_filter($theirs, static fn (array $change, string $place): bool => isset($own[$place]) && $own[$place][1] !== $change[1], ARRAY_FILTER_USE_BOTH);
        if ($left !== [] && array_diff_key($theirs, $own) === []) {
            return null;
        }
        $this->holds($person, $record, $own + $theirs);
        $this->holds($other, $record, $left);
        $this->taken++;

        return $left;
    }

    /**
     * What of the entry $at can be undone from $record: all of it, or with $alone what it changed there, which for the
     * Page and an entry that only described photos is the photo it shows.
     *
     * @return Changes none when it cannot be undone from there
     */
    public function scope(int $at, string $record, bool $alone): array
    {
        $changes = $this->log[$at]['changes'];
        $isOfFiles = array_filter(array_keys($changes), static fn (string $place): bool => !self::isFile(self::recordOf($place)) || str_ends_with($place, ' $media')) === [];
        if ($alone && (self::isFile($record) || $isOfFiles)) {
            $there = self::isFile($record) ? [$record] : array_filter([json_decode($this->live["$this->page bild"])], is_string(...));
            $changes = array_filter($changes, static fn (string $place): bool => in_array(self::recordOf($place), $there, true), ARRAY_FILTER_USE_KEY);
        }
        $isAbout = $changes !== [] && (self::recordOf((string) array_key_first($changes)) === $record || $isOfFiles);

        return $isAbout ? $changes : [];
    }

    /**
     * What undoing $scope of the entry $at puts back: the other way round, what no undoing before has. One that only
     * described photos leaves the rest to be undone.
     *
     * @param Changes $scope
     * @return Changes
     */
    public function inverse(int $at, array $scope): array
    {
        foreach ($this->log as $entry) {
            if ($entry['reverts'] === $at) {
                $records = array_map(self::recordOf(...), array_keys($entry['changes']));
                $isOfFiles = array_filter($records, static fn (string $record): bool => !self::isFile($record)) === [];
                $scope = $isOfFiles ? array_filter($scope, static fn (string $place): bool => !in_array(self::recordOf($place), $records, true), ARRAY_FILTER_USE_KEY) : [];
            }
        }

        return array_map(static fn (array $change): array => [$change[1], $change[0]], $scope);
    }

    /** @return array<string, array<string, Changes>> what each person's panel shows as their draft of each record */
    public function views(): array
    {
        $views = [];
        foreach (array_keys($this->drafts) as $person) {
            $views[$person] = array_filter(array_combine([$this->page, ...$this->files], array_map(fn (string $record): array => self::sorted($this->whole($person, $record)), [$this->page, ...$this->files])));
        }

        return $views;
    }

    /**
     * A new version of $file is what $person's draft of it exchanges the one online for. The photo's point stays while
     * the new version has the shape it was chosen on, and goes when the one online lies on another.
     *
     * @param \Closure(string, string): bool $alike whether two versions have the same shape
     */
    public function exchanges(string $person, string $file, string $version, \Closure $alike): void
    {
        $held = $this->drafts[$person][$file] ?? [];
        [$at, $point] = ["$file \$file", "$file focus"];
        $changes = array_diff_key($held, [$at => true, $point => true]);
        if ($this->live[$at] !== $version) {
            $changes[$at] = [isset($held[$at]) && $held[$at][0] !== $version ? $held[$at][0] : $this->live[$at], $version];
        }
        $online = $this->live[$point] ?? 'null';
        if (isset($held[$point]) && $held[$point][1] !== 'null' && $alike($held[$at][1] ?? $this->live[$at], $version)) {
            $changes[$point] = $held[$point];
        } elseif ($online !== 'null' && !$alike($this->live[$at], $version)) {
            $changes[$point] = [$online, 'null'];
        }
        $this->holds($person, $file, $changes);
    }

    /**
     * What a person can check, as text.
     *
     * @param ?array<string, array<string, Changes>> $views what the panels show, when that is not worked out from the drafts
     * @param ?list<string> $about the record that each set is about which waits or was discarded, as the panel says it
     */
    public function said(?array $views = null, ?array $about = null): string
    {
        return (string) json_encode([
            'live' => self::sorted($this->live),
            'drafts' => array_map(static fn (array $drafts): \stdClass => (object) $drafts, $views ?? $this->views()),
            'dropped' => array_map(self::sets(...), $this->dropped),
            'scheduled' => self::sets(array_column($this->scheduled, 'changes')),
            'about' => $about ?? self::inAnyOrder(array_map($this->about(...), [...array_column($this->scheduled, 'changes'), ...array_merge(...array_values($this->dropped))])),
            'log' => count($this->log),
            'taken' => $this->taken,
            // The places each question is about that waits for an answer.
            'asked' => array_map(static fn (array $asked): array => self::inAnyOrder(array_map(static fn (array $back): string => implode(', ', array_keys(self::sorted($back))), array_values($asked))), $this->asked),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param list<Changes> $sets
     * @return list<Changes> in one order, whichever they came in
     */
    private static function sets(array $sets): array
    {
        $all = [];
        foreach ($sets as $set) {
            $all[] = self::sorted($set);
        }
        usort($all, self::inOrder(...));

        return $all;
    }

    /**
     * @param list<string> $records
     * @return list<string>
     */
    public static function inAnyOrder(array $records): array
    {
        sort($records);

        return $records;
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
