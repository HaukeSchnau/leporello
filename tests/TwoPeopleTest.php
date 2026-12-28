<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Seam 2: Anna and Ben work on one Page and one document at random, and after each step what is online and what each has
 * open is what TwoPeopleModel says. Any request may die at any write. Then all of it happened or nothing, and sent
 * again, as the panel sends it, it ends as if it had not died.
 *
 * The seeds are fixed, so a failure comes back. To look for new ones for longer:
 *
 *     LEPORELLO_RANDOM_SECONDS=1200 LEPORELLO_RANDOM_SEED=$RANDOM vendor/bin/phpunit --filter 'seed 1' tests/TwoPeopleTest.php
 */
final class TwoPeopleTest extends TestCase
{
    use Editors;
    use FirstAdmin;
    use PanelClient;
    use SecondFactorLogin;
    use TestPdfs;
    use Webspace;

    private const string BROT = 'md_01JFQB00000000000000000000';
    private const string LISTE = 'md_01JFQD00000000000000000000';
    private const int STEPS = 45;

    /** @var array<string, array{cookie: string, csrf: string}> */
    private array $people;

    /** @var array<string, string> each person as Change sets name them */
    private array $names = [];
    private TwoPeopleModel $model;
    private Randomizer $random;
    private int $words = 0;

    /** @var list<string> the ID of each entry in the log, the oldest first */
    private array $ids = [];

    /** @var list<array{string, string, string}> each upload that was answered: who, its key, its text */
    private array $uploads = [];

    /** @var list<string> */
    private array $story = [];

    /** @return iterable<string, array{int}> */
    public static function seeds(): iterable
    {
        foreach ([1, 2, 3, 4] as $seed) {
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
            $this->servers = $this->ids = $this->uploads = $this->story = $this->names = [];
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
            'type' => [10, $this->type(...)], 'describe' => [4, $this->describe(...)], 'old tab' => [1, $this->fromAnOldTab(...)], 'publish' => [7, $this->publish(...)],
            'decide' => [4, $this->decide(...)], 'take over' => [5, $this->takeOver(...)], 'discard' => [3, $this->discard(...)], 'restore' => [3, $this->restore(...)],
            'schedule' => [3, $this->schedule(...)], 'take back' => [2, $this->takeBack(...)], 'time passes' => [1, $this->timePasses(...)], 'undo' => [6, $this->undo(...)],
            'undo of the photo' => [2, $this->undoOfThePhoto(...)], 'go offline' => [2, $this->goOffline(...)], 'delete' => [1, $this->deleteAndBringBack(...)],
            'exchange' => [4, $this->exchange(...)], 'send again' => [2, $this->sendAgain(...)],
        ];
        $bag = array_merge(...array_map(static fn (string $act, array $how): array => array_fill(0, $how[0], $act), array_keys($acts), $acts));
        try {
            for ($step = 0; $step < self::STEPS; $step++) {
                $person = $this->one(['anna', 'ben']);
                $act = $this->one($bag);
                $this->story[] = "$step $person $act";
                $acts[$act][1]($person, $person === 'anna' ? 'ben' : 'anna');
            }
        } catch (AssertionFailedError $e) {
            self::fail("With seed $seed:\n" . implode("\n", array_slice($this->story, -25)) . "\n\n{$e->getMessage()}\n" . ($e instanceof \PHPUnit\Framework\ExpectationFailedException ? $e->getComparisonFailure()?->getDiff() : ''));
        }
    }

    private function type(string $person, string $other): void
    {
        [$record, $field] = $this->one([[self::KURS, 'title'], [self::KURS, 'raum'], [self::KURS, 'untertitel'], [self::KURS, '$status'], [self::LISTE, 'title']]);
        $values = ["$record $field" => $field === '$status' ? $this->one(['"listed"', '"unlisted"', '"draft"']) : $this->word()];
        if ($record === self::KURS && $this->chance(3)) {
            $values["$record plaetze"] = (string) $this->random->getInt(1, 9);
        }
        // Someone takes back what they wrote.
        foreach ($this->chance(4) ? $this->model->drafts[$person][$record] ?? [] : [] as $place => [$before]) {
            $values = [$place => $before];
        }
        $this->saves($person, $record, $values);
    }

