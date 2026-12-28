<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Seam 2: "Rückgängig" after a Publish, conflicts resolved Field by Field, and the editing Change set
 * once the live Site moved under it.
 */
final class RevertTest extends TestCase
{
    private const string KONTAKT = 'pg_01JFQ9K0NTAKT0000000000000';

    use FirstAdmin;
    use PanelClient;
    use SecondFactorLogin;
    use Webspace {
        setUp as private setUpWebspace;
    }

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->createFirstAdmin(self::EMAIL, self::PASSWORD);
        $this->anna = $this->logIn();
    }

    public function testRueckgaengigPutsThePageBackThroughANewChangeSetThatRevertsThePublishedOne(): void
    {
        $id = $this->publishAsAnna(['title' => 'Brotbackkurs am Hafen', 'raum' => 'Hafenspeicher']);

        $revert = $this->api('POST', 'pages/' . self::KURS . '/revert', ['id' => $id]);

        self::assertSame(200, $revert['status'], $revert['body']);
        self::assertSame(['live', 2], [self::body($revert)['result'], self::body($revert)['seq']]);
        self::assertSame(['Brotbackkurs', 'Backstube'], [$this->live('title'), $this->live('raum')]);
        $entry = $this->logEntry(2);
        self::assertIsArray($entry);
        self::assertSame($id, $entry['reverts']);
        self::assertSame($entry['author'], $entry['approvedBy']);
        self::assertStringStartsWith('user:us_', self::string($entry['author']));
        self::assertSame([
            ['page' => self::KURS, 'field' => 'title', 'before' => 'Brotbackkurs am Hafen', 'after' => 'Brotbackkurs'],
            ['page' => self::KURS, 'field' => 'raum', 'before' => 'Hafenspeicher', 'after' => 'Backstube'],
        ], $entry['changes']);
        self::assertSame([], $this->pendingFiles());
        self::assertStringContainsString('>Brotbackkurs</h1>', $this->get('/termine/brotbackkurs/')['body'], 'The cached page is the earlier one again.');

        $again = $this->api('POST', 'pages/' . self::KURS . '/revert', ['id' => $id]);
        self::assertSame([409, 'alreadyReverted'], [$again['status'], self::body($again)['code']], $again['body']);
    }

    public function testRueckgaengigAfterAColleagueEditedAFieldShowsAConflictAndOverwritesNothing(): void
    {
        $id = $this->publishAsAnna(['title' => 'Brotbackkurs am Hafen', 'raum' => 'Hafenspeicher']);
        $this->publishAsColleague(['title' => ['Brotbackkurs am Hafen', 'Brotbackkurs (ausgebucht)']]);

        $revert = $this->api('POST', 'pages/' . self::KURS . '/revert', ['id' => $id]);

        self::assertSame([409, 'conflicted'], [$revert['status'], self::body($revert)['code']], $revert['body']);
        $view = self::body($revert)['revert'];
        self::assertIsArray($view);
        self::assertSame($id, $view['reverts']);
        self::assertSame([['field' => 'title', 'now' => 'Brotbackkurs (ausgebucht)']], $view['conflicts']);
        self::assertSame(['Brotbackkurs (ausgebucht)', 'Hafenspeicher'], [$this->live('title'), $this->live('raum')], 'Nothing is overwritten, not even the Field without a conflict.');
        self::assertNull($this->logEntry(3));

        $page = self::body($this->api('GET', 'pages/' . self::KURS));
        self::assertSame($view, $page['revert'], 'The conflicted revert stays the editor\'s, across a reload.');
        self::assertNull($page['changeSet'], 'It is not the editing Change set.');

        $unresolved = $this->api('POST', 'pages/' . self::KURS . '/revert', ['id' => $id, 'resolutions' => []]);
        self::assertSame([409, 'conflicted'], [$unresolved['status'], self::body($unresolved)['code']], 'Every conflicting Field needs a decision first.');
        self::assertNull($this->logEntry(3));
    }

    public function testWhatColleaguesChangedElsewhereInTheSameTextStaysWhenAnEarlierChangeIsUndone(): void
    {
        $doc = static fn (string ...$paragraphs): array => ['type' => 'doc', 'content' => array_map(static fn (string $text): array => ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]], $paragraphs)];
        $this->publishAsAnna(['teaser' => $doc('Eins', 'Zwei', 'Drei')]);
        $mistake = $this->publishAsAnna(['teaser' => $doc('Eins', 'Zwei FALSCH', 'Drei')]);
        $this->publishAsColleague(['teaser' => [$doc('Eins', 'Zwei FALSCH', 'Drei'), $doc('Null', 'Eins ganz neu', 'Zwei FALSCH', 'Drei')]], 'cs_01JFQC011EGE00000000000001');
        $later = $this->publishAsAnna(['teaser' => $doc('Null', 'Eins ganz neu', 'Zwei FALSCH', 'Drei und mehr')]);

        self::assertSame(200, $this->api('POST', 'pages/' . self::KURS . '/revert', ['id' => $mistake])['status']);

        self::assertEquals($doc('Null', 'Eins ganz neu', 'Zwei', 'Drei und mehr'), $this->live('teaser'));

        $this->publishAsAnna(['teaser' => $doc('Null', 'Eins ganz neu', 'Zwei', 'Drei und noch mehr')]);
        $answer = $this->api('POST', 'pages/' . self::KURS . '/revert', ['id' => $later]);
        self::assertSame([409, 'conflicted'], [$answer['status'], self::body($answer)['code']], 'The same paragraph is for the person to decide.');
        self::assertEquals($doc('Null', 'Eins ganz neu', 'Zwei', 'Drei und noch mehr'), $this->live('teaser'));
    }

    public function testKeepingMineRevertsTheConflictingFieldToo(): void
    {
        $id = $this->publishAsAnna(['title' => 'Brotbackkurs am Hafen', 'raum' => 'Hafenspeicher']);
        $this->publishAsColleague(['title' => ['Brotbackkurs am Hafen', 'Brotbackkurs (ausgebucht)']]);
        self::assertSame(409, $this->api('POST', 'pages/' . self::KURS . '/revert', ['id' => $id])['status']);

        $resolved = $this->api('POST', 'pages/' . self::KURS . '/revert', ['id' => $id, 'resolutions' => [['field' => 'title', 'keep' => 'mine', 'now' => 'Brotbackkurs (ausgebucht)']]]);

        self::assertSame(200, $resolved['status'], $resolved['body']);
        self::assertSame(['Brotbackkurs', 'Backstube'], [$this->live('title'), $this->live('raum')]);
        $entry = $this->logEntry(3);
        self::assertIsArray($entry);
        self::assertSame($id, $entry['reverts']);
        self::assertSame(['page' => self::KURS, 'field' => 'title', 'before' => 'Brotbackkurs (ausgebucht)', 'after' => 'Brotbackkurs'], self::array($entry['changes'])[0], 'Keeping mine rebases before onto the live value.');
        self::assertSame([], $this->pendingFiles());
    }

    /** @return iterable<string, array{'mine'|'theirs', string}> what the editor keeps, and the title a colleague publishes meanwhile */
    public static function decisionsOvertaken(): iterable
    {
        foreach (['mine', 'theirs'] as $keep) {
            yield "keep $keep, then a third title" => [$keep, 'Brotbackkurs (verschoben)'];
            yield "keep $keep, then the published title again" => [$keep, 'Brotbackkurs am Hafen'];
        }
    }

    /** @param 'mine'|'theirs' $keep */
    #[DataProvider('decisionsOvertaken')]
    public function testADecisionAboutAConflictNeverOverwritesALaterEditTheEditorDidNotSee(string $keep, string $later): void
    {
        $id = $this->publishAsAnna(['title' => 'Brotbackkurs am Hafen']);
        $this->publishAsColleague(['title' => ['Brotbackkurs am Hafen', 'Brotbackkurs (ausgebucht)']]);
        self::assertSame(409, $this->api('POST', 'pages/' . self::KURS . '/revert', ['id' => $id])['status']);
        $this->publishAsColleague(['title' => ['Brotbackkurs (ausgebucht)', $later]], 'cs_01JFQC011EGE00000000000001');
        $decide = fn (string $now) => $this->api('POST', 'pages/' . self::KURS . '/revert', ['id' => $id, 'resolutions' => [['field' => 'title', 'keep' => $keep, 'now' => $now]]]);

        $decided = $decide('Brotbackkurs (ausgebucht)');

        self::assertSame([409, 'conflicted'], [$decided['status'], self::body($decided)['code']], $decided['body']);
        self::assertSame($later, $this->live('title'));
        self::assertNull($this->logEntry(4));
        $shown = self::array(self::body($decided)['revert'])['conflicts'];
        self::assertSame($later === 'Brotbackkurs am Hafen' ? [] : [['field' => 'title', 'now' => $later]], $shown, 'The answer shows what is live now.');
        if ($shown !== []) {
            self::assertSame(200, $decide($later)['status']);
            self::assertSame($keep === 'mine' ? 'Brotbackkurs' : $later, $this->live('title'));
        }
    }

    public function testKeepingTheirsRevertsOnlyTheOtherFields(): void
    {
        $id = $this->publishAsAnna(['title' => 'Brotbackkurs am Hafen', 'raum' => 'Hafenspeicher']);
        $this->publishAsColleague(['title' => ['Brotbackkurs am Hafen', 'Brotbackkurs (ausgebucht)']]);
        self::assertSame(409, $this->api('POST', 'pages/' . self::KURS . '/revert', ['id' => $id])['status']);

        $resolved = $this->api('POST', 'pages/' . self::KURS . '/revert', ['id' => $id, 'resolutions' => [['field' => 'title', 'keep' => 'theirs', 'now' => 'Brotbackkurs (ausgebucht)']]]);

        self::assertSame(200, $resolved['status'], $resolved['body']);
        self::assertSame(['Brotbackkurs (ausgebucht)', 'Backstube'], [$this->live('title'), $this->live('raum')]);
    }

    public function testAConflictedRevertCanBeCancelled(): void
    {
        $id = $this->publishAsAnna(['title' => 'Brotbackkurs am Hafen']);
        $this->publishAsColleague(['title' => ['Brotbackkurs am Hafen', 'Brotbackkurs (ausgebucht)']]);
        self::assertSame(409, $this->api('POST', 'pages/' . self::KURS . '/revert', ['id' => $id])['status']);

        $cancelled = $this->api('POST', 'pages/' . self::KURS . '/revert/cancel', ['id' => $id]);

        self::assertSame(200, $cancelled['status'], $cancelled['body']);
        self::assertSame([], $this->pendingFiles());
        self::assertNull(self::body($this->api('GET', 'pages/' . self::KURS))['revert']);
        self::assertSame('Brotbackkurs (ausgebucht)', $this->live('title'));
    }

    public function testOnlyAPublishedChangeSetOnThisPageIsReverted(): void
    {
        $unknown = $this->api('POST', 'pages/' . self::KURS . '/revert', ['id' => 'cs_01JFQC0000000000000000000Z']);
        self::assertSame([404, 'unknown'], [$unknown['status'], self::body($unknown)['code']], $unknown['body']);

        $id = $this->publishAsAnna(['title' => 'Brotbackkurs am Hafen']);
        $elsewhere = $this->api('POST', 'pages/pg_01JFQ9K0NTAKT0000000000000/revert', ['id' => $id]);
        self::assertSame([422, 'cannot'], [$elsewhere['status'], self::body($elsewhere)['code']], $elsewhere['body']);
        self::assertSame('Brotbackkurs am Hafen', $this->live('title'));
    }

    public function testTheEditingSetListsTheFieldsThatMovedUnderItAndOnlyThose(): void
    {
        self::assertSame(200, $this->autosave(0, ['title' => 'Brotbackkurs am Hafen'])['status']);
        $this->publishAsColleague(['raum' => ['Backstube', 'Keller']], 'cs_01JFQC011EGE00000000000001');

        $unmoved = self::body($this->api('GET', 'pages/' . self::KURS . '/change-set'))['changeSet'];
        self::assertIsArray($unmoved);
        self::assertSame([[], 1, 0], [$unmoved['moved'], $unmoved['head'], $unmoved['baseSeq']], 'The head moved, but not under the draft\'s Fields.');

        $this->publishAsColleague(['title' => ['Brotbackkurs', 'Brotbackkurs (ausgebucht)']]);
        $moved = self::body($this->api('GET', 'pages/' . self::KURS . '/change-set'))['changeSet'];
        self::assertIsArray($moved);
        self::assertSame([['field' => 'title', 'now' => 'Brotbackkurs (ausgebucht)']], $moved['moved']);
    }

    public function testKeepingMineRebasesTheEditingSetSoItPublishes(): void
    {
        self::assertSame(200, $this->autosave(0, ['title' => 'Brotbackkurs am Hafen', 'raum' => 'Hafenspeicher'])['status']);
        $this->publishAsColleague(['title' => ['Brotbackkurs', 'Brotbackkurs (ausgebucht)']]);

        $stale = $this->api('POST', 'pages/' . self::KURS . '/change-set/resolve', ['rev' => 0, 'resolutions' => [['field' => 'title', 'keep' => 'mine', 'now' => 'Brotbackkurs (ausgebucht)']]]);
        self::assertSame([409, 'stale'], [$stale['status'], self::body($stale)['code']]);

        $resolved = $this->api('POST', 'pages/' . self::KURS . '/change-set/resolve', ['rev' => 1, 'resolutions' => [['field' => 'title', 'keep' => 'mine', 'now' => 'Brotbackkurs (ausgebucht)']]]);

        self::assertSame(200, $resolved['status'], $resolved['body']);
        $set = self::body($resolved)['changeSet'];
        self::assertIsArray($set);
        self::assertSame([2, []], [$set['rev'], $set['moved']]);
        self::assertSame(['field' => 'title', 'before' => 'Brotbackkurs (ausgebucht)', 'after' => 'Brotbackkurs am Hafen'], self::array($set['changes'])[0]);
        self::assertSame(200, $this->api('POST', 'pages/' . self::KURS . '/change-set/publish', ['rev' => 2])['status']);
        self::assertSame(['Brotbackkurs am Hafen', 'Hafenspeicher'], [$this->live('title'), $this->live('raum')]);
    }

    public function testADecisionAboutADraftIsAskedAgainWhenTheFieldMovedOnceMore(): void
    {
        self::assertSame(200, $this->autosave(0, ['title' => 'Brotbackkurs am Hafen'])['status']);
        $this->publishAsColleague(['title' => ['Brotbackkurs', 'Brotbackkurs (ausgebucht)']]);
        $this->publishAsColleague(['title' => ['Brotbackkurs (ausgebucht)', 'Brotbackkurs (verschoben)']], 'cs_01JFQC011EGE00000000000001');

        $decided = $this->api('POST', 'pages/' . self::KURS . '/change-set/resolve', ['rev' => 1, 'resolutions' => [['field' => 'title', 'keep' => 'mine', 'now' => 'Brotbackkurs (ausgebucht)']]]);

        self::assertSame([409, 'conflicted'], [$decided['status'], self::body($decided)['code']], $decided['body']);
        $set = self::array(self::body($decided)['changeSet']);
        self::assertSame([1, [['field' => 'title', 'now' => 'Brotbackkurs (verschoben)']]], [$set['rev'], $set['moved']], 'Nothing is resolved.');
        self::assertSame(['field' => 'title', 'before' => 'Brotbackkurs', 'after' => 'Brotbackkurs am Hafen'], self::array($set['changes'])[0]);
    }

    /** A number goes out as 10.0 and comes back from the browser as 10. */
    public function testADecisionAboutAWholeDecimalCountsAsTheBrowserSendsIt(): void
    {
        self::assertSame(200, $this->autosave(0, ['preis' => 50.5])['status']);
        file_put_contents("$this->site/" . self::KURS_FILE, str_replace('"preis": 49.5', '"preis": 40.0', $this->read(self::KURS_FILE)));

        $decided = $this->api('POST', 'pages/' . self::KURS . '/change-set/resolve', ['rev' => 1, 'resolutions' => [['field' => 'preis', 'keep' => 'mine', 'now' => 40]]]);

        self::assertSame(200, $decided['status'], $decided['body']);
    }

    public function testKeepingTheirsDropsTheFieldFromTheEditingSet(): void
    {
        self::assertSame(200, $this->autosave(0, ['title' => 'Brotbackkurs am Hafen', 'raum' => 'Hafenspeicher'])['status']);
        $this->publishAsColleague(['title' => ['Brotbackkurs', 'Brotbackkurs (ausgebucht)']]);
        self::assertSame([409, 'conflicted'], (function (): array {
            $publish = $this->api('POST', 'pages/' . self::KURS . '/change-set/publish', ['rev' => 1]);

            return [$publish['status'], self::body($publish)['code']];
        })());

        $resolved = $this->api('POST', 'pages/' . self::KURS . '/change-set/resolve', ['rev' => 1, 'resolutions' => [['field' => 'title', 'keep' => 'theirs', 'now' => 'Brotbackkurs (ausgebucht)']]]);

        self::assertSame(200, $resolved['status'], $resolved['body']);
        $set = self::body($resolved)['changeSet'];
        self::assertIsArray($set);
        self::assertSame(['editing', [['field' => 'raum', 'before' => 'Backstube', 'after' => 'Hafenspeicher']]], [$set['status'], $set['changes']]);
    }

    public function testAnUnreadablePendingFileOfAnotherEditorDoesNotBreakThePage(): void
    {
        file_put_contents("$this->site/content/.changes/pending/cs_01JFQC0BR0KEN000000000000Z.json", '{"id": "cs_01JFQC0BR0KEN000000000000Z", "status": ');

        $page = $this->api('GET', 'pages/' . self::KURS);
        $saved = $this->autosave(0, ['title' => 'Brotbackkurs am Hafen']);

        self::assertSame(200, $page['status'], $page['body']);
        self::assertSame(200, $saved['status'], $saved['body']);
        self::assertSame(200, $this->api('GET', 'pages')['status']);
    }

    public function testAnExitSaveSentWhileAnAutosaveIsInFlightKeepsTheLastEditWhicheverArrivesFirst(): void
    {
        self::assertSame(200, $this->autosave(0, ['title' => 'Brotbackkurs am'])['status']);

        // The exit save arrives first, the autosave in flight second.
        $exit = $this->autosave(1, ['title' => 'Brotbackkurs am Hafen', 'raum' => 'Hafenspeicher'], inFlight: ['title' => 'Brotbackkurs am Ha']);
        $late = $this->autosave(1, ['title' => 'Brotbackkurs am Ha']);
        self::assertSame(200, $exit['status'], $exit['body']);
        self::assertSame(409, $late['status'], 'The autosave that arrives second is stale.');
        $set = self::body($this->api('GET', 'pages/' . self::KURS . '/change-set'))['changeSet'];
        self::assertIsArray($set);
        self::assertSame(['Brotbackkurs am Hafen', 'Hafenspeicher'], array_column(self::array($set['changes']), 'after'));

        // The autosave in flight arrives first, the exit save second.
        self::assertSame(200, $this->autosave(2, ['title' => 'Brotbackkurs am Deich'])['status']);
        $exit = $this->autosave(2, ['title' => 'Brotbackkurs am Deich', 'raum' => 'Deichhaus'], inFlight: ['title' => 'Brotbackkurs am Deich']);
        self::assertSame(200, $exit['status'], $exit['body']);
        $set = self::body($exit)['changeSet'];
        self::assertIsArray($set);
        self::assertSame([4, ['Brotbackkurs am Deich', 'Deichhaus']], [$set['rev'], array_column(self::array($set['changes']), 'after')]);

        // An autosave in flight that empties the set, then the exit save.
        self::assertSame(200, $this->autosave(4, [])['status']);
        $exit = $this->autosave(4, ['plaetze' => 10], inFlight: []);
        self::assertSame(200, $exit['status'], $exit['body']);

        // Another tab's save in between is still refused.
        $other = $this->autosave(7, ['plaetze' => 9], inFlight: ['title' => 'Brotbackkurs am Ha']);
        self::assertSame([409, 'stale'], [$other['status'], self::body($other)['code']]);
    }

    public function testRueckgaengigBringsADeletedPageBack(): void
    {
        $before = $this->read('content/kontakt/page.json');
        $deleting = $this->api('PUT', 'pages/' . self::KONTAKT . '/change-set', ['rev' => 0, 'changes' => [['field' => '$page', 'after' => null], ['field' => '$path', 'after' => null]]]);
        self::assertSame(200, $deleting['status'], $deleting['body']);
        $published = $this->api('POST', 'pages/' . self::KONTAKT . '/change-set/publish', ['rev' => 1]);
        self::assertSame(200, $published['status'], $published['body']);
        self::assertSame(410, $this->get('/kontakt/')['status']);

        $revert = $this->api('POST', 'pages/' . self::KONTAKT . '/revert', ['id' => self::body($published)['id']]);

        self::assertSame(200, $revert['status'], $revert['body']);
        self::assertSame($before, $this->read('content/kontakt/page.json'), 'The Page comes back byte for byte.');
        self::assertSame(200, $this->get('/kontakt/')['status']);
        self::assertSame(200, $this->api('GET', 'pages/' . self::KONTAKT)['status']);
    }

    public function testAMoveUnderADraftThatMovesThePageTooIsResolvedLikeAnyField(): void
    {
        self::assertSame(200, $this->autosave(0, ['$path' => 'kontakt/brotbackkurs', 'title' => 'Brotbackkurs am Hafen'])['status']);
        $this->publishAsColleague(['$path' => ['termine/brotbackkurs', 'termine/backkurs']]);

        $moved = self::body($this->api('GET', 'pages/' . self::KURS . '/change-set'))['changeSet'];
        self::assertIsArray($moved);
        self::assertSame([['field' => '$path', 'now' => 'termine/backkurs']], $moved['moved'], 'Only the move moved; the title is as it was.');

        $resolved = $this->api('POST', 'pages/' . self::KURS . '/change-set/resolve', ['rev' => 1, 'resolutions' => [['field' => '$path', 'keep' => 'mine', 'now' => 'termine/backkurs']]]);
        self::assertSame(200, $resolved['status'], $resolved['body']);
        $published = $this->api('POST', 'pages/' . self::KURS . '/change-set/publish', ['rev' => 2]);

        self::assertSame(200, $published['status'], $published['body']);
        self::assertFileExists("$this->site/content/kontakt/brotbackkurs/page.json");
        self::assertFileDoesNotExist("$this->site/content/termine/backkurs/page.json");
    }

    public function testRefusalsNameAStableCode(): void
    {
        $invalid = $this->autosave(0, ['title' => str_repeat('x', 71)]);
        self::assertSame([422, 'invalid'], [$invalid['status'], self::body($invalid)['code']], $invalid['body']);
        self::assertSame(['invalidValue'], array_column(self::array(self::body($invalid)['problems']), 'code'));
        self::assertIsString(self::array(self::array(self::body($invalid)['problems'])[0])['message'], 'The English message stays.');

        $stale = $this->api('PUT', 'pages/' . self::KURS . '/change-set', ['changeSet' => 'cs_01JFQC0000000000000000000Z', 'rev' => 3, 'changes' => [['field' => 'title', 'after' => 'Brotbackkurs am Hafen']]]);
        self::assertSame([409, 'stale'], [$stale['status'], self::body($stale)['code']]);

        // Every problem has a code: those the server words in German for page operations, and the others in English.
        $refusals = [
            [['$path' => 'media'], 'reservedPath', 'Diese Adresse braucht Leporello selbst. Wähl bitte eine andere.'],
            [['$page' => ['id' => self::KURS]], 'notAField', 'is set to null to delete the Page; a new Page is created with POST pages'],
            [['$farbe' => 'rot'], 'notAField', 'is not a Field path'],
            [['farbe' => 'rot'], 'unknownField', null],
        ];
        foreach ($refusals as [$after, $code, $message]) {
            $refused = $this->autosave(0, $after);
            $problem = self::array(self::array(self::body($refused)['problems'])[0]);
            self::assertSame([422, $code], [$refused['status'], $problem['code']], $refused['body']);
            if ($message !== null) {
                self::assertSame($message, $problem['message']);
            }
        }
    }

    private static function string(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }

    /** @return array<mixed> */
    private static function array(mixed $value): array
    {
        self::assertIsArray($value);

        return $value;
    }
}
