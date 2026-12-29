<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Seam 2: Anna and Ben work on one Page, the photos it may show and one document at random, and after each step what is
 * online and what each has open is what TwoPeopleModel says.
 *
 * What they do besides the plain steps: they choose different photos for the Page and write about them there and in the
 * library, they answer a question long after it was asked or from a tab that is out of date or wrong about what it shows, they ask for an entry
 * back from another place while a question about it waits, a request arrives a second time at any later moment, any
 * request may die at any write, and something else is erased in between. A request that died happened whole or not at
 * all, and sent again, as the panel sends it, it ends as if it had not died. A question that waits is about the places
 * the model says.
 *
 * The seeds are fixed, so a failure comes back. To look for new ones for longer:
 *
 *     LEPORELLO_RANDOM_SECONDS=1200 LEPORELLO_RANDOM_SEED=$RANDOM vendor/bin/phpunit --filter 'seed 1' tests/TwoPeopleTest.php
 *
 * LEPORELLO_RANDOM_SEEDS=17,18 plays those seeds, and LEPORELLO_RANDOM_WITHOUT='exchange,erase' leaves acts out, to look
 * past one thing for the next.
 *
 * @phpstan-import-type Changes from TwoPeopleModel
 * @phpstan-type Answer array{status: int, headers: array<string, string>, body: string}
 */
final class TwoPeopleTest extends TestCase
{
    use Editors;
    use FirstAdmin;
    use PanelClient;
    use SecondFactorLogin;
    use TestImages;
    use TestPdfs;
    use Webspace;

    private const string BROT = 'md_01JFQB00000000000000000000';
    private const string LISTE = 'md_01JFQD00000000000000000000';
    private const string BACKSTUBE = 'pg_01JFQ9ABSCHN1TTE0000000000';
    private const int STEPS = 45;

    /** What a request that changes nothing may answer: that it is done, that it is gone, or that something else is there now. */
    private const array NOTHING = [200, 201, 404, 409];

    /** @var array<string, array{cookie: string, csrf: string}> */
    private array $people;

    /** @var array<string, string> each person as Change sets name them */
    private array $names = [];
    private TwoPeopleModel $model;
    private Randomizer $random;
    private int $words = 0;

    /** @var list<string> the ID of each entry in the log, the oldest first */
    private array $ids = [];

    /** @var list<string> the photos the Page may show */
    private array $photos = [];

    /** @var array<string, array{string, string}> the versions a photo may be exchanged for, by the name each is stored under: its bytes and its shape */
    private array $versions = [];

    /** @var array<string, string> where each Page lies that someone made on the way, by its ID */
    private array $made = [];
    private bool $arranged = false;

    /** @var list<array{string, \Closure(): Answer, ?\Closure(array<mixed>): mixed, mixed, ?string}> each request that may arrive again: what it was, how to send it, what of its answer stays the same, and the ID its press gave the set it made */
    private array $sent = [];

    /** @var array<string, array<string, array{array{changeSet: ?string, rev: int, with: array<mixed>}, Changes}>> the draft of each record as a tab that the person left open named it, and what it showed of it */
    private array $tabs = [];



    /** @var array<string, array<int, array{id: string, route: string, places: list<string>}>> the undoing that waits for each person's answer on an entry, where they asked, and the places the question was about */
    private array $waiting = ['anna' => [], 'ben' => []];

    /** @var list<array{string, int, string, string, list<string>}> the questions nobody asks any more: whose, of which entry, where, the undoing that waited, and the places it was about */
    private array $closed = [];

    /** @var list<array{string, list<array<string, mixed>>, string}> what was put online about photos in one press: who, as it was sent, and the ID the press gave its set */
    private array $described = [];

    /** @var list<string> */
    private array $story = [];

    /** @return iterable<string, array{int}> */
    public static function seeds(): iterable
    {
        $asked = array_filter(array_map(intval(...), explode(',', (string) getenv('LEPORELLO_RANDOM_SEEDS'))));
        foreach ($asked ?: [1, 2, 3, 4] as $seed) {
            yield "seed $seed" => [$seed];
        }
    }

    #[DataProvider('seeds')]
    public function testNothingIsLostWhateverTwoPeopleDoAtRandom(int $seed): void
    {
        $seconds = (int) getenv('LEPORELLO_RANDOM_SECONDS');
        $this->play($seed);
        for ($end = time() + $seconds, $next = $seed * 1_000_000 + (int) getenv('LEPORELLO_RANDOM_SEED'); $seconds > 0 && time() < $end; $next++) {
            $this->tearDown();
            $this->servers = $this->ids = $this->sent = $this->story = $this->names = $this->photos = $this->versions = $this->made = $this->tabs = $this->closed = $this->described = [];
            $this->waiting = ['anna' => [], 'ben' => []];
            $this->arranged = false;
            $this->setUp();
            $this->play($next);
        }
    }

    private function play(int $seed): void
    {
        $this->random = new Randomizer(new Mt19937($seed));
        $this->begin();
        // How often each act comes up.
        $acts = [
            'type' => [10, $this->type(...)], 'describe' => [8, $this->describe(...)], 'old tab' => [1, $this->fromAnOldTab(...)], 'publish' => [8, $this->publish(...)],
            'decide' => [4, $this->decide(...)], 'take over' => [5, $this->takeOver(...)], 'discard' => [3, $this->discard(...)], 'restore' => [3, $this->restore(...)],
            'schedule' => [3, $this->schedule(...)], 'take back' => [2, $this->takeBack(...)], 'time passes' => [2, $this->timePasses(...)], 'undo' => [7, $this->undo(...)],
            'answer' => [4, $this->answer(...)], 'leave it' => [1, $this->leaveIt(...)], 'late answer' => [2, $this->answerLate(...)], 'go offline' => [2, $this->goOffline(...)],
            'plan offline' => [2, $this->planOffline(...)], 'delete' => [1, $this->deleteAndBringBack(...)], 'exchange' => [4, $this->exchange(...)], 'describe at once' => [3, $this->describeAtOnce(...)],
            'describe again' => [2, $this->describeAgain(...)], 'send again' => [6, $this->sendAgain(...)], 'erase' => [1, $this->erase(...)], 'new page' => [1, $this->newPage(...)],
            'arrange' => [1, $this->arrange(...)], 'delete at once' => [1, $this->deleteAtOnce(...)], 'ask elsewhere' => [2, $this->askElsewhere(...)],
            'open a tab' => [4, $this->openATab(...)],
        ];
        $acts = array_diff_key($acts, array_flip(explode(',', (string) getenv('LEPORELLO_RANDOM_WITHOUT'))));
        $bag = array_merge(...array_map(static fn (string $act, array $how): array => array_fill(0, $how[0], $act), array_keys($acts), $acts));
        self::assertNotEmpty($bag);
        try {
            for ($step = 0; $step < self::STEPS; $step++) {
                $person = $this->one(['anna', 'ben']);
                $act = $this->one($bag);
                $this->story[] = "$step $person $act";
                $acts[$act][1]($person, $person === 'anna' ? 'ben' : 'anna');
            }
        } catch (AssertionFailedError $e) {
            self::fail("With seed $seed:\n" . implode("\n", array_slice($this->story, -30)) . "\n\n{$e->getMessage()}\n" . ($e instanceof \PHPUnit\Framework\ExpectationFailedException ? $e->getComparisonFailure()?->getDiff() : ''));
        }
    }

    private function type(string $person, string $other): void
    {
        [$record, $field] = $this->one([[self::KURS, 'title'], [self::KURS, 'raum'], [self::KURS, 'untertitel'], [self::KURS, '$status'], [self::KURS, 'bild'], [self::KURS, 'bild'], [self::LISTE, 'title']]);
        $values = ["$record $field" => match ($field) {
            '$status' => $this->one(['"listed"', '"unlisted"', '"draft"']),
            'bild' => (string) json_encode($this->aPhoto()),
            default => $this->word(),
        }];
        if ($record === self::KURS && $this->chance(3)) {
            $values["$record plaetze"] = (string) $this->random->getInt(1, 9);
        }
        // Someone takes back what they wrote.
        foreach ($this->chance(4) ? $this->model->drafts[$person][$record] ?? [] : [] as $place => [$before]) {
            $values = [$place => $before];
        }
        $this->saves($person, $record, $values);
    }