    private function describe(string $person, string $other): void
    {
        $this->saves($person, self::KURS, $this->chance(3)
            ? [self::BROT . ' focus' => sprintf('{"x":%d,"y":%d}', $this->random->getInt(0, 100), $this->random->getInt(0, 100))]
            : [self::BROT . ' alt' => $this->word()]);
    }

    /** @param array<string, string> $values */
    private function saves(string $person, string $record, array $values): void
    {
        $next = clone $this->model;
        $next->type($person, $record, $values);
        $seen = $this->seen($person, $record);
        $set = self::body($this->call($person, 'GET', self::route($record)))['changeSet'];
        $file = array_values(array_filter(is_array($set) ? self::rows($set['changes']) : [], static fn (array $change): bool => $change['field'] === '$file'));
        $changes = [];
        foreach ($next->drafts[$person][$record] ?? [] as $place => [$before, $after]) {
            [$on, $field] = explode(' ', $place);
            $changes[] = $field === '$file' ? $file[0] : ($on === $record ? [] : ['page' => $on]) + ['field' => $field, 'before' => json_decode($before), 'after' => json_decode($after)];
        }
        $this->does("saves $record " . json_encode($values), $next, [200], [409], fn (): array => $this->call($person, 'PUT', self::route($record) . '/change-set', $seen + ['changes' => $changes]));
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
        $changes = $next->drafts[$person][$record];
        $mayGo = $next->moved($changes) === [];
        if ($mayGo) {
            $next->goesLive($changes);
            $next->holds($person, $record, []);
        }
        $seen = $this->seen($person, $record);
        $this->does("publishes $record", $next, [$mayGo ? 200 : 409], [$mayGo ? 200 : 409], fn (): array => $this->call($person, 'POST', self::route($record) . '/change-set/publish', $seen));
    }

    /** Decides at each place that a colleague changed under the draft. */
    private function decide(string $person, string $other): void
    {
        $record = $this->draftOf($person);
        $changes = $record === null ? [] : $this->model->drafts[$person][$record];
        $moved = $this->model->moved($changes);
        if ($record === null || $moved === []) {
            return;
        }
        $next = clone $this->model;
        [$resolutions, $changes] = $this->choices($record, $moved, $changes);
        $next->holds($person, $record, $changes);
        $seen = $this->seen($person, $record);
        $this->does("decides $record", $next, [200], [200, 409], fn (): array => $this->call($person, 'POST', self::route($record) . '/change-set/resolve', $seen + ['resolutions' => $resolutions]));
    }

    private function takeOver(string $person, string $other): void
    {
        $record = $this->draftOf($other);
        if ($record === null) {
            return;
        }
        $next = clone $this->model;
        $moves = $next->takesOver($person, $other, $record);
        $id = $this->seen($other, $record)['changeSet'];
        $this->does("takes over $record", $next, [$moves ? 200 : 409], [$moves ? 200 : 409], fn (): array => $this->call($person, 'POST', "drafts/$id/take"));
    }

    private function discard(string $person, string $other): void
    {
        $record = $this->draftOf($person);
        if ($record === null) {
            return;
        }
        $next = clone $this->model;
        $next->dropped[$person][] = [$record, $next->drafts[$person][$record]];
        $next->holds($person, $record, []);
        $seen = $this->seen($person, $record);
        $this->does("discards $record", $next, [200], [200], fn (): array => $this->call($person, 'POST', self::route($record) . '/change-set/discard', $seen));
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
        $isFree = !isset($next->drafts[$person][$record]);
        if ($isFree) {
            $set = $this->pending($id);
            $at = array_search([$record, $set], $next->dropped[$person], true);
            self::assertIsInt($at, 'The trash shows a draft nobody discarded.');
            array_splice($next->dropped[$person], $at, 1);
            $next->holds($person, $record, $set);
        }
        $this->does("restores $record", $next, [$isFree ? 200 : 409], [$isFree ? 200 : 409], fn (): array => $this->call($person, 'POST', self::route($record) . '/change-set/restore', ['id' => $id]));
    }

