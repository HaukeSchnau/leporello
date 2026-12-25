<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Seam 2 on a fixed clock: an editor gives a draft a start and an optional end on the Site's wall
 * clock. It goes live and back by itself, its times can change until then, and a set that conflicts
 * at its time mails its author once.
 */
final class ScheduleTest extends TestCase
{
    use SecondFactorLogin;
    use Editors;
    use FirstAdmin;
    use PanelClient;
    use SiteConfig;
    use SmtpSink;
    use Webspace {
        setUp as private setUpWebspace;
        tearDown as private tearDownWebspace;
    }

    private const string NOW = '2027-12-18T09:00:00Z';
    private const string START = '2027-12-20T00:00';
    private const string END = '2028-01-02T00:00';
    /** Midnight in Berlin, an hour ahead of UTC in winter. */
    private const string START_UTC = '2027-12-19T23:00:00Z';
    private const string END_UTC = '2028-01-01T23:00:00Z';
    private const string BEN = 'ben@backstube-moewe.test';
    private const string BENS_PASSWORD = 'Roggen und Dinkel 42';
    private const string OTHER = 'cs_01JFQC0THER000000000000000';

    private string $annaId;

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->annaId = $this->createFirstAdmin(self::EMAIL, self::PASSWORD);
        $this->at(self::NOW);
        $this->anna = $this->logIn();
    }

    protected function tearDown(): void
    {
        $this->stopMailbox();
        $this->tearDownWebspace();
    }

    public function testADraftWithAStartAndAnEndIsApprovedAndGoesLiveAndBackByItself(): void
    {
        $id = $this->schedule(['title' => 'Kurs im Advent']);

        $set = $this->pending($id);
        self::assertSame(['approved', "user:$this->annaId", "user:$this->annaId", self::START_UTC, self::END_UTC], [$set['status'], $set['author'], $set['approvedBy'], $set['publishAt'], $set['revertAt']]);
        self::assertSame('Brotbackkurs', $this->live('title'));
        self::assertNull(self::body($this->api('GET', 'pages/' . self::KURS))['changeSet'], 'It is no draft any more.');
        [$entry] = $this->scheduled();
        self::assertSame(
            [$id, 'change', 'approved', true, self::KURS, 'Brotbackkurs', self::START, self::END, 1, 0],
            [$entry['id'], $entry['kind'], $entry['status'], $entry['mine'], $entry['record'], $entry['title'], $entry['start'], $entry['end'], $entry['changes'], $entry['moved']],
        );

        $before = $this->read(self::KURS_FILE);
        $this->at('2027-12-19T22:59:59Z');
        $this->visit();
        self::assertSame('Brotbackkurs', $this->live('title'));
        $this->at(self::START_UTC);
        $this->visit();
        self::assertSame('Kurs im Advent', $this->live('title'));
        [$end] = $this->scheduled();
        self::assertSame(['revert', true, null, self::END], [$end['kind'], $end['mine'], $end['start'], $end['end']]);
        $this->at(self::END_UTC);
        $this->visit();
        self::assertSame($before, $this->read(self::KURS_FILE));
        self::assertSame([], $this->scheduled());
    }

    /** @return iterable<string, array{mixed, mixed, string}> */
    public static function refusedTimes(): iterable
    {
        yield 'no start' => [null, self::END, 'start'];
        yield 'no time' => ['2027-12-20', null, 'start'];
        yield 'no day of the calendar' => ['2027-02-30T10:00', null, 'start'];
        yield 'a start that has passed' => ['2027-12-18T10:00', null, 'startPassed'];
        yield 'an end at the start' => [self::START, self::START, 'endBeforeStart'];
        yield 'an end that is no time' => [self::START, 'bald', 'end'];
        yield 'a start the clocks skip in spring' => ['2028-03-26T02:30', null, 'startSkipped'];
        yield 'an end the clocks skip in spring' => [self::START, '2028-03-26T02:30', 'endSkipped'];
    }

    #[DataProvider('refusedTimes')]
    public function testATimeThatCannotWorkIsRefusedAndTheDraftStaysADraft(mixed $start, mixed $end, string $code): void
    {
        self::assertSame(200, $this->autosave(0, ['title' => 'Kurs im Advent'])['status']);

        $answer = $this->api('POST', 'pages/' . self::KURS . '/change-set/schedule', ['rev' => 1, 'start' => $start, 'end' => $end]);

        self::assertSame([422, $code], [$answer['status'], self::body($answer)['code']], $answer['body']);
        self::assertSame('editing', $this->pending(basename($this->pendingFiles()[0], '.json'))['status']);
    }

    public function testATimeTheClocksRepeatInAutumnIsItsFirstOccurrence(): void
    {
        $id = $this->schedule(['title' => 'Kurs im Herbst'], '2028-10-29T02:30', '2028-10-29T03:00');

        self::assertSame(['2028-10-29T00:30:00Z', '2028-10-29T02:00:00Z'], [$this->pending($id)['publishAt'], $this->pending($id)['revertAt']]);
        self::assertSame('2028-10-29T02:30', $this->scheduled()[0]['start']);
    }

    public function testSchedulingOverAFieldThatChangedSinceIsRefusedAtOnce(): void
    {
        self::assertSame(200, $this->autosave(0, ['title' => 'Kurs im Advent'])['status']);
        $this->publishAsColleague(['title' => ['Brotbackkurs', 'Ausgebucht']]);

        $answer = $this->api('POST', 'pages/' . self::KURS . '/change-set/schedule', ['rev' => 1, 'start' => self::START, 'end' => null]);

        self::assertSame([409, 'conflicted'], [$answer['status'], self::body($answer)['code']]);
        self::assertSame([], $this->scheduled());
        $draft = self::body($this->api('GET', 'pages/' . self::KURS))['changeSet'];
        self::assertIsArray($draft);
        self::assertSame([['field' => 'title', 'now' => 'Ausgebucht']], $draft['moved']);
    }

    public function testAnInvalidOrOutdatedDraftIsNotScheduled(): void
    {
        self::assertSame(200, $this->autosave(0, ['title' => 'Kurs im Advent'])['status']);
        self::assertSame(200, $this->autosave(1, ['title' => 'Kurs im Schnee'])['status']);

        $stale = $this->api('POST', 'pages/' . self::KURS . '/change-set/schedule', ['rev' => 1, 'start' => self::START, 'end' => null]);

        self::assertSame([409, 'stale'], [$stale['status'], self::body($stale)['code']]);
        $created = self::body($this->api('POST', 'pages', ['template' => 'termin', 'path' => 'termine/osterbacken', 'fields' => ['title' => 'Osterbacken']]));
        self::assertIsString($created['id']);
        $invalid = $this->api('POST', "pages/{$created['id']}/change-set/schedule", ['rev' => 1, 'start' => self::START, 'end' => null]);
        self::assertSame([422, 'invalid'], [$invalid['status'], self::body($invalid)['code']], 'Its start Field is required: ' . $invalid['body']);
        self::assertSame([], $this->scheduled());
    }

    public function testAConflictAtTheStartMailsTheAuthorOnceAndTheOtherDueSetStillGoesLive(): void
    {
        $this->startMailbox();
        $this->at(self::NOW);
        $id = $this->schedule(['title' => "Kurs im Advent"]);
        $this->pendingSet(self::OTHER, 'user:ben', ['raum' => ['Backstube', 'Keller']], self::START_UTC);
        $this->publishAsColleague(['title' => ['Brotbackkurs', 'Ausgebucht']]);
        self::assertSame(1, $this->entry($id)['moved'], 'The panel warns before the start already.');

        $this->at(self::START_UTC);
        self::assertStringContainsString('Ausgebucht', $this->visit());

        self::assertSame(['Ausgebucht', 'Keller'], [$this->live('title'), $this->live('raum')]);
        self::assertSame(['conflicted', 1], [$this->entry($id)['status'], $this->entry($id)['moved']]);
        [$mail] = $this->mails(1);
        self::assertSame([self::EMAIL], $mail['to']);
        self::assertSame('Eine geplante Änderung ist nicht online gegangen', iconv_mime_decode($mail['headers']['subject'], 0, 'UTF-8'));
        self::assertStringContainsString('„Ausgebucht“', $mail['body']);
        self::assertStringContainsString('20.12.2027 um 00:00 Uhr', $mail['body'], 'On the Site\'s wall clock.');
        self::assertStringContainsString('https://backstube-moewe.test/panel/#/geplant', $mail['body']);

        foreach (['2027-12-21T00:00:00Z', '2027-12-22T00:00:00Z'] as $later) {
            $this->at($later);
            $this->visit();
            $this->leporello(['due'], ['LEPORELLO_TEST_NOW' => $later]);
        }
        usleep(300_000);
        $this->mails(1);
    }

    public function testAMailThatFailsStopsNeitherTheRunNorTheVisit(): void
    {
        $this->startMailbox(trusted: false);
        $this->at(self::NOW);
        $id = $this->schedule(['title' => 'Kurs im Advent']);
        $this->pendingSet(self::OTHER, 'user:ben', ['raum' => ['Backstube', 'Keller']], '2027-12-19T23:00:01Z');
        $this->publishAsColleague(['title' => ['Brotbackkurs', 'Ausgebucht']]);

        $this->at('2027-12-19T23:00:01Z');
        self::assertStringContainsString('Ausgebucht', $this->visit());

        self::assertSame('Keller', $this->live('raum'), 'The set after the conflict goes live.');
        self::assertSame('conflicted', $this->entry($id)['status']);
        self::assertStringContainsString('a mail did not go out', $this->serverLog());
        $this->assertNoMail();
    }

    public function testAnEndThatConflictsMailsWhoeverScheduledTheChange(): void
    {
        $this->startMailbox();
        $this->at(self::NOW);
        $this->schedule(['title' => 'Kurs im Advent']);
        $this->at(self::START_UTC);
        $this->visit();
        $this->publishAsColleague(['title' => ['Kurs im Advent', 'Ausgebucht']]);

        $this->at(self::END_UTC);
        $this->visit();

        [$end] = $this->scheduled();
        self::assertSame(['revert', 'conflicted', true], [$end['kind'], $end['status'], $end['mine']]);
        [$mail] = $this->mails(1);
        self::assertSame([self::EMAIL], $mail['to']);
        self::assertSame('Eine geplante Änderung wurde nicht zurückgenommen', iconv_mime_decode($mail['headers']['subject'], 0, 'UTF-8'));

        self::assertIsString($end['id']);
        $taken = $this->api('POST', "scheduled/{$end['id']}/draft");
        self::assertSame(200, $taken['status'], $taken['body']);
        self::assertFileDoesNotExist("$this->site/content/.changes/pending/{$end['id']}.json");
        $draft = self::body($this->api('GET', 'pages/' . self::KURS))['changeSet'];
        self::assertIsArray($draft);
        self::assertSame([['field' => 'title', 'before' => 'Kurs im Advent', 'after' => 'Brotbackkurs']], $draft['changes']);
        self::assertSame([['field' => 'title', 'now' => 'Ausgebucht']], $draft['moved']);
    }

    public function testAnAssistantsConflictMailsThePersonItWorksFor(): void
    {
        $this->startMailbox();
        $this->at(self::NOW);
        $made = self::body($this->api('POST', "accounts/$this->annaId/tokens", ['name' => 'Claude']))['token'];
        self::assertIsArray($made);
        self::assertIsString($made['id']);
        $this->pendingSet(self::OTHER, "mcp:{$made['id']}", ['title' => ['Ein alter Titel', 'Kurs im Advent']], self::START_UTC);
        $this->leporello(['due'], ['LEPORELLO_TEST_NOW' => self::NOW]);

        $this->at(self::START_UTC);
        $this->visit();

        self::assertSame([self::EMAIL], $this->mails(1)[0]['to']);
        self::assertSame('assistant', $this->scheduled()[0]['by']);
        self::assertSame(200, $this->api('POST', 'scheduled/' . self::OTHER . '/draft')['status']);
        $proposal = $this->pending(self::OTHER);
        self::assertSame(['proposed', false], [$proposal['status'], isset($proposal['approvedBy'])], 'An Assistant\'s set goes back to its review.');
    }

    public function testTheTimesCanChangeUntilTheStartAndTheEndUntilTheEnd(): void
    {
        $id = $this->schedule(['title' => 'Kurs im Advent']);

        $moved = $this->reschedule($id, ['start' => '2027-12-21T06:00', 'end' => '2027-12-27T06:00']);
        self::assertSame(200, $moved['status'], $moved['body']);
        self::assertSame(['2027-12-21T05:00:00Z', '2027-12-27T05:00:00Z'], [$this->pending($id)['publishAt'], $this->pending($id)['revertAt']]);
        self::assertSame(200, $this->reschedule($id, ['start' => self::START, 'end' => null])['status']);
        self::assertArrayNotHasKey('revertAt', $this->pending($id));
        self::assertSame(422, $this->reschedule($id, ['start' => self::START, 'end' => '2027-12-19T00:00'])['status']);
        self::assertSame(200, $this->reschedule($id, ['start' => self::START, 'end' => self::END])['status']);

        $this->at(self::START_UTC);
        $this->visit();
        self::assertSame([404, 'gone'], (function (string $id): array {
            $late = $this->reschedule($id, ['start' => self::END, 'end' => null], ['start' => self::START, 'end' => self::END]);

            return [$late['status'], self::body($late)['code']];
        })($id));
        $revert = 'rv_' . substr($id, 3);
        self::assertSame(200, $this->reschedule($revert, ['end' => '2028-01-10T00:00'])['status']);
        self::assertSame('2028-01-09T23:00:00Z', $this->pending($revert)['publishAt']);
        $this->at(self::END_UTC);
        $this->visit();
        self::assertSame('Kurs im Advent', $this->live('title'), 'The later end holds.');
    }

    public function testTimesAColleagueChangedSinceTheListWasReadAreNotReplaced(): void
    {
        $id = $this->schedule(['title' => 'Kurs im Advent']);
        $read = ['start' => self::START, 'end' => self::END];
        self::assertSame(200, $this->reschedule($id, ['start' => '2027-12-21T06:00', 'end' => '2027-12-27T06:00'], $read)['status'], 'A colleague moves it.');

        $moved = $this->reschedule($id, ['start' => self::START, 'end' => '2027-12-24T00:00'], $read);
        $cancelled = $this->reschedule($id, ['start' => self::START, 'end' => null], $read);

        self::assertSame([[409, 'timesMoved'], [409, 'timesMoved']], [[$moved['status'], self::body($moved)['code']], [$cancelled['status'], self::body($cancelled)['code']]]);
        self::assertSame(['2027-12-21T05:00:00Z', '2027-12-27T05:00:00Z'], [$this->pending($id)['publishAt'], $this->pending($id)['revertAt']]);
        self::assertSame(400, $this->api('PUT', "scheduled/$id", $read)['status'], 'A panel from before names no times it saw.');
        self::assertSame(200, $this->reschedule($id, ['start' => self::START, 'end' => '2027-12-24T00:00'])['status'], 'Once seen, they can change.');
    }

    public function testADraftMadeOnAnOldValueIsNotScheduled(): void
    {
        $this->publishAsColleague(['title' => ['Brotbackkurs', 'Brotbackkurs (ausgebucht)']]);
        $saved = $this->api('PUT', 'pages/' . self::KURS . '/change-set', ['rev' => 0, 'changes' => [['field' => 'title', 'before' => 'Brotbackkurs', 'after' => 'Kurs im Advent']]]);
        self::assertSame(200, $saved['status'], $saved['body']);

        $scheduled = $this->api('POST', 'pages/' . self::KURS . '/change-set/schedule', ['rev' => 1, 'start' => self::START, 'end' => null]);

        self::assertSame([409, 'conflicted'], [$scheduled['status'], self::body($scheduled)['code']], $scheduled['body']);
        self::assertSame([], $this->scheduled());
    }

    public function testASetWhoseTimePassedDuringARollbackSaysSoAndTakesANewTime(): void
    {
        self::assertSame(200, $this->api('PUT', 'pages/' . self::KURS . '/change-set', ['rev' => 0, 'changes' => [['field' => '$status', 'before' => 'listed', 'after' => 'draft']]])['status']);
        $id = self::stringAt(self::body($this->api('POST', 'pages/' . self::KURS . '/change-set/schedule', ['rev' => 1, 'start' => self::START, 'end' => self::END])), 'id');
        self::assertSame(0, $this->leporello(['migrate', '1'], ['LEPORELLO_TEST_NOW' => self::NOW])[0]);
        self::assertSame([], $this->pendingFiles(), 'The older release has no place for it.');
        self::assertSame(0, $this->leporello(['migrate'], ['LEPORELLO_TEST_NOW' => '2027-12-20T08:00:00Z'])[0]);
        $this->at('2027-12-20T08:00:00Z');

        self::assertSame(['missed', 0], [$this->entry($id)['status'], $this->entry($id)['moved']]);

        $late = $this->reschedule($id, ['start' => self::START, 'end' => self::END]);
        self::assertSame([422, 'startPassed'], [$late['status'], self::body($late)['code']]);
        $again = $this->reschedule($id, ['start' => '2027-12-21T06:00', 'end' => self::END]);
        self::assertSame(200, $again['status'], $again['body']);
        self::assertSame('approved', $this->entry($id)['status']);
        $this->at('2027-12-21T05:00:00Z');
        self::assertSame(404, $this->get('/termine/brotbackkurs/')['status']);
        self::assertSame('draft', self::decode($this->read(self::KURS_FILE))['status']);
    }

    public function testCancellingTheEndDeletesTheScheduledRevertAndTheChangeStays(): void
    {
        $id = $this->schedule(['title' => 'Kurs im Advent']);
        $revert = 'rv_' . substr($id, 3);
        $this->at(self::START_UTC);
        $this->visit();
        self::assertSame(["$revert.json"], $this->pendingFiles());

        self::assertSame(200, $this->reschedule($revert, ['end' => null])['status']);

        self::assertSame([], $this->pendingFiles());
        $this->at('2028-01-05T00:00:00Z');
        $this->visit();
        self::assertSame([[], 'Kurs im Advent'], [$this->pendingFiles(), $this->live('title')]);
        self::assertSame(404, $this->reschedule($revert, ['end' => null], ['start' => null, 'end' => self::END])['status']);
    }

    public function testAScheduledSetGoesBackToTheDraftOfWhoeverTakesIt(): void
    {
        $id = $this->schedule(['title' => 'Kurs im Advent']);
        self::assertSame(200, $this->autosave(0, ['raum' => 'Keller'])['status'], 'A fresh draft beside the scheduled set.');

        $blocked = $this->api('POST', "scheduled/$id/draft");
        self::assertSame([409, 'draftExists'], [$blocked['status'], self::body($blocked)['code']]);
        self::assertSame('approved', $this->pending($id)['status']);
        self::assertSame(200, $this->autosave(1, [])['status']);

        $taken = $this->api('POST', "scheduled/$id/draft");
        self::assertSame([200, self::KURS], [$taken['status'], self::body($taken)['record']]);
        $draft = $this->pending($id);
        self::assertSame(['editing', 2, "user:$this->annaId"], [$draft['status'], $draft['rev'], $draft['author']]);
        self::assertSame([], array_intersect_key($draft, ['publishAt' => 1, 'revertAt' => 1, 'approvedBy' => 1]));
        self::assertSame(409, $this->autosave(1, ['title' => 'Aus einem alten Tab'])['status'], 'A tab from before is stale.');
        self::assertSame(200, $this->api('POST', 'pages/' . self::KURS . '/change-set/schedule', ['changeSet' => $id, 'rev' => 2, 'start' => self::START, 'end' => null])['status']);

        $admin = $this->anna;
        $ben = $this->createEditor($admin, self::BEN, self::BENS_PASSWORD);
        $login = $this->request('POST', '/panel/api/login', ['Content-Type' => 'application/json'], (string) json_encode(['email' => self::BEN, 'password' => self::BENS_PASSWORD]));
        $this->anna = ['cookie' => self::cookieOf($login), 'csrf' => self::stringAt(self::body($login), 'csrf')];
        self::assertSame([false, 'person'], [$this->entry($id)['mine'], $this->entry($id)['by']]);
        self::assertSame(200, $this->api('POST', "scheduled/$id/draft")['status']);
        self::assertSame("user:$ben", $this->pending($id)['author']);
        self::assertStringNotContainsString(self::EMAIL, $this->api('GET', 'scheduled')['body']);
    }

    public function testAPendingFileTheScheduleSkipsNeverHidesTheOthers(): void
    {
        $id = $this->schedule(['title' => 'Kurs im Advent']);
        $this->pendingSet('cs_01JFQC0THER000000000000001', 'user:ben', ['raum' => ['Backstube', 'Keller']], 'bald');
        $this->pendingSet('cs_01JFQC0THER000000000000002', 'user:ben', [], self::START_UTC);
        file_put_contents("$this->site/content/.changes/pending/cs_01JFQC0THER000000000000003.json", '{');

        self::assertSame([$id], array_column($this->scheduled(), 'id'));
    }

    public function testOnlyALoggedInEditorWithTheCsrfTokenChangesTheSchedule(): void
    {
        $id = $this->schedule(['title' => 'Kurs im Advent']);

        self::assertSame(401, $this->get('/panel/api/scheduled')['status']);
        self::assertSame(403, $this->request('PUT', "/panel/api/scheduled/$id", ['Cookie' => $this->anna['cookie']], '{"start":null}')['status']);
        self::assertSame(400, $this->reschedule('kaputt', ['end' => null], [])['status']);
        self::assertSame(404, $this->reschedule(self::OTHER, ['start' => self::START, 'end' => null], ['start' => self::START, 'end' => null])['status']);
    }

    /**
     * Saves $after as Anna's draft and schedules it.
     *
     * @param array<string, mixed> $after
     * @return string the set's ID
     */
    private function schedule(array $after, string $start = self::START, ?string $end = self::END): string
    {
        $saved = $this->autosave(0, $after);
        self::assertSame(200, $saved['status'], $saved['body']);
        $scheduled = $this->api('POST', 'pages/' . self::KURS . '/change-set/schedule', ['rev' => 1, 'start' => $start, 'end' => $end]);
        self::assertSame(200, $scheduled['status'], $scheduled['body']);

        return self::stringAt(self::body($scheduled), 'id');
    }

    /**
     * Changes a scheduled set's times, as someone who saw $before: what the list says now, unless given.
     *
     * @param array{start?: string, end: ?string} $times
     * @param ?array<string, ?string> $before
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function reschedule(string $id, array $times, ?array $before = null): array
    {
        return $this->api('PUT', "scheduled/$id", ['before' => (object) ($before ?? array_intersect_key($this->entry($id), ['start' => 1, 'end' => 1]))] + $times);
    }

    /** @return list<array<mixed>> what the panel lists as scheduled */
    private function scheduled(): array
    {
        $answer = $this->api('GET', 'scheduled');
        self::assertSame(200, $answer['status'], $answer['body']);
        $body = self::body($answer);
        self::assertSame('Europe/Berlin', $body['zone']);
        self::assertIsArray($body['scheduled']);

        return array_values(array_filter($body['scheduled'], is_array(...)));
    }

    /** @return array<mixed> */
    private function entry(string $id): array
    {
        return array_column($this->scheduled(), null, 'id')[$id] ?? self::fail("$id is not listed.");
    }

    /** A visitor's look at the Brotbackkurs, which wakes PHP when something is due. */
    private function visit(): string
    {
        $visit = $this->get('/termine/brotbackkurs/');
        self::assertSame(200, $visit['status'], $visit['body']);

        return $visit['body'];
    }

    /** @param array<string, array{mixed, mixed}> $changes Field => [before, after] */
    private function pendingSet(string $id, string $author, array $changes, string $publishAt): void
    {
        file_put_contents("$this->site/content/.changes/pending/$id.json", (string) json_encode([
            'id' => $id, 'status' => 'approved', 'format' => 2, 'author' => $author, 'publishAt' => $publishAt,
            'changes' => array_map(static fn (string $field, array $values) => ['page' => self::KURS, 'field' => $field, 'before' => $values[0], 'after' => $values[1]], array_keys($changes), $changes),
        ]));
    }

    /** @return array<mixed> */
    private function pending(string $id): array
    {
        return self::decode($this->read("content/.changes/pending/$id.json"));
    }

    private function at(string $now): void
    {
        $this->restartServer(['LEPORELLO_TEST_NOW' => $now]);
    }
}