    /** Writes about a photo: on the Page that shows it, or at the photo itself, which may be the one a colleague chose. */
    private function describe(string $person, string $other): void
    {
        $onPage = $this->chance(2) ? $this->model->shown($person)[0] ?? null : null;
        $photo = $onPage ?? $this->aPhoto();
        $held = $this->model->drafts[$person][$photo] ?? [];
        $values = match (true) {
            // Someone takes back what they wrote.
            $held !== [] && $this->chance(5) => [(string) array_key_last($held) => $held[array_key_last($held)][0]],
            $this->chance(3) => ["$photo focus" => sprintf('{"x":%d,"y":%d}', $this->random->getInt(0, 100), $this->random->getInt(0, 100))],
            default => ["$photo alt" => $this->word()],
        };
        if (str_ends_with((string) array_key_first($values), ' $file')) {
            return;
        }
        if ($onPage === null && $photo === self::BROT && $this->chance(2)) {
            $this->savesOnTheOtherPage($person, $values);

            return;
        }
        $this->saves($person, $onPage === null ? $photo : self::KURS, $values);
    }

    /**
     * Writes about the photo in a tab on the other Page that shows it. It is the person's one draft of the photo, so a
     * tab on the first Page that showed it otherwise is out of date from then on.
     *
     * @param array<string, string> $values
     */
    private function savesOnTheOtherPage(string $person, array $values): void
    {
        $next = clone $this->model;
        // A new version that waits is settled at the photo, and until then no Page says anything about it.
        $waits = $this->model->changesItsFile($this->model->drafts[$person][self::BROT] ?? []);
        $isSaved = $next->type($person, self::BROT, $values) && !$waits;
        $seen = $this->seen($person, self::BACKSTUBE, true)[0];
        $set = self::body($this->call($person, 'GET', 'pages/' . self::BACKSTUBE))['changeSet'];
        // What the tab holds of the Page itself goes along as it is.
        $changes = array_values(array_filter(is_array($set) ? self::rows($set['changes']) : [], static fn (array $change): bool => !isset($change['page'])));
        foreach ($values as $place => $value) {
            $changes[] = ['page' => self::BROT, 'field' => explode(' ', $place)[1], 'before' => json_decode($this->model->drafts[$person][self::BROT][$place][0] ?? $this->model->live[$place]), 'after' => json_decode($value)];
        }
        $send = fn (): array => $this->call($person, 'PUT', 'pages/' . self::BACKSTUBE . '/change-set', $seen + ['changes' => $changes]);
        $what = 'saves on the other Page ' . json_encode($values);
        if ($isSaved) {
            $this->does($what, $next, [200], [200, 409], $send);
        } else {
            $this->does("$what, of a photo whose new version waits", clone $this->model, [422], [422], $send);
        }
    }

    /**
     * Saves what a tab holds, as the panel sends it: every change on the record itself, and of what it says about a
     * photo only what the person changed now.
     *
     * @param array<string, string> $values
     */
    private function saves(string $person, string $record, array $values): void
    {
        $next = clone $this->model;
        $isSaved = $next->type($person, $record, $values);
        [$seen, $isOutOfDate] = $this->seen($person, $record);
        $set = self::body($this->call($person, 'GET', self::route($record)))['changeSet'];
        $file = array_values(array_filter(is_array($set) ? self::rows($set['changes']) : [], static fn (array $change): bool => $change['field'] === '$file'));
        $own = $this->model->drafts[$person][$record] ?? [];
        $changes = [];
        foreach ($values as $place => $value) {
            if (TwoPeopleModel::recordOf($place) === $record) {
                $own[$place] = [$own[$place][0] ?? $this->model->live[$place], $value];
            } else {
                [$on, $field] = explode(' ', $place);
                $changes[] = ['page' => $on, 'field' => $field, 'before' => json_decode($this->model->before($person, $record, $place)), 'after' => json_decode($value)];
                unset($own[$place]);
            }
        }
        foreach ($own as $place => [$before, $after]) {
            [$on, $field] = explode(' ', $place);
            if ($before !== $after) {
                $changes[] = $field === '$file' ? $file[0] : ($on === $record ? [] : ['page' => $on]) + ['field' => $field, 'before' => json_decode($before), 'after' => json_decode($after)];
            }
        }
        $send = fn (): array => $this->call($person, 'PUT', self::route($record) . '/change-set', $seen + ['changes' => $changes]);
        $what = "saves $record " . json_encode($values);
        match (true) {
            $isOutOfDate => $this->does("$what from a tab that is out of date", clone $this->model, [409], [409], $send),
            !$isSaved => $this->does("$what, of a photo whose new version waits", clone $this->model, [422], [422], $send),
            default => $this->does($what, $next, [200], [200, 409], $send),
        };
    }

    /** Opens the Page in one more tab and leaves it there. Whatever the person presses in it later, it shows the draft as it is now. */
    private function openATab(string $person, string $other): void
    {
        $this->seen($person, self::KURS, true);
    }

    private function fromAnOldTab(string $person, string $other): void
    {
        $this->does('saves from an old tab', clone $this->model, [409], [409], fn (): array => $this->call($person, 'PUT', 'pages/' . self::KURS . '/change-set', ['changeSet' => 'cs_01JFQ0000000000000000000T0', 'rev' => 1, 'changes' => [['field' => 'title', 'before' => 'x', 'after' => 'Von gestern']]]));
    }

    private function publish(string $person, string $other): void
    {
        $record = $this->draftOf($person);
        if ($record === null) {
            return;
        }
        $next = clone $this->model;
        $mayGo = $next->moved($next->whole($person, $record)) === [];
        if ($mayGo) {
            $next->goesLive($next->leaves($person, $record), $person);
        }
        [$seen, , $holds, $isTheDraft] = $this->seen($person, $record);
        $send = fn (): array => $this->call($person, 'POST', self::route($record) . '/change-set/publish', $seen + ['changes' => $holds]);
        if (!$isTheDraft) {
            $this->does("publishes $record from a tab that is out of date", clone $this->model, self::NOTHING, self::NOTHING, $send);

            return;
        }
        $this->does("publishes $record", $next, [$mayGo ? 200 : 409], [$mayGo ? 200 : 409], $send, $mayGo ? static fn (array $answer): mixed => $answer['id'] ?? null : null);
    }

    /** Decides at each place that a colleague changed under the draft, whenever they get to it. */
    private function decide(string $person, string $other): void
    {
        $record = $this->draftOf($person);
        $changes = $record === null ? [] : $this->model->whole($person, $record);
        $moved = $this->model->moved($changes);
        if ($record === null || $moved === []) {
            return;
        }
        $next = clone $this->model;
        [$resolutions, $changes] = $this->choices($record, $moved, $changes);
        $isDecided = $next->resolves($person, $record, $changes);
        [$seen, $isOutOfDate] = $this->seen($person, $record);
        $send = fn (): array => $this->call($person, 'POST', self::route($record) . '/change-set/resolve', $seen + ['resolutions' => $resolutions]);
        if ($isOutOfDate || !$isDecided) {
            $this->does("decides $record " . ($isOutOfDate ? 'from a tab that is out of date' : 'where neither word may be lost'), clone $this->model, [409], [409], $send);

            return;
        }
        $this->does("decides $record", $next, [200], [200, 409], $send, static fn (): mixed => null);
    }