    private function schedule(string $person, string $other): void
    {
        $record = $this->draftOf($person);
        if ($record === null) {
            return;
        }
        $next = clone $this->model;
        $changes = $next->drafts[$person][$record];
        $mayGo = $next->moved($changes) === [];
        $start = 100 + count($this->story);
        $end = $this->chance(2) ? 1000 + $start : null;
        if ($mayGo) {
            $next->scheduled[] = ['record' => $record, 'changes' => $changes, 'start' => $start, 'end' => $end, 'reverts' => null, 'isStuck' => false];
            $next->holds($person, $record, []);
        }
        $seen = $this->seen($person, $record);
        $this->does("schedules $record", $next, [$mayGo ? 200 : 409], [$mayGo ? 200 : 409], fn (): array => $this->call($person, 'POST', self::route($record) . '/change-set/schedule', $seen + ['start' => self::clock($start), 'end' => $end === null ? null : self::clock($end)]));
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
        $isFree = !isset($next->drafts[$person][$record]);
        if ($isFree) {
            $changes = $this->pending($id);
            $at = array_key_first(array_filter($next->scheduled, static fn (array $set): bool => $set['record'] === $record && TwoPeopleModel::sorted($set['changes']) === $changes && ($set['reverts'] !== null) === str_starts_with($id, 'rv_')));
            self::assertIsInt($at, 'Something waits that nobody scheduled.');
            array_splice($next->scheduled, $at, 1);
            $next->holds($person, $record, $changes);
        }
        // The end of a change becomes a draft of its own, so asked again it is gone.
        $this->does("takes back $record", $next, [$isFree ? 200 : 409], [$isFree ? 200 : 409, 404], fn (): array => $this->call($person, 'POST', "scheduled/$id/draft"));
    }