    private function takeOver(string $person, string $other): void
    {
        $records = array_keys($this->model->drafts[$other]);
        if ($records === []) {
            return;
        }
        $record = $this->one($records);
        $next = clone $this->model;
        $left = $next->takesOver($person, $other, $record);
        $set = self::body($this->call($other, 'GET', self::route($record)))['changeSet'];
        self::assertIsArray($set);
        // The Page's draft goes by its own ID while it has one, and what the colleague wrote about a photo is taken at the photo.
        $id = self::text($set['id']);
        $send = fn (): array => $this->call($person, 'POST', "drafts/$id/take");
        $answer = $this->does("takes over $record", $left === null ? clone $this->model : $next, [$left === null ? 409 : 200], self::NOTHING, $send, $left === null ? null : static fn (array $answer): mixed => [$answer['record'] ?? null, $answer['by'] ?? null]);
        if ($left !== null && $this->chance(2)) {
            self::assertSame($answer['body'], $send()['body'], 'Asked again right away, it is told the same, what stays with the colleague included.');
        }
    }

    private function discard(string $person, string $other): void
    {
        $record = $this->draftOf($person);
        if ($record === null) {
            return;
        }
        $next = clone $this->model;
        $next->dropped[$person][] = $next->leaves($person, $record);
        [$seen, , $holds, $isTheDraft] = $this->seen($person, $record);
        $send = fn (): array => $this->call($person, 'POST', self::route($record) . '/change-set/discard', $seen + ['changes' => $holds]);
        if (!$isTheDraft) {
            $this->does("discards $record from a tab that is out of date", clone $this->model, self::NOTHING, self::NOTHING, $send);

            return;
        }
        $this->does("discards $record", $next, [200], [200], $send, static fn (array $answer): mixed => $answer['id'] ?? null);
    }

    private function restore(string $person, string $other): void
    {
        $dropped = self::rows(self::body($this->call($person, 'GET', 'trash'))['drafts']);
        if ($dropped === []) {
            return;
        }
        $draft = $this->one($dropped);
        [$id, $record] = [self::text($draft['id']), self::text($draft['record'])];
        $next = clone $this->model;
        $set = $this->pending($id);
        $at = array_search($set, array_map(TwoPeopleModel::sorted(...), $next->dropped[$person]), true);
        self::assertIsInt($at, 'The trash shows a draft nobody discarded.');
        $isFree = $next->comesBack($person, $set);
        if ($isFree) {
            array_splice($next->dropped[$person], $at, 1);
        }
        $this->does("restores $record", $isFree ? $next : clone $this->model, [$isFree ? 200 : 409], [$isFree ? 200 : 409], fn (): array => $this->call($person, 'POST', self::route($record) . '/change-set/restore', ['id' => $id] + (is_int($draft['rev'] ?? null) ? ['rev' => $draft['rev']] : [])), static fn (): mixed => null);
    }

    private function schedule(string $person, string $other): void
    {
        $record = $this->draftOf($person);
        if ($record === null) {
            return;
        }
        $next = clone $this->model;
        $mayGo = $next->moved($next->whole($person, $record)) === [];
        $start = 100 + count($this->story);
        $end = $this->chance(2) ? 1000 + $start : null;
        if ($mayGo) {
            $next->scheduled[] = ['changes' => $next->leaves($person, $record), 'start' => $start, 'end' => $end, 'reverts' => null, 'isStuck' => false];
        }
        [$seen, , $holds, $isTheDraft] = $this->seen($person, $record);
        $send = fn (): array => $this->call($person, 'POST', self::route($record) . '/change-set/schedule', $seen + ['changes' => $holds, 'start' => self::clock($start), 'end' => $end === null ? null : self::clock($end)]);
        if (!$isTheDraft) {
            $this->does("schedules $record from a tab that is out of date", clone $this->model, self::NOTHING, self::NOTHING, $send);

            return;
        }
        $this->does("schedules $record", $next, [$mayGo ? 200 : 409], [$mayGo ? 200 : 409], $send, $mayGo ? static fn (array $answer): mixed => $answer['id'] ?? null : null);
    }

    private function takeBack(string $person, string $other): void
    {
        $scheduled = self::rows(self::body($this->call($person, 'GET', 'scheduled'))['scheduled']);
        if ($scheduled === []) {
            return;
        }
        $entry = $this->one($scheduled);
        [$id, $record] = [self::text($entry['id']), self::text($entry['record'])];
        $next = clone $this->model;
        $changes = $this->pending($id);
        // Two plans may say the same and differ in their times alone.
        $times = static fn (?int $time): ?string => $time === null ? null : self::clock($time);
        $at = array_key_first(array_filter($next->scheduled, static fn (array $set): bool => TwoPeopleModel::sorted($set['changes']) === $changes && ($set['reverts'] !== null) === str_starts_with($id, 'rv_') && [$times($set['start']), $times($set['end'])] === [$entry['start'], $entry['end']]));
        self::assertIsInt($at, 'Something waits that nobody scheduled.');
        $isFree = $next->comesBack($person, $changes);
        if ($isFree) {
            array_splice($next->scheduled, $at, 1);
        }
        $this->does("takes back $record", $isFree ? $next : clone $this->model, [$isFree ? 200 : 409], self::NOTHING, fn (): array => $this->call($person, 'POST', "scheduled/$id/draft", is_int($entry['rev'] ?? null) ? ['rev' => $entry['rev']] : []), static fn (): mixed => null);
    }

    /** What is due goes online, or waits for a person when someone changed the same. The run may die on the way. */
    private function timePasses(string $person, string $other): void
    {
        $now = $this->chance(2) ? 900 : 5000;
        $next = clone $this->model;
        do {
            $due = array_filter($next->scheduled, static fn (array $set): bool => !$set['isStuck'] && ($set['start'] ?? $set['end']) <= $now);
            uasort($due, static fn (array $a, array $b): int => ($a['start'] ?? $a['end']) <=> ($b['start'] ?? $b['end']));
            $at = array_key_first($due);
            if ($at === null) {
                break;
            }
            $set = $next->scheduled[$at];
            if ($next->moved($set['changes']) !== []) {
                $next->scheduled[$at]['isStuck'] = true;
                continue;
            }
            array_splice($next->scheduled, $at, 1);
            $next->goesLive($set['changes'], 'the schedule', $set['reverts']);
            if ($set['reverts'] === null && $set['end'] !== null) {
                $next->scheduled[] = ['changes' => array_map(static fn (array $change): array => [$change[1], $change[0]], $set['changes']), 'start' => null, 'end' => $set['end'], 'reverts' => count($next->log) - 1, 'isStuck' => false];
            }
        } while (true);
        $clock = ['LEPORELLO_TEST_NOW' => gmdate('Y-m-d\TH:i:s\Z', self::instant($now))];
        if ($this->chance(3)) {
            $point = $this->random->getInt(1, 8);
            self::assertContains($this->leporello(['due'], $clock + ['LEPORELLO_TEST_CRASH_AT' => (string) $point])[0], [0, 1, 9]);
            $this->story[] = "  dies at write $point, if it gets that far";
        }
        [$exitCode, $stdout] = $this->leporello(['due'], $clock);
        self::assertContains($exitCode, [0, 1], $stdout);
        $this->story[] = "  until $now";
        $this->model = $next;
        $this->look('Time passed');
    }

    /** Asks for an entry of the history back: all of it where it was made, or what it said about one photo, or what it changed on the Page. */
    private function undo(string $person, string $other): void
    {
        $entries = array_keys(array_filter($this->model->log, static fn (array $entry): bool => $entry['undoable']));
        if ($entries === []) {
            return;
        }
        // Mostly one of the last.
        $entry = $entries[max(0, count($entries) - $this->random->getInt(1, $this->chance(4) ? count($entries) : min(3, count($entries))))];
        $records = array_keys(TwoPeopleModel::byRecord($this->model->log[$entry]['changes']));
        $files = array_values(array_filter($records, TwoPeopleModel::isFile(...)));
        [$record, $alone] = match (true) {
            $files !== [] && $this->chance(3) => [$this->one($files), true],
            $this->chance(4) => [self::KURS, true],
            default => [$records[0], false],
        };
        $this->undoes($person, $entry, $record, $alone);
    }

    /** A second tab asks for an entry back that the person is still asked about, from another place or with another scope. The question from before is closed by it. */
    private function askElsewhere(string $person, string $other): void
    {
        $entry = $this->asked($person);
        if ($entry === null) {
            return;
        }
        $records = array_keys(TwoPeopleModel::byRecord($this->model->log[$entry]['changes']));
        $files = array_values(array_filter($records, TwoPeopleModel::isFile(...)));
        [$record, $alone] = $this->one([[$records[0], false], [self::KURS, true], ...array_map(static fn (string $file): array => [$file, true], $files)]);
        $this->undoes($person, $entry, $record, $alone);
    }

    private function undoes(string $person, int $entry, string $record, bool $alone): void
    {
        $id = $this->ids[$entry];
        $route = self::route($record) . '/revert';
        $ask = ['id' => $id] + ($alone ? ['alone' => true] : []);
        $scope = $this->model->scope($entry, $record, $alone);
        $back = $this->model->inverse($entry, $scope);
        $would = self::body($this->call($person, 'GET', "$route?id=$id" . ($alone ? '&alone=1' : '')));
        $next = clone $this->model;
        // Asked anew, the question from before is no longer open, whatever the answer is now.
        unset($next->asked[$person][$entry]);
        $closes = function () use ($person, $entry): void {
            if (isset($this->waiting[$person][$entry])) {
                $this->closed[] = [$person, $entry, $this->waiting[$person][$entry]['route'], $this->waiting[$person][$entry]['id'], $this->waiting[$person][$entry]['places']];
                unset($this->waiting[$person][$entry]);
            }
        };
        if ($back === []) {
            self::assertSame($scope === [] ? 'cannot' : 'alreadyReverted', $would['result'] ?? null);
            $this->does("undoes what " . ($scope === [] ? "can't be undone there" : 'is undone') . ", entry $entry at $record", $next, [$scope === [] ? 422 : 409], [409, 422], fn (): array => $this->call($person, 'POST', $route, $ask));
            $closes();

            return;
        }
        $moved = $this->model->moved($back);
        self::assertSame($moved !== [], $would['asks'], 'The question says whether the person has to choose.');
        if ($moved === []) {
            $next->goesLive($back, $person, $entry);
            $this->says($would['what'], $back);
            // Sent again, it says that it is undone, or asks, when it was undone in part.
            $this->does("undoes entry $entry at $record" . ($alone ? ' alone' : ''), $next, [200], [200, 409], fn (): array => $this->call($person, 'POST', $route, $ask));
            $closes();

            return;
        }
        $next->asked[$person][$entry] = $back;
        $answer = $this->does("asks to undo entry $entry at $record" . ($alone ? ' alone' : ''), $next, [409], [409], fn (): array => $this->call($person, 'POST', $route, $ask));
        $closes();
        $this->waiting[$person][$entry] = ['id' => self::text(self::in(self::body($answer), 'revert', 'id')), 'route' => $route, 'places' => $moved];
    }

    /** Chooses at each place of an undoing that waits, however long ago it was asked for. */
    private function answer(string $person, string $other): void
    {
        $entry = $this->asked($person);
        if ($entry === null) {
            return;
        }
        ['id' => $revert, 'route' => $route, 'places' => $places] = $this->waiting[$person][$entry];
        $back = $this->model->asked[$person][$entry];
        $moved = $this->model->moved($back);
        if (array_filter($moved, static fn (string $place): bool => str_ends_with($place, ' $page')) !== []) {
            return;
        }
        $next = clone $this->model;
        [$resolutions, $back] = $this->choices(explode('/', $route)[1], $moved, $back);
        $back = array_filter($back, static fn (array $change): bool => $change[0] !== $change[1]);
        unset($next->asked[$person][$entry]);
        if ($back !== []) {
            $next->goesLive($back, $person, $entry);
        }
        $this->does("answers the undoing of entry $entry with " . json_encode($back), $next, [200], self::NOTHING, fn (): array => $this->call($person, 'POST', $route, ['id' => $this->ids[$entry], 'revert' => $revert, 'resolutions' => $resolutions]), static fn (): mixed => null);
        $this->closed[] = [$person, $entry, $route, $revert, $places];
        unset($this->waiting[$person][$entry]);
    }

    private function leaveIt(string $person, string $other): void
    {
        $entry = $this->asked($person);
        if ($entry === null) {
            return;
        }
        ['id' => $revert, 'route' => $route, 'places' => $places] = $this->waiting[$person][$entry];
        $next = clone $this->model;
        unset($next->asked[$person][$entry]);
        $this->does("leaves entry $entry as it is", $next, [200], [200, 404], fn (): array => $this->call($person, 'POST', "$route/cancel", ['id' => $this->ids[$entry]]));
        $this->closed[] = [$person, $entry, $route, $revert, $places];
        unset($this->waiting[$person][$entry]);
    }

    /** A tab that still shows a question nobody asks any more sends its choice: keep mine, at each place it showed. It decides nothing. */
    private function answerLate(string $person, string $other): void
    {
        $closed = array_values(array_filter($this->closed, static fn (array $question): bool => $question[0] === $person));
        if ($closed === []) {
            return;
        }
        [, $entry, $route, $revert, $places] = $this->one($closed);
        $resolutions = [];
        foreach ($places as $place) {
            [$on, $field] = explode(' ', $place);
            if (!str_starts_with($field, '$')) {
                $resolutions[] = ($on === explode('/', $route)[1] ? [] : ['page' => $on]) + ['field' => $field, 'keep' => 'mine', 'now' => json_decode($this->model->live[$place])];
            }
        }
        $this->does("answers a question about entry $entry that is no longer open", clone $this->model, [200, 409], [200, 409], fn (): array => $this->call($person, 'POST', $route, ['id' => $this->ids[$entry], 'revert' => $revert, 'resolutions' => $resolutions]));
    }

    private function goOffline(string $person, string $other): void
    {
        $next = clone $this->model;
        $place = self::KURS . ' $status';
        if ($next->live[$place] !== '"draft"') {
            $next->goesLive([$place => [$next->live[$place], '"draft"']], $person);
            $changes = $next->drafts[$person][self::KURS] ?? [];
            if (isset($changes[$place])) {
                $changes[$place][0] = '"draft"';
                $next->holds($person, self::KURS, $changes);
            }
        }
        $this->does('takes it off the Website', $next, [200], [200], fn (): array => $this->call($person, 'POST', 'pages/' . self::KURS . '/offline'));
    }

    /** Has the Page go off the Website later. What the person has begun there stays where it is. */
    private function planOffline(string $person, string $other): void
    {
        $next = clone $this->model;
        $place = self::KURS . ' $status';
        $start = 100 + count($this->story);
        $end = $this->chance(2) ? 1000 + $start : null;
        $plans = $next->live[$place] !== '"draft"';
        if ($plans) {
            $next->scheduled[] = ['changes' => [$place => [$next->live[$place], '"draft"']], 'start' => $start, 'end' => $end, 'reverts' => null, 'isStuck' => false];
        }
        $as = $this->press();
        // A press that planned something may arrive again whenever. One that found nothing to plan made no set, so a late copy of it is a new press.
        $this->does('plans to take it off the Website', $next, [200], [200], fn (): array => $this->call($person, 'POST', 'pages/' . self::KURS . '/offline', ['as' => $as, 'start' => self::clock($start), 'end' => $end === null ? null : self::clock($end)]), $plans ? static fn (): mixed => null : null, $as);
    }