    /** What is due goes online, or waits for a person when someone changed the same. */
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
            $next->goesLive($set['changes'], $set['reverts']);
            if ($set['reverts'] === null && $set['end'] !== null) {
                $next->scheduled[] = ['record' => $set['record'], 'changes' => array_map(static fn (array $change): array => [$change[1], $change[0]], $set['changes']), 'start' => null, 'end' => $set['end'], 'reverts' => count($next->log) - 1, 'isStuck' => false];
            }
        } while (true);
        [$exitCode, $stdout] = $this->leporello(['due'], ['LEPORELLO_TEST_NOW' => gmdate('Y-m-d\TH:i:s\Z', self::instant($now))]);
        self::assertContains($exitCode, [0, 1], $stdout);
        $this->story[] = "  until $now";
        $this->model = $next;
        $this->look('Time passed');
    }

    private function undo(string $person, string $other): void
    {
        $this->undoes($person, self::KURS, null);
    }

    private function undoOfThePhoto(string $person, string $other): void
    {
        $this->undoes($person, self::BROT, self::BROT);
    }

    private function undoes(string $person, string $record, ?string $only): void
    {
        $candidates = array_keys(array_filter($this->model->log, static fn (array $entry): bool => $entry['undoable'] && array_filter(array_keys($entry['changes']), static fn (string $place): bool => str_starts_with($place, self::LISTE) || ($only !== null && !str_starts_with($place, $only))) === []));
        $candidates = $only === null ? $candidates : array_keys(array_filter($this->model->log, static fn (array $entry): bool => $entry['undoable'] && array_filter(array_keys($entry['changes']), static fn (string $place): bool => str_starts_with($place, "$only ")) !== []));
        if ($candidates === []) {
            return;
        }
        // Mostly one of the last.
        $entry = $candidates[max(0, count($candidates) - $this->random->getInt(1, $this->chance(4) ? count($candidates) : min(3, count($candidates))))];
        $id = $this->ids[$entry];
        $back = $this->model->inverse($entry, $only);
        $route = self::route($record) . '/revert';
        $ask = ['id' => $id] + ($only === null ? [] : ['alone' => true]);
        $would = self::body($this->call($person, 'GET', "$route?id=$id" . ($only === null ? '' : '&alone=1')));
        if ($back === []) {
            self::assertSame('alreadyReverted', $would['result'] ?? null);
            $this->does("undoes what is undone, entry $entry", clone $this->model, [409], [409], fn (): array => $this->call($person, 'POST', $route, $ask));

            return;
        }
        $moved = $this->model->moved($back);
        self::assertSame($moved !== [], $would['asks'], 'The question says whether the person has to choose.');
        $next = clone $this->model;
        if ($moved === []) {
            $next->goesLive($back, $entry);
            $this->says($would['what'], $back);
        }
        $status = $moved === [] ? 200 : 409;
        // Sent again, it says that it is undone.
        $this->does("undoes entry $entry", $next, [$status], [$status, 409], fn (): array => $this->call($person, 'POST', $route, $ask), $moved === [] ? 0 : 1);
        if ($moved === []) {
            return;
        }
        if ($this->chance(3)) {
            $this->does('leaves it as it is', clone $this->model, [200], [200, 404], fn (): array => $this->call($person, 'POST', "$route/cancel", ['id' => $id]));

            return;
        }
        $next = clone $this->model;
        [$resolutions, $back] = $this->choices($record, $moved, $back);
        $back = array_filter($back, static fn (array $change): bool => $change[0] !== $change[1]);
        if ($back !== []) {
            $next->goesLive($back, $entry);
        }
        $this->does('chooses ' . json_encode($back), $next, [200], [200, 409], fn (): array => $this->call($person, 'POST', $route, $ask + ['resolutions' => $resolutions]));
    }

    private function goOffline(string $person, string $other): void
    {
        $next = clone $this->model;
        $place = self::KURS . ' $status';
        if ($next->live[$place] !== '"draft"') {
            $next->goesLive([$place => [$next->live[$place], '"draft"']]);
            $changes = $next->drafts[$person][self::KURS] ?? [];
            if (isset($changes[$place])) {
                $changes[$place][0] = '"draft"';
                $next->holds($person, self::KURS, $changes);
            }
        }
        $this->does('takes it off the Website', $next, [200], [200], fn (): array => $this->call($person, 'POST', 'pages/' . self::KURS . '/offline'));
    }

    /** The Page goes and comes back, and with it what the other has open on it. */
    private function deleteAndBringBack(string $person, string $other): void
    {
        if (isset($this->model->drafts[$person][self::KURS])) {
            return;
        }
        $page = self::body($this->call($person, 'GET', 'pages/' . self::KURS));
        $saved = $this->call($person, 'PUT', 'pages/' . self::KURS . '/change-set', ['changeSet' => null, 'rev' => 0, 'changes' => [['field' => '$page', 'before' => $this->json($this->read(self::KURS_FILE)), 'after' => null], ['field' => '$path', 'before' => $page['path'], 'after' => null]]]);
        self::assertSame(200, $saved['status'], $saved['body']);
        $gone = $this->call($person, 'POST', 'pages/' . self::KURS . '/change-set/publish', $this->seen($person, self::KURS));
        self::assertSame(200, $gone['status'], $gone['body']);
        $held = array_filter(self::rows(self::body($this->call($person, 'GET', 'pages'))['drafts']), static fn (array $draft): bool => $draft['record'] === self::KURS);
        self::assertCount(isset($this->model->drafts[$other][self::KURS]) ? 1 : 0, $held, 'What a colleague has open on a Page that goes stays.');
        $next = clone $this->model;
        $next->goesLive([], undoable: false);
        $next->goesLive([], undoable: false);
        $this->does('brings the deleted Page back', $next, [200], [200, 404], fn (): array => $this->call($person, 'POST', 'trash/' . self::KURS, []));
    }

    private function exchange(string $person, string $other): void
    {
        $text = 'Liste ' . $this->word();
        $key = '01JFQA' . strtoupper(sprintf('%020d', count($this->uploads) + 1));
        $next = clone $this->model;
        $next->type($person, self::LISTE, [self::LISTE . ' $file' => self::version($text)]);
        $this->uploads[] = [$person, $key, $text];
        $this->does("exchanges the file for $text", $next, [201], [201], fn (): array => $this->sends($person, $key, $text));
    }

    /** A tab that never heard the answer sends a file again, long after others took its place. */
    private function sendAgain(string $person, string $other): void
    {
        $sent = array_values(array_filter($this->uploads, static fn (array $upload): bool => $upload[0] === $person));
        if ($sent === []) {
            return;
        }
        [, $key, $text] = $this->one($sent);
        $this->does("sends $text again", clone $this->model, [201], [201], fn (): array => $this->sends($person, $key, $text));
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function sends(string $person, string $key, string $text): array
    {
        return $this->request('PUT', '/panel/api/media/' . self::LISTE . '/file', [
            'Cookie' => $this->people[$person]['cookie'],
            'X-Leporello-Csrf' => $this->people[$person]['csrf'],
            'Content-Type' => 'application/octet-stream',
            'X-Leporello-File-Name' => 'liste.pdf',
            'X-Leporello-Upload' => $key,
        ], self::textPdf([$text]));
    }

    private static function version(string $text): string
    {
        return (string) json_encode(substr(hash('sha256', self::textPdf([$text])), 0, 16) . '.pdf');
    }

    /**
     * Sends a request, one in three times to a server that dies at one of its writes. What is there afterwards is
     * $next, or, right after a death, what was there before; and $next once it is sent again.
     *
     * @param list<int> $statuses what it may answer
     * @param list<int> $again what it may answer when it is sent again
     * @param \Closure(): array{status: int, headers: array<string, string>, body: string} $send
     * @param int $waiting how many undoings wait for an answer after it
     */
    private function does(string $what, TwoPeopleModel $next, array $statuses, array $again, \Closure $send, int $waiting = 0): void
    {
        $this->story[] = "  $what";
        $answer = null;
        if ($this->chance(3)) {
            $point = $this->random->getInt(1, 14);
            $this->restartServer(['LEPORELLO_TEST_CRASH_AT' => (string) $point]);
            try {
                $answer = $send();
            } catch (AssertionFailedError $e) {
                self::assertStringContainsString('killed by signal 9', $e->getMessage());
                $this->story[] = "  dies at write $point";
            }
            $this->restartServer([]);
        } else {
            $answer = $send();
        }
        if ($answer === null) {
            [$before, $after] = [$this->model->said(), $next->said()];
            // Whoever looks first may find it unfinished, but never in between.
            $isGone = $this->call('anna', 'GET', 'pages/' . self::KURS)['status'] === 404;
            $drafts = $isGone ? $next->drafts : $this->draftsNow();
            self::assertContains($drafts, [$this->model->drafts, $next->drafts], "Half of it happened:\n" . json_encode($drafts, JSON_PRETTY_PRINT) . "\nand before:\n$before\nand after:\n$after");
            $answer = $send();
            $statuses = [...$statuses, ...$again];
        }
        self::assertContains($answer['status'], $statuses, $answer['body']);
        $this->model = $next;
        $this->look($what, $waiting);
    }

    /** Holds what is there against the model. */
    private function look(string $what, int $waiting = 0): void
    {
        $there = clone $this->model;
        $page = $this->json($this->read(self::KURS_FILE));
        $there->live = [];
        foreach (array_keys($this->model->live) as $place) {
            [$record, $field] = explode(' ', $place);
            $holder = $record === self::KURS ? $page : $this->json($this->read("media/$record/media.json"));
            $there->live[$place] = self::shown($field, match ($field) {
                '$status' => $holder->status ?? null,
                '$file' => $holder->file ?? null,
                default => self::in($holder, 'fields', $field),
            });
        }
        $there->drafts = $this->draftsNow();
        $there->dropped = ['anna' => [], 'ben' => []];
        $there->scheduled = [];
        $there->taken = 0;
        $undoings = 0;
        foreach ($this->pendingFiles() as $file) {
            $set = $this->json($this->read("content/.changes/pending/$file"));
            $id = basename($file, '.json');
            $record = self::text($set->record ?? self::in($set, 'changes', 0, 'page'));
            $person = $this->nameOf(self::text($set->author));
            match (true) {
                $set->status === 'rejected' && $set->rejectedBy === $set->author => $there->dropped[$person][] = [$record, $this->pending($id)],
                $set->status === 'rejected' => $there->taken++,
                isset($set->publishAt) => $there->scheduled[] = ['record' => $record, 'changes' => $this->pending($id), 'start' => null, 'end' => null, 'reverts' => null, 'isStuck' => false],
                isset($set->reverts) => $undoings++,
                default => null,
            };
        }
        self::assertSame($this->model->said(), $there->said(), $what);
        self::assertSame($waiting, $undoings, 'No undoing waits that nobody asked for.');
        self::assertFileDoesNotExist("$this->site/content/.changes/together.json");
        for ($seq = count($this->ids) + 1; ($entry = $this->logEntry($seq)) !== null; $seq++) {
            $this->ids[] = self::text($entry['id']);
        }
        self::assertCount(count($this->model->log), $this->ids, 'Each act that goes online is one entry of the history.');
        $all = array_map(static fn (array $draft): string => self::text($draft['by']) . ' ' . self::text($draft['record']), self::rows(self::body($this->call('anna', 'GET', 'pages'))['drafts']));
        self::assertSame(array_values(array_unique($all)), $all, 'Nobody has two drafts of one thing.');
        self::assertCount(count($this->model->drafts['anna']) + count($this->model->drafts['ben']), $all, 'The team sees every draft.');
    }

    /** @return array<string, array<string, array<string, array{string, string}>>> what each person's panel shows them of their drafts */
    private function draftsNow(): array
    {
        $drafts = [];
        foreach (['anna', 'ben'] as $person) {
            $drafts[$person] = [];
            foreach ([self::LISTE, self::KURS] as $record) {
                $set = self::body($this->call($person, 'GET', self::route($record)))['changeSet'];
                foreach (is_array($set) ? self::rows($set['changes']) : [] as $change) {
                    $field = self::text($change['field']);
                    $drafts[$person][$record][self::text($change['page'] ?? $record) . " $field"] = [self::shown($field, $change['before']), self::shown($field, $change['after'])];
                }
                if (isset($drafts[$person][$record])) {
                    ksort($drafts[$person][$record]);
                }
            }
        }

        return $drafts;
    }

    /** @return array<string, array{string, string}> what the pending set $id changes */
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
     * @param array<string, array{string, string}> $back
     */
    private function says(mixed $lines, array $back): void
    {
        self::assertIsArray($lines);
        $said = implode("\n", array_map(self::text(...), $lines));
        foreach ($back as $place => [, $after]) {
            $value = json_decode($after);
            if (is_string($value) && !str_contains($place, '$')) {
                self::assertStringContainsString('„' . str_replace("\n", ' ', $value) . '“ statt', $said, "The question before undoing says what $place is then.");
            }
        }
    }

    /**
     * @param list<string> $moved
     * @param array<string, array{string, string}> $changes
     * @return array{list<array<string, mixed>>, array<string, array{string, string}>} the choices, and what is left of the changes with them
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
        // So that no act waits for a file this Site came without.
        self::assertSame(200, $this->call('anna', 'GET', 'media')['status']);
        $this->model = new TwoPeopleModel();
        $page = $this->json($this->read(self::KURS_FILE));
        foreach (['title', 'raum', 'untertitel', 'plaetze'] as $field) {
            $this->model->live[self::KURS . " $field"] = self::shown($field, self::in($page, 'fields', $field));
        }
        $this->model->live[self::KURS . ' $status'] = '"listed"';
        $photo = $this->json($this->read('media/' . self::BROT . '/media.json'));
        $this->model->live[self::BROT . ' alt'] = self::shown('alt', self::in($photo, 'fields', 'alt'));
        $this->model->live[self::BROT . ' focus'] = 'null';
        $list = $this->json($this->read('media/' . self::LISTE . '/media.json'));
        $this->model->live[self::LISTE . ' title'] = self::shown('title', self::in($list, 'fields', 'title'));
        $this->model->live[self::LISTE . ' $file'] = self::shown('$file', $list->file);
        $this->look('Nobody did anything yet');
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function call(string $person, string $method, string $path, mixed $body = null): array
    {
        $headers = ['Cookie' => $this->people[$person]['cookie']] + ($method === 'GET' ? [] : ['X-Leporello-Csrf' => $this->people[$person]['csrf'], 'Content-Type' => 'application/json']);

        return $this->request($method, "/panel/api/$path", $headers, $body === null ? '' : (string) json_encode($body === [] ? new \stdClass() : $body, JSON_UNESCAPED_UNICODE));
    }

    /** @return array{changeSet: ?string, rev: int} the draft as the person's tab shows it */
    private function seen(string $person, string $record): array
    {
        $set = self::body($this->call($person, 'GET', self::route($record)))['changeSet'];
        if (!is_array($set)) {
            return ['changeSet' => null, 'rev' => 0];
        }
        self::assertIsInt($set['rev']);

        return ['changeSet' => self::text($set['id']), 'rev' => $set['rev']];
    }

    private function draftOf(string $person): ?string
    {
        $records = array_keys($this->model->drafts[$person]);

        return $records === [] ? null : $this->one($records);
    }

    private function nameOf(string $author): string
    {
        return $this->names[$author] ?? 'the schedule';
    }

    private static function route(string $record): string
    {
        return (str_starts_with($record, 'md_') ? 'media/' : 'pages/') . $record;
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