    /** The Page goes and comes back, and with it what the other has open on it. */
    private function deleteAndBringBack(string $person, string $other): void
    {
        if (isset($this->model->drafts[$person][self::KURS])) {
            return;
        }
        $page = self::body($this->call($person, 'GET', 'pages/' . self::KURS));
        $saved = $this->call($person, 'PUT', 'pages/' . self::KURS . '/change-set', $this->seen($person, self::KURS, true)[0] + ['changes' => [['field' => '$page', 'before' => $this->json($this->read(self::KURS_FILE)), 'after' => null], ['field' => '$path', 'before' => $page['path'], 'after' => null]]]);
        self::assertSame(200, $saved['status'], $saved['body']);
        $gone = $this->call($person, 'POST', 'pages/' . self::KURS . '/change-set/publish', $this->seen($person, self::KURS, true)[0]);
        self::assertSame(200, $gone['status'], $gone['body']);
        $held = array_filter(self::rows(self::body($this->call($person, 'GET', 'pages'))['drafts']), static fn (array $draft): bool => $draft['record'] === self::KURS);
        self::assertCount(isset($this->model->drafts[$other][self::KURS]) ? 1 : 0, $held, 'What a colleague has open on a Page that goes stays.');
        $next = clone $this->model;
        $next->goesLive([], $person, undoable: false);
        $next->goesLive([], $person, undoable: false);
        $this->does('brings the deleted Page back', $next, [200], [200, 404], fn (): array => $this->call($person, 'POST', 'trash/' . self::KURS, []));
    }

    /**
     * The Page is deleted in one press, and what the person had begun on it goes with it, in the same step: when the
     * request dies, both are gone or neither. Then the Page comes back, and so does the draft, now or whenever.
     */
    private function deleteAtOnce(string $person, string $other): void
    {
        $own = $this->model->drafts[$person][self::KURS] ?? null;
        $this->story[] = '  deletes the Page at once';
        $send = fn (): array => $this->call($person, 'POST', 'pages/' . self::KURS . '/delete', ['files' => []]);
        $answer = $this->sendTo($send);
        if ($answer === null) {
            // It is deleted once the Change log says so, and whoever comes next takes the file away.
            if ($this->logEntry(count($this->ids) + 1) === null) {
                self::assertSame($this->model->views(), $this->viewsNow(), 'A Page that stays keeps what was begun on it.');
            }
            $answer = $send();
        }
        self::assertContains($answer['status'], [200, 404], $answer['body']);
        self::assertFileDoesNotExist("$this->site/" . self::KURS_FILE);
        $next = clone $this->model;
        $next->goesLive([], $person, undoable: false);
        if ($own !== null) {
            // The draft of the Page alone: what they wrote about its photo is a draft of the photo, which stays.
            $next->dropped[$person][] = $own;
            unset($next->drafts[$person][self::KURS]);
        }
        $this->model = $next;
        $back = clone $this->model;
        $back->goesLive([], $person, undoable: false);
        $this->does('brings the deleted Page back', $back, [200], [200, 404], fn (): array => $this->call($person, 'POST', 'trash/' . self::KURS, []));
    }

    /** A new version of the document, or of the photo, in its shape or another. */
    private function exchange(string $person, string $other): void
    {
        $key = '01JFQA' . strtoupper(sprintf('%020d', count($this->sent) + 1));
        $next = clone $this->model;
        if ($this->chance(2)) {
            $text = 'Liste ' . $this->word();
            [$file, $name, $bytes, $called] = [self::LISTE, self::version($text), self::textPdf([$text]), 'liste.pdf'];
        } else {
            $name = $this->one(array_keys($this->versions) ?: ['']);
            [$file, $bytes, $called] = [self::BROT, $this->versions[$name][0], 'brot.jpg'];
        }
        $shape = fn (string $version): string => $this->versions[$version][1] ?? 'wide';
        $isOnline = $this->model->live["$file \$file"] === $name;
        $next->exchanges($person, $file, $name, static fn (string $a, string $b): bool => $shape($a) === $shape($b));
        $this->does("exchanges $file for $name", $next, [$isOnline ? 200 : 201], [200, 201], fn (): array => $this->request('PUT', "/panel/api/media/$file/file", [
            'Cookie' => $this->people[$person]['cookie'],
            'X-Leporello-Csrf' => $this->people[$person]['csrf'],
            'Content-Type' => 'application/octet-stream',
            'X-Leporello-File-Name' => $called,
            'X-Leporello-Upload' => $key,
        ], $bytes), static fn (): mixed => null);
    }

    /** Describes one photo or two in the library, which is online at once. */
    private function describeAtOnce(string $person, string $other): void
    {
        $photos = $this->chance(2) ? [$this->aPhoto()] : array_slice($this->random->shuffleArray($this->photos), 0, 2);
        [$sent, $changes] = [[], []];
        foreach ($photos as $photo) {
            $word = $this->word();
            $changes["$photo alt"] = [$this->model->live["$photo alt"], $word];
            $sent[] = ['file' => $photo, 'field' => 'alt', 'before' => json_decode($this->model->live["$photo alt"]), 'after' => json_decode($word)];
        }
        $next = clone $this->model;
        $next->goesLive($changes, $person);
        $as = $this->press();
        $this->described[] = [$person, $sent, $as];
        // Sent again right away, it is told that it is done.
        $this->does('describes ' . implode(' and ', $photos) . ' at once', $next, [200], [200], fn (): array => $this->call($person, 'POST', 'media/details', ['as' => $as, 'changes' => $sent]));
    }


    /** The same press arrives again, whenever: also after a colleague undid what it put online, or wrote the same. It is the entry it was, and nothing happens. */
    private function describeAgain(string $person, string $other): void
    {
        $mine = array_values(array_filter($this->described, static fn (array $press): bool => $press[0] === $person));
        if ($mine === []) {
            return;
        }
        [, $sent, $as] = $this->one($mine);
        $answer = $this->does("sends again what described photos as $as", clone $this->model, [200], [200], fn (): array => $this->call($person, 'POST', 'media/details', ['as' => $as, 'changes' => $sent]));
        self::assertSame($as, self::body($answer)['id'] ?? null, 'It is told the entry it was.');
    }

    /** A request arrives a second time, long after its answer was lost and whatever happened since. It changes nothing. */
    private function sendAgain(string $person, string $other): void
    {
        if ($this->sent === []) {
            return;
        }
        [$what, $send, $same, $first, $press] = $this->one($this->sent);
        // A press is told by the set it made. One whose plan was taken back and typed away since left none, in the log or in `pending/`, so a late copy of it is a new press.
        if ($press !== null && !in_array($press, $this->ids, true) && !in_array("$press.json", $this->pendingFiles(), true)) {
            return;
        }
        $this->story[] = "  again: $what";
        $answer = $send();
        self::assertContains($answer['status'], self::NOTHING, "$what, sent again: {$answer['body']}");
        if ($same !== null && $answer['status'] < 300) {
            self::assertSame($first, $same(self::body($answer)), "$what, sent again, is told the same.");
        }
        $this->look("$what, sent again");
    }

    /** A photo that has nothing to do with any of it comes, goes and is erased for good, which takes away whatever may name it. */
    private function erase(string $person, string $other): void
    {
        $sent = $this->request('PUT', '/panel/api/media', ['Cookie' => $this->people['anna']['cookie'], 'X-Leporello-Csrf' => $this->people['anna']['csrf'], 'Content-Type' => 'application/octet-stream', 'X-Leporello-File-Name' => 'weg.jpg'], self::photo(40 + count($this->story), 10));
        self::assertSame(201, $sent['status'], $sent['body']);
        $photo = self::text(self::in(self::body($sent), 'media', 'id'));
        self::assertSame(0, $this->leporello(['media:delete', $photo])[0]);
        $erased = $this->call('anna', 'DELETE', "trash/$photo");
        self::assertSame(200, $erased['status'], $erased['body']);
        for ($seq = count($this->ids) + 1; $this->logEntry($seq) !== null; $seq++) {
            $this->model->goesLive([], 'anna', undoable: false);
        }
        $this->look('Something else was erased');
    }

    /** A new Page with a photo and what is written about it there, online in one press. Undoing that entry takes both back. */
    private function newPage(string $person, string $other): void
    {
        $photo = $this->aPhoto();
        if (count($this->made) >= 2 || isset($this->model->drafts[$person][$photo])) {
            return;
        }
        $path = 'termine/neu-' . count($this->made);
        $made = $this->call($person, 'POST', 'pages', ['template' => 'termin', 'path' => $path, 'fields' => ['title' => 'Neu']]);
        self::assertSame(201, $made['status'], $made['body']);
        $id = self::text(self::body($made)['id']);
        $word = $this->word();
        $saved = $this->call($person, 'PUT', "pages/$id/change-set", $this->seen($person, $id, true)[0] + ['changes' => [
            ['field' => 'title', 'before' => null, 'after' => 'Neu'], ['field' => '$path', 'before' => null, 'after' => $path], ['field' => 'start', 'before' => null, 'after' => '2090-03-27T10:00'],
            ['field' => 'bild', 'before' => null, 'after' => $photo], ['page' => $photo, 'field' => 'alt', 'before' => json_decode($this->model->live["$photo alt"]), 'after' => json_decode($word)],
        ]]);
        self::assertSame(200, $saved['status'], $saved['body']);
        // What they wrote about the photo is their draft of it until the Page goes online.
        $this->model->live["$id \$page"] = 'null';
        self::assertTrue($this->model->type($person, $id, ["$photo alt" => $word]));
        $next = clone $this->model;
        unset($next->drafts[$person][$photo], $next->drafts[$person][$id]);
        $next->goesLive(["$id \$page" => ['null', '"there"'], "$photo alt" => [$this->model->live["$photo alt"], $word]], $person);
        $this->made[$id] = "content/$path/page.json";
        $seen = $this->seen($person, $id, true)[0];
        $this->does("makes the Page $id with the photo $photo", $next, [200], [200], fn (): array => $this->call($person, 'POST', "pages/$id/change-set/publish", $seen));
    }

    /**
     * Both put the Sections of another Page into an order of their own, and may add one, and one takes the other's
     * draft over. Nobody's order is lost: where both moved Sections and not alike, the colleague keeps theirs as a draft.
     */
    private function arrange(string $person, string $other): void
    {
        // Once, and while neither has something open about the photo that Page shows too, which would be part of their draft of it.
        if ($this->arranged || isset($this->model->drafts[$person][self::BROT]) || isset($this->model->drafts[$other][self::BROT])) {
            return;
        }
        $this->arranged = true;
        $route = 'pages/' . self::BACKSTUBE . '/change-set';
        $live = array_map(static fn (mixed $section): string => self::text(self::in($section, 'id')), (array) self::in($this->json($this->read('content/backstube/page.json')), 'fields', 'inhalt'));
        $rows = [];
        foreach ([$person, $other] as $i => $who) {
            $row = $this->random->shuffleArray($live);
            $new = $row === $live || $this->chance(2) ? 'se_01JFQANEW' . ($i === 0 ? 'A' : 'B') . '0000000000000000' : null;
            array_splice($row, $this->random->getInt(0, count($row)), 0, $new === null ? [] : [$new]);
            $changes = [['field' => 'inhalt/$order', 'before' => $live, 'after' => $row]];
            if ($new !== null) {
                $changes[] = ['field' => "inhalt/$new", 'before' => null, 'after' => ['id' => $new, 'type' => 'hero', 'variant' => 'schlicht', 'tone' => 'hell', 'fields' => ['titel' => "Neu $new", 'bild' => null]]];
            }
            $saved = $this->call($who, 'PUT', $route, ['changeSet' => null, 'rev' => 0, 'changes' => $changes]);
            self::assertSame(200, $saved['status'], $saved['body']);
            $rows[$who] = $row;
        }
        $row = function (string $who): ?array {
            $set = self::body($this->call($who, 'GET', 'pages/' . self::BACKSTUBE))['changeSet'];
            $order = array_column(is_array($set) ? self::rows($set['changes']) : [], 'after', 'field')['inhalt/$order'] ?? null;

            return is_array($order) ? array_values(array_filter($order, is_string(...))) : null;
        };
        $common = static fn (?array $row): array => array_values(array_filter($row ?? [], static fn (mixed $section): bool => in_array($section, $live, true)));
        $this->story[] = '  arranges ' . json_encode($rows);
        $theirs = self::text(self::in(self::body($this->call($other, 'GET', 'pages/' . self::BACKSTUBE)), 'changeSet', 'id'));
        $taken = $this->call($person, 'POST', "drafts/$theirs/take");
        $bothMoved = $common($rows[$person]) !== $live && $common($rows[$other]) !== $live && $common($rows[$person]) !== $common($rows[$other]);
        if ($taken['status'] === 409) {
            // Their draft is an order and nothing else, and the own one has an order too: there is nothing to take but what both changed.
            self::assertTrue($rows[$person] !== $rows[$other] && array_diff($rows[$other], $live) === [], "Nothing of the colleague's could be taken: {$taken['body']}");
            self::assertSame($rows[$other], $row($other));
        } else {
            self::assertSame(200, $taken['status'], $taken['body']);
            $mine = $row($person) ?? [];
            self::assertEqualsCanonicalizing(array_values(array_unique([...$rows[$person], ...$rows[$other]])), $mine, 'Every Section of both is in the draft.');
            self::assertSame($common($rows[$other]) !== $live && !$bothMoved ? $common($rows[$other]) : $common($rows[$person]), $common($mine), 'The Sections that were there are in the order of whoever moved them, and in the own one where both did.');
            self::assertSame($bothMoved ? $common($rows[$other]) : [], $common($row($other)), 'Where both moved them and not alike, the colleague keeps theirs.');
            $this->model->taken++;
        }
        // What is left of it goes: the taken draft online, and the colleague's row gives way to that.
        foreach ([$person, $other] as $who) {
            $set = self::body($this->call($who, 'GET', 'pages/' . self::BACKSTUBE))['changeSet'];
            if (!is_array($set)) {
                continue;
            }
            $seen = ['changeSet' => $set['id'], 'rev' => $set['rev']];
            $done = $who === $person
                ? $this->call($who, 'POST', "$route/publish", $seen)
                : $this->call($who, 'POST', "$route/resolve", $seen + ['resolutions' => array_map(static fn (array $moved): array => ['field' => $moved['field'], 'keep' => 'theirs', 'now' => $moved['now']], self::rows($set['moved']))]);
            self::assertSame(200, $done['status'], $done['body']);
        }
        for ($seq = count($this->ids) + 1; $this->logEntry($seq) !== null; $seq++) {
            $this->model->goesLive([], $person, undoable: false);
        }
        $this->look('The Sections of another Page were put in order');
    }

    /**
     * Sends a request, one in three times to a server that dies at one of its writes. What is there afterwards is
     * $next, or, right after a death, what was there before; and $next once it is sent again.
     *
     * @param list<int> $statuses what it may answer
     * @param list<int> $again what it may answer when it is sent again
     * @param \Closure(): Answer $send
     * @param ?\Closure(array<mixed>): mixed $same what of its answer a later arrival is told again; with it, the request may arrive again at any time and changes nothing then
     * @param ?string $press the ID its press gave the set it makes
     * @return Answer
     */
    private function does(string $what, TwoPeopleModel $next, array $statuses, array $again, \Closure $send, ?\Closure $same = null, ?string $press = null): array
    {
        $this->story[] = "  $what";
        $answer = $this->sendTo($send);
        if ($answer === null) {
            // Whoever looks first may find it unfinished, and whoever looks next finished, but nobody in between. A Page that is still gone shows no draft of it.
            $views = $this->call('anna', 'GET', 'pages/' . self::KURS)['status'] === 404 ? $next->views() : $this->viewsNow();
            foreach ($views as $who => $shown) {
                self::assertContains($shown, [$this->model->views()[$who], $next->views()[$who]], "Half of it happened for $who:\n" . json_encode($views, JSON_PRETTY_PRINT) . "\nand before:\n{$this->model->said()}\nand after:\n{$next->said()}");
            }
            $answer = $send();
            $statuses = [...$statuses, ...$again];
        }
        self::assertContains($answer['status'], $statuses, $answer['body']);
        $this->model = $next;
        $this->look($what);
        // What was refused is not done, so a late copy of it is as good as asked anew.
        if ($same !== null && $answer['status'] < 300) {
            $this->sent[] = [$what, $send, $same, $same(self::body($answer)), $press];
        }

        return $answer;
    }

    /**
     * Sends a request, one in three times to a server that dies at one of its writes.
     *
     * @param \Closure(): Answer $send
     * @return ?Answer null when the server died before it answered
     */
    private function sendTo(\Closure $send): ?array
    {
        if (!$this->chance(3)) {
            return $send();
        }
        $answer = null;
        $point = $this->random->getInt(1, 14);
        $this->restartServer(['LEPORELLO_TEST_CRASH_AT' => (string) $point]);
        try {
            $answer = $send();
        } catch (AssertionFailedError $e) {
            self::assertStringContainsString('killed by signal 9', $e->getMessage());
            $this->story[] = "  dies at write $point";
        }
        $this->restartServer([]);

        return $answer;
    }

    /** Holds what is there against the model. */
    private function look(string $what): void
    {
        $there = clone $this->model;
        $there->live = [];
        foreach (array_keys($this->model->live) as $place) {
            [$record, $field] = explode(' ', $place);
            if (isset($this->made[$record])) {
                $there->live[$place] = is_file("$this->site/{$this->made[$record]}") ? '"there"' : 'null';
                continue;
            }
            $holder = $this->json($this->read($record === self::KURS ? self::KURS_FILE : "media/$record/media.json"));
            $there->live[$place] = self::shown($field, match ($field) {
                '$status' => $holder->status ?? null,
                '$file' => $holder->file ?? null,
                default => self::in($holder, 'fields', $field),
            });
        }
        $there->dropped = $there->asked = ['anna' => [], 'ben' => []];
        $there->scheduled = [];
        [$there->taken, $drafts] = [0, 0];
        foreach ($this->pendingFiles() as $file) {
            $set = $this->json($this->read("content/.changes/pending/$file"));
            $id = basename($file, '.json');
            $person = $this->names[self::text($set->author)] ?? 'the schedule';
            match (true) {
                $set->status === 'rejected' && $set->rejectedBy === $set->author => $there->dropped[$person][] = $this->pending($id),
                $set->status === 'rejected' => $there->taken++,
                isset($set->publishAt) => $there->scheduled[] = ['changes' => $this->pending($id), 'start' => null, 'end' => null, 'reverts' => null, 'isStuck' => false],
                // Where a new Page lay is no place of the model.
                isset($set->reverts) => $there->asked[$person][] = array_filter($this->pending($id), static fn (string $place): bool => !str_ends_with($place, ' $path'), ARRAY_FILTER_USE_KEY),
                default => $drafts++,
            };
        }
        // What the panel says each set is about that waits or was discarded.
        $about = array_map(self::text(...), array_column([...self::rows(self::body($this->call('anna', 'GET', 'scheduled'))['scheduled']), ...self::rows(self::body($this->call('anna', 'GET', 'trash'))['drafts']), ...self::rows(self::body($this->call('ben', 'GET', 'trash'))['drafts'])], 'record'));
        self::assertSame($this->model->said(), $there->said($this->viewsNow(), TwoPeopleModel::inAnyOrder($about)), $what);
        self::assertSame(count($this->model->drafts['anna']) + count($this->model->drafts['ben']), $drafts, 'Each person has one draft of each record they changed.');
        self::assertFileDoesNotExist("$this->site/content/.changes/together.json");
        for ($seq = count($this->ids) + 1; ($entry = $this->logEntry($seq)) !== null; $seq++) {
            $this->ids[] = self::text($entry['id']);
        }
        self::assertCount(count($this->model->log), $this->ids, 'Each act that goes online is one entry of the history.');
        $all = array_map(static fn (array $draft): string => ($draft['mine'] === true ? 'anna' : 'ben') . ' ' . self::text($draft['record']), self::rows(self::body($this->call('anna', 'GET', 'pages'))['drafts']));
        $held = array_merge(...array_map(static fn (string $person, array $drafts): array => array_map(static fn (string $record): string => "$person $record", array_keys($drafts)), array_keys($this->model->drafts), array_values($this->model->drafts)));
        sort($all);
        sort($held);
        self::assertSame($held, $all, 'The team sees every draft at its record, and nobody has two of one.');
    }

    /** @return array<string, array<string, Changes>> what each person's panel shows them as their draft of each record */
    private function viewsNow(): array
    {
        $views = [];
        foreach (['anna', 'ben'] as $person) {
            $views[$person] = [];
            foreach ([self::KURS, ...$this->model->files] as $record) {
                $shown = $this->call($person, 'GET', self::route($record));
                $set = $shown['status'] === 404 ? null : self::body($shown)['changeSet'];
                foreach (is_array($set) ? self::rows($set['changes']) : [] as $change) {
                    $field = self::text($change['field']);
                    $views[$person][$record][self::text($change['page'] ?? $record) . " $field"] = [self::shown($field, $change['before']), self::shown($field, $change['after'])];
                }
                if (isset($views[$person][$record])) {
                    ksort($views[$person][$record]);
                }
            }
        }

        return $views;
    }

    /** @return Changes what the pending set $id changes */
    private function pending(string $id): array
    {
        $changes = [];
        foreach (self::rows(self::decode($this->read("content/.changes/pending/$id.json"))['changes']) as $change) {
            $field = self::text($change['field']);
            $changes[self::text($change['page']) . " $field"] = [self::shown($field, $change['before']), self::shown($field, $change['after'])];
        }

        return TwoPeopleModel::sorted($changes);
    }

    /**
     * Whether the question named what is online afterwards.
     *
     * @param Changes $back
     */
    private function says(mixed $lines, array $back): void
    {
        self::assertIsArray($lines);
        $said = implode("\n", array_map(self::text(...), $lines));
        foreach ($back as $place => [$before, $after]) {
            [$now, $then] = [json_decode($after), json_decode($before)];
            if (str_contains($place, '$') || str_ends_with($place, ' bild')) {
                continue;
            }
            // A value that goes is named as what was there.
            $named = is_string($now) ? $now : (is_string($then) ? $then : null);
            if ($named !== null) {
                self::assertStringContainsString('„' . str_replace("\n", ' ', $named) . '“', $said, "The question before undoing says what $place is then.");
            }
        }
    }

    /**
     * @param list<string> $moved
     * @param Changes $changes
     * @return array{list<array<string, mixed>>, Changes} the choices, and what is left of the changes with them
     */
    private function choices(string $record, array $moved, array $changes): array
    {
        $resolutions = [];
        foreach ($moved as $place) {
            [$on, $field] = explode(' ', $place);
            $now = $this->model->live[$place];
            $keep = $this->one(['mine', 'theirs']);
            if ($keep === 'mine') {
                $changes[$place] = [$now, $changes[$place][1]];
            } else {
                unset($changes[$place]);
            }
            $value = $field === '$file' ? $this->json($this->read("media/$on/media.json"))->file : json_decode($now);
            $resolutions[] = ($on === $record ? [] : ['page' => $on]) + ['field' => $field, 'keep' => $keep, 'now' => $value];
        }

        return [$resolutions, $changes];
    }

    private function begin(): void
    {
        $this->createFirstAdmin(self::EMAIL, self::PASSWORD);
        $this->anna = $this->logIn();
        [$email, $password] = ['ben.otto@backstube-moewe.test', 'Roggen und Dinkel 42'];
        $this->createEditor($this->anna, $email, $password);
        $login = $this->request('POST', '/panel/api/login', ['Content-Type' => 'application/json'], (string) json_encode(['email' => $email, 'password' => $password]));
        self::assertSame(200, $login['status'], $login['body']);
        $this->people = ['anna' => $this->anna, 'ben' => ['cookie' => explode(';', $login['headers']['set-cookie'])[0], 'csrf' => self::text(self::body($login)['csrf'])]];
        foreach (array_keys($this->people) as $person) {
            $account = self::body($this->call($person, 'GET', 'session'))['account'];
            self::assertIsArray($account);
            $this->names['user:' . self::text($account['id'])] = $person;
        }
        // Two more photos to choose from, and two versions the first one may be exchanged for: one of its shape, one upright.
        $upload = function (int $width, int $height): array {
            $bytes = self::photo(max(1, $width), max(1, $height));
            $sent = $this->request('PUT', '/panel/api/media', ['Cookie' => $this->anna['cookie'], 'X-Leporello-Csrf' => $this->anna['csrf'], 'Content-Type' => 'application/octet-stream', 'X-Leporello-File-Name' => "$width.jpg"], $bytes);
            self::assertSame(201, $sent['status'], $sent['body']);
            $id = self::text(self::in(self::body($sent), 'media', 'id'));

            return [$id, self::text(self::in($this->json($this->read("media/$id/media.json")), 'file', 'name')), $bytes];
        };
        $this->photos = [self::BROT, $upload(30, 20)[0], $upload(20, 30)[0]];
        foreach ([[36, 24, 'wide'], [24, 36, 'tall']] as [$width, $height, $shape]) {
            [, $name, $bytes] = $upload($width, $height);
            $this->versions[(string) json_encode($name)] = [$bytes, $shape];
        }
        $this->model = new TwoPeopleModel(self::KURS, [...$this->photos, self::LISTE]);
        $page = $this->json($this->read(self::KURS_FILE));
        foreach (['title', 'raum', 'untertitel', 'plaetze', 'bild'] as $field) {
            $this->model->live[self::KURS . " $field"] = self::shown($field, self::in($page, 'fields', $field));
        }
        $this->model->live[self::KURS . ' $status'] = '"listed"';
        foreach ($this->photos as $photo) {
            $record = $this->json($this->read("media/$photo/media.json"));
            $this->model->live["$photo alt"] = self::shown('alt', self::in($record, 'fields', 'alt'));
            $this->model->live["$photo focus"] = 'null';
        }
        $this->model->live[self::BROT . ' $file'] = self::shown('$file', $this->json($this->read('media/' . self::BROT . '/media.json'))->file);
        $list = $this->json($this->read('media/' . self::LISTE . '/media.json'));
        $this->model->live[self::LISTE . ' title'] = self::shown('title', self::in($list, 'fields', 'title'));
        $this->model->live[self::LISTE . ' $file'] = self::shown('$file', $list->file);
        for ($seq = 1; $this->logEntry($seq) !== null; $seq++) {
            $this->model->goesLive([], 'anna', undoable: false);
        }
        $this->look('Nobody did anything yet');
    }

    /** @return Answer */
    private function call(string $person, string $method, string $path, mixed $body = null): array
    {
        $headers = ['Cookie' => $this->people[$person]['cookie']] + ($method === 'GET' ? [] : ['X-Leporello-Csrf' => $this->people[$person]['csrf'], 'Content-Type' => 'application/json']);

        return $this->request($method, "/panel/api/$path", $headers, $body === null ? '' : (string) json_encode($body === [] ? new \stdClass() : $body, JSON_UNESCAPED_UNICODE));
    }

    /**
     * The draft as the person's tab has it: what it names of it, every part with its `rev`, and what its form shows. Now
     * and then it is a tab they left open a while ago, which has the draft as it was then. And now and then such a tab
     * is wrong in its bookkeeping: it heard of the draft as it is now, in the answer to a save of its own, and still
     * shows what it showed.
     *
     * An autosave or a choice from it counts while it names the draft as it is. A press that puts the draft online, into
     * the schedule or into the trash counts while the form holds what the draft says, whatever the tab names.
     *
     * @return array{array{changeSet: ?string, rev: int, with: object}, bool, list<array<string, mixed>>, bool} what the tab names, whether that is another draft by now, the changes its form holds, and whether those are the draft
     */
    private function seen(string $person, string $record, bool $isFresh = false): array
    {
        $set = self::body($this->call($person, 'GET', self::route($record)))['changeSet'];
        $now = ['changeSet' => null, 'rev' => 0, 'with' => []];
        if (is_array($set)) {
            self::assertIsInt($set['rev']);
            $with = $set['with'] ?? [];
            self::assertIsArray($with);
            ksort($with);
            $now = ['changeSet' => self::text($set['id']), 'rev' => $set['rev'], 'with' => $with];
        }
        $shows = $this->model->whole($person, $record);
        [$left, $showed] = $this->tabs[$person][$record] ??= [$now, $shows];
        if ($isFresh || $this->chance(3)) {
            $this->tabs[$person][$record] = [$now, $shows];
        }
        $isLeft = !$isFresh && ($left !== $now || $showed !== $shows) && $this->chance(3);
        $own = static fn (array $changes): array => array_filter($changes, static fn (string $place): bool => TwoPeopleModel::recordOf($place) === $record, ARRAY_FILTER_USE_KEY);
        [$named, $held] = $isLeft ? [$left, $showed] : [$now, $shows];
        if ($isLeft && $own($showed) === $own($shows) && $this->chance(2)) {
            $named = $now;
        }
        $list = [];
        foreach ($held as $place => [$before, $after]) {
            [$on, $field] = explode(' ', $place);
            $list[] = ($on === $record ? [] : ['page' => $on]) + ['field' => $field, 'before' => json_decode($before), 'after' => json_decode($after)];
        }
        $isTheDraft = [$named['changeSet'], $named['rev']] === [$now['changeSet'], $now['rev']] && array_diff_key($held, $own($held)) === array_diff_key($shows, $own($shows));

        return [['with' => (object) $named['with']] + $named, $named !== $now, $list, $isTheDraft];
    }

    private function aPhoto(): string
    {
        return $this->one($this->photos ?: [self::BROT]);
    }

    /** A record of which $person has something open, as their panel shows it. */
    private function draftOf(string $person): ?string
    {
        $records = array_keys($this->model->views()[$person]);

        return $records === [] ? null : $this->one($records);
    }

    /** An entry whose undoing waits for $person's answer. */
    private function asked(string $person): ?int
    {
        $entries = array_keys($this->model->asked[$person]);

        return $entries === [] ? null : $this->one($entries);
    }

    private static function route(string $record): string
    {
        return (str_starts_with($record, 'md_') ? 'media/' : 'pages/') . $record;
    }

    private static function version(string $text): string
    {
        return (string) json_encode(substr(hash('sha256', self::textPdf([$text])), 0, 16) . '.pdf');
    }

    /** A value as the model holds it: a version of a file goes by its name. */
    private static function shown(string $field, mixed $value): string
    {
        $value = json_decode((string) json_encode($value));

        return (string) json_encode($field === '$file' && $value instanceof \stdClass ? $value->name : $value);
    }

    /** Minutes from a day far ahead, on the Site's clock and as an instant. */
    private static function clock(int $minutes): string
    {
        return (new \DateTimeImmutable('2090-01-01T00:00'))->modify("+$minutes minutes")->format('Y-m-d\TH:i');
    }

    private static function instant(int $minutes): int
    {
        return (new \DateTimeImmutable(self::clock($minutes), new \DateTimeZone('Europe/Berlin')))->getTimestamp();
    }

    private function word(): string
    {
        return '"Wort' . ++$this->words . '"';
    }

    private function chance(int $in): bool
    {
        return $this->random->getInt(1, $in) === 1;
    }

    /**
     * @template T
     * @param non-empty-array<T> $of
     * @return T
     */
    private function one(array $of): mixed
    {
        return $of[$this->random->pickArrayKeys($of, 1)[0]];
    }

    /** What lies in $value at $path, null when nothing does. */
    private static function in(mixed $value, string|int ...$path): mixed
    {
        foreach ($path as $step) {
            $value = $value instanceof \stdClass ? $value->{$step} ?? null : (is_array($value) ? $value[$step] ?? null : null);
        }

        return $value;
    }

    private function json(string $json): \stdClass
    {
        $value = json_decode($json);
        self::assertInstanceOf(\stdClass::class, $value);

        return $value;
    }

    private static function text(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }

    /** @return list<array<mixed>> */
    private static function rows(mixed $value): array
    {
        self::assertIsArray($value);

        return array_values(array_map(static function (mixed $row): array {
            self::assertIsArray($row);

            return $row;
        }, $value));
    }
}
