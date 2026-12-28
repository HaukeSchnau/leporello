<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Seam 1: `leporello prune` and `leporello redact`, the two ways history leaves a Site. Pruning drops
 * whole log buckets from the oldest end and the media bytes only they name; redact rewrites the old
 * values of one Field for an erasure request. Afterwards the log must still replay and `check` must
 * find no drift.
 */
final class RetentionTest extends TestCase
{
    use FixtureSite;
    use LogHistory;
    use TestImages;

    private const string MEDIA = __DIR__ . '/fixtures/media';
    private const string KURS = 'pg_01JFQ9BR0T0000000000000000';
    private const string NEW = 'pg_01JFQ9NEW00000000000000000';
    private const string BACKSTUBE = 'pg_01JFQ9ABSCHN1TTE0000000000';
    private const string HERO = 'se_01JFQA0HER0000000000000000';
    private const string HOURS = 'se_01JFQA0ZTS0000000000000000';
    private const string TEXT = 'se_01JFQA0TXT0000000000000000';

    /** Who answers for the end of a planned change stands in the entry of that change, and nowhere else. */
    public function testAnEndStillToComeKeepsTheEntryOfThePlanItEnds(): void
    {
        $this->plantHistory(1998);
        @mkdir("$this->site/content/.changes/pending", 0777, true);
        $end = "$this->site/content/.changes/pending/rv_01JFP0" . sprintf('%020d', 5) . '.json';
        file_put_contents($end, json_encode(['id' => basename($end, '.json'), 'status' => 'approved', 'format' => 2, 'author' => 'schedule', 'publishAt' => '2099-01-01T00:00:00Z', 'reverts' => 'cs_01JFP0' . sprintf('%020d', 5), 'changes' => [['page' => self::KONTAKT_PAGE, 'field' => 'title', 'before' => 'Kontakt', 'after' => 'Anfahrt']]], JSON_THROW_ON_ERROR));
        $prune = fn (): mixed => self::decode($this->leporello(['prune', '1998'])[1])['pruned'];

        self::assertSame([], $prune());
        unlink($end);
        self::assertSame(['0000'], $prune());
    }

    public function testPruningDropsWholeBucketsFromTheOldestEndAndTheLogStillReplays(): void
    {
        $this->plantHistory(1996);
        $id = $this->importMedia(self::MEDIA . '/foto.jpg');                       // seq 1997
        $first = $this->currentVersion($id);
        $this->replaceMedia($id, self::MEDIA . '/foto-neu.jpg');                   // seq 1998
        $second = $this->currentVersion($id);
        $this->publishChanges('cs_01JFQ8000000000000000000A1', [                     // seq 1999
            ['page' => self::KURS, 'field' => 'untertitel', 'before' => "Sauerteig von Grund auf\nmit Anna aus der Backstube", 'after' => 'Sauerteig von Grund auf'],
        ]);
        $beforeOldestKept = $this->siteTree();
        $this->replaceMedia($id, $this->writePhoto(40, 30));                        // seq 2000
        $third = $this->currentVersion($id);
        $this->publishChanges('cs_01JFQ8000000000000000000A2', [                     // seq 2001
            ['page' => self::KONTAKT_PAGE, 'field' => 'title', 'before' => 'Kontakt', 'after' => 'Anfahrt'],
        ]);

        $firstFiles = $this->versionFiles($id, $first);

        [$exitCode, $stdout] = $this->leporello(['prune', '2001']);

        self::assertSame(0, $exitCode, $stdout);
        $answer = self::decode($stdout);
        self::assertSame(['0000', '0001'], $answer['pruned']);
        self::assertSame(2000, $answer['oldest']);
        self::assertSame(2001, $answer['head']);
        self::assertSame(['0002'], array_map('basename', glob("$this->site/content/.changes/log/*") ?: []), 'only the head bucket is left');
        self::assertSame([2000, 2001], $this->assertContiguousLog());

        // The first version's bytes were named only by pruned entries. The second is the `before` of a
        // kept entry, which backward replay needs, and the third is current.
        self::assertSame($firstFiles, $answer['purged']);
        self::assertSame([], glob("$this->site/media/$id/" . pathinfo($first, PATHINFO_FILENAME) . '*'), 'The mark of an old version goes with its bytes.');
        foreach ($firstFiles as $file) {
            self::assertFileDoesNotExist("$this->site/$file");
        }
        foreach ([...$this->versionFiles($id, $second), ...$this->versionFiles($id, $third)] as $file) {
            self::assertFileExists("$this->site/$file");
        }

        [, $check] = $this->leporello(['check']);
        self::assertSame([], self::decode($check)['drift'], $check);
        $this->assertKeptLogReplays($beforeOldestKept);
    }

    public function testPruningKeepsTheBytesOfAVersionThatAPendingSetRestores(): void
    {
        $this->plantHistory(1996);
        $id = $this->importMedia(self::MEDIA . '/foto.jpg');                       // seq 1997
        $first = $this->currentVersion($id);
        $record = self::decode($this->read("media/$id/media.json"))['file'];
        $this->replaceMedia($id, self::MEDIA . '/foto-neu.jpg');                   // seq 1998
        $now = self::decode($this->read("media/$id/media.json"))['file'];
        $this->publishChanges('cs_01JFQ8000000000000000000A1', [                     // seq 1999
            ['page' => self::KURS, 'field' => 'untertitel', 'before' => "Sauerteig von Grund auf\nmit Anna aus der Backstube", 'after' => 'Sauerteig von Grund auf'],
        ]);
        $this->publishChanges('cs_01JFQ8000000000000000000A2', [                     // seq 2000
            ['page' => self::KONTAKT_PAGE, 'field' => 'title', 'before' => 'Kontakt', 'after' => 'Anfahrt'],
        ]);
        // An editor's draft in the panel brings the first version back. Only pruned entries name it.
        $restore = 'cs_01JFQ8000000000000000000A3';
        file_put_contents("$this->site/content/.changes/pending/$restore.json", json_encode(
            ['id' => $restore, 'status' => 'editing', 'format' => 2, 'author' => 'user:us_01JFQ9ANNA000000000000000', 'createdAt' => '2026-12-20T10:00:00Z', 'rev' => 1, 'baseSeq' => 2000,
                'changes' => [['page' => $id, 'field' => '$file', 'before' => $now, 'after' => $record]]],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        ));
        $firstFiles = $this->versionFiles($id, $first);

        [$exitCode, $stdout] = $this->leporello(['prune', '2000']);

        self::assertSame(0, $exitCode, $stdout);
        self::assertSame(['0000', '0001'], self::decode($stdout)['pruned']);
        self::assertSame([], self::decode($stdout)['purged'], 'the draft still names the first version');
        foreach ($firstFiles as $file) {
            self::assertFileExists("$this->site/$file");
        }
        [$exitCode, $stdout] = $this->leporello(['publish', $restore]);
        self::assertSame(0, $exitCode, $stdout);
        self::assertSame($first, $this->currentVersion($id));
    }

    public function testPruningNeverDeletesTheHeadBucketNorABucketWithAnEntryAfterTheSeq(): void
    {
        $this->plantHistory(1998);

        $none = self::decode($this->leporello(['prune', '998'])[1]);
        self::assertSame([], $none['pruned'], 'seq 999 is after 998, so bucket 0000 is not whole');
        self::assertSame(1, $none['oldest']);

        $answer = self::decode($this->leporello(['prune', '1998'])[1]);
        self::assertSame(['0000'], $answer['pruned'], 'bucket 0001 holds the head');
        self::assertSame([1000, 1998], [$answer['oldest'], $answer['head']]);
        self::assertSame(range(1000, 1998), $this->assertContiguousLog());

        $again = self::decode($this->leporello(['prune', '1998'])[1]);
        self::assertSame([], $again['pruned'], 'pruning twice changes nothing');

        // The next Publish still finds the head in the newest bucket.
        $this->publishChanges('cs_01JFQ8000000000000000000A3', [
            ['page' => self::KONTAKT_PAGE, 'field' => 'title', 'before' => 'Kontakt', 'after' => 'Anfahrt'],
        ]);
        self::assertSame(range(1000, 1999), $this->assertContiguousLog());
    }

    public function testPruneTakesASeq(): void
    {
        [$exitCode, , $stderr] = $this->leporello(['prune', 'alles']);

        self::assertSame(2, $exitCode);
        self::assertStringContainsString('prune <seq>', $stderr);
    }

    public function testRedactRewritesEveryOldValueOfAFieldAndRecordsThatItRan(): void
    {
        $beforeHistory = $this->siteTree();
        $this->publishHistoryNamingAnna();
        $live = $this->siteTree();
        $uses = self::decode($this->leporello(['media:uses'])[1]);

        [$exitCode, $stdout] = $this->leporello(['redact', self::NEW, 'untertitel', 'Löschantrag vom 1. Dezember']);

        self::assertSame(0, $exitCode, $stdout);
        $answer = self::decode($stdout);
        // seq 1 creates the Page with the name in it, seq 2 shortens it and translates it, seq 3
        // replaces it. seq 4 changes another Page.
        self::assertSame(['result' => 'redacted', 'seq' => 5, 'seqs' => [1, 2, 3], 'purged' => [], 'deleted' => [], 'warnings' => []], array_diff_key($answer, ['id' => true, 'left' => true]));
        self::assertIsArray($answer['left']);
        self::assertSame(
            ['the backup repository', 'copies of the Site made by leporello pull, restore or git', 'the host\'s own backups and logs, search engines and browser caches'],
            array_column($answer['left'], 'where'),
            'what it cannot reach, whatever the Site is like',
        );
        self::assertSame($live, $this->siteTree(), 'redact leaves live Content alone');
        self::assertSame([1, 2, 3, 4, 5], $this->assertContiguousLog());

        $entries = $this->logEntries();
        foreach ($entries as $seq => $entry) {
            $json = (string) json_encode($entry, JSON_UNESCAPED_UNICODE);
            self::assertStringNotContainsString('Anna', $json, "seq $seq still names her");
            self::assertStringNotContainsString(self::source('Mit Anna M.'), $json, "seq $seq still holds a hash of an old value");
        }
        $created = self::change($entries[1], 1)->after;
        self::assertInstanceOf(\stdClass::class, $created);
        self::assertEquals((object) ['title' => 'Brotkurs am Abend', 'untertitel' => null], (object) array_intersect_key((array) $created->fields, ['title' => 1, 'untertitel' => 1]), 'the value inside the created Page is gone');
        self::assertSame([], $entries[2]->changes, 'both changes of seq 2 now change nothing, so they go');
        self::assertSame([null, 'Mit unserer Bäckerin'], [self::change($entries[3], 0)->before, self::change($entries[3], 0)->after]);
        self::assertSame('title', self::change($entries[4], 0)->field, 'another Field keeps its history');

        $record = $entries[5];
        self::assertSame([$answer['id'], 'system:cli', []], [$record->id, $record->author, $record->changes]);
        self::assertEquals((object) ['page' => self::NEW, 'field' => 'untertitel', 'reason' => 'Löschantrag vom 1. Dezember', 'seqs' => [1, 2, 3], 'purged' => []], $record->redaction);

        // The where-used index comes from live Content, which redact leaves alone: it only catches up to the record.
        self::assertSame(['seq' => 5, 'uses' => $uses['uses']], self::decode($this->leporello(['media:uses'])[1]));
        [, $check] = $this->leporello(['check']);
        self::assertSame([], self::decode($check)['drift'], $check);
        $this->assertKeptLogReplays($beforeHistory);
    }

    public function testRedactReachesAFieldInsideASectionsFieldThatWasSetWhole(): void
    {
        $titel = 'inhalt/' . self::HERO . '/titel';
        $old = $this->inhalt();
        $next = json_decode(str_replace(['"Brot vom Hafen"', '"geteilt"'], ['"Brot von Anna Müller"', '"schlicht"'], (string) json_encode($old, JSON_UNESCAPED_UNICODE)));
        $this->publishChanges('cs_01JFQ8000000000000000000W1', [['page' => self::BACKSTUBE, 'field' => 'inhalt', 'before' => $old, 'after' => $next]]);
        $this->publishChanges('cs_01JFQ8000000000000000000W2', [['page' => self::BACKSTUBE, 'field' => $titel, 'before' => 'Brot von Anna Müller', 'after' => 'Brot aus dem Ofen']]);
        $live = $this->siteTree();

        [$exitCode, $stdout] = $this->leporello(['redact', self::BACKSTUBE, $titel, 'Löschantrag']);

        self::assertSame([0, [1, 2]], [$exitCode, self::decode($stdout)['seqs'] ?? null], $stdout);
        $change = self::change($this->logEntries()[1], 0);
        foreach ([[$change->before, 'geteilt'], [$change->after, 'schlicht']] as [$stack, $variant]) {
            $redacted = json_decode(str_replace(['"Brot vom Hafen"', '"geteilt"'], ['null', "\"$variant\""], (string) json_encode($old, JSON_UNESCAPED_UNICODE)));
            self::assertEquals($redacted, $stack, 'Only the Field goes.');
        }
        self::assertSame($live, $this->siteTree());
        self::assertSame([], self::decode($this->leporello(['check'])[1])['drift']);
    }

    public function testRedactWaitsForAConflictedChangeSetThatFoundAnOldValueLive(): void
    {
        $this->publishHistoryNamingAnna();
        $id = 'cs_01JFQ8000000000000000000P2';
        $change = ['page' => self::NEW, 'field' => 'untertitel', 'before' => null, 'after' => 'Mit unserer Bäckerin'];
        $write = fn (string $now) => file_put_contents("$this->site/content/.changes/pending/$id.json", json_encode([
            'id' => $id, 'status' => 'conflicted', 'format' => 2, 'author' => 'user:anna',
            'conflicts' => [['page' => self::NEW, 'field' => 'untertitel', 'now' => $now]], 'changes' => [$change],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        $write('Mit Anna Müller');
        [$exitCode, $stdout] = $this->leporello(['redact', self::NEW, 'untertitel', 'Löschantrag']);
        self::assertSame(1, $exitCode, $stdout);
        self::assertStringContainsString("pending/$id.json", self::error($stdout));

        $write('Mit unserer Bäckerin');
        [$exitCode, $stdout] = $this->leporello(['redact', self::NEW, 'untertitel', 'Löschantrag']);
        self::assertSame(0, $exitCode, $stdout);
    }

    public function testRedactingTwiceFindsNothingLeftToRedact(): void
    {
        $this->publishHistoryNamingAnna();
        self::assertSame(0, $this->leporello(['redact', self::NEW, 'untertitel', 'Löschantrag'])[0]);
        $log = $this->logEntries();

        [$exitCode, $stdout] = $this->leporello(['redact', self::NEW, 'untertitel', 'Löschantrag']);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('no old value', self::error($stdout));
        self::assertEquals($log, $this->logEntries(), 'and records nothing');
    }

    public function testRedactWaitsForAPendingChangeSetThatHoldsAnOldValue(): void
    {
        $this->publishHistoryNamingAnna();
        $pending = "$this->site/content/.changes/pending/cs_01JFQ8000000000000000000P1.json";
        file_put_contents($pending, json_encode([
            'id' => 'cs_01JFQ8000000000000000000P1', 'status' => 'approved', 'format' => 2, 'author' => 'user:anna', 'publishAt' => '2030-01-01T00:00:00Z',
            'changes' => [['page' => self::NEW, 'field' => 'untertitel', 'before' => 'Mit unserer Bäckerin', 'after' => 'Mit Anna Müller']],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $log = $this->logEntries();

        [$exitCode, $stdout] = $this->leporello(['redact', self::NEW, 'untertitel', 'Löschantrag']);

        self::assertSame(1, $exitCode);
        self::assertStringContainsString('pending/cs_01JFQ8000000000000000000P1.json', self::error($stdout));
        self::assertEquals($log, $this->logEntries());
    }

    public function testRedactDeletesARejectedChangeSetThatHoldsAnOldValueAndTheNoteOnAnEntryThatDid(): void
    {
        $set = static fn (string $id, array $more): string => json_encode(['id' => $id, 'format' => 2, 'author' => 'mcp:tk_01JFQ9N0B0DY00000000000000'] + $more, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $change = static fn (string $before, string $after): array => ['page' => self::KONTAKT_PAGE, 'field' => 'title', 'before' => $before, 'after' => $after];
        $this->publishChanges('cs_01JFQ8000000000000000000N0', [$change('Kontakt', 'Anfahrt')]);
        $pending = "$this->site/content/.changes/pending";
        file_put_contents("$pending/cs_01JFQ8000000000000000000N1.json", $set('cs_01JFQ8000000000000000000N1', ['status' => 'approved', 'note' => 'Anna Müller ist die Ansprechpartnerin', 'changes' => [$change('Anfahrt', 'Anna Müller')]]));
        self::assertSame(0, $this->leporello(['publish', 'cs_01JFQ8000000000000000000N1'])[0]);
        $this->publishChanges('cs_01JFQ8000000000000000000N2', [$change('Anna Müller', 'Kontakt')]);
        file_put_contents("$pending/cs_01JFQ8000000000000000000N3.json", $set('cs_01JFQ8000000000000000000N3', ['status' => 'rejected', 'rejectedBy' => 'user:anna', 'rejectedAt' => '2026-12-20T10:00:00Z', 'changes' => [$change('Kontakt', 'Bei Anna Müller')]]));
        file_put_contents("$pending/cs_01JFQ8000000000000000000N4.json", $other = $set('cs_01JFQ8000000000000000000N4', ['status' => 'rejected', 'rejectedBy' => 'user:anna', 'rejectedAt' => '2026-12-20T10:00:00Z', 'changes' => [['page' => self::KURS, 'field' => 'raum', 'before' => 'Backstube', 'after' => 'Laden']]]));

        [$exitCode, $stdout] = $this->leporello(['redact', self::KONTAKT_PAGE, 'title', 'Löschantrag']);

        self::assertSame(0, $exitCode, $stdout);
        self::assertSame(['content/.changes/pending/cs_01JFQ8000000000000000000N3.json'], self::decode($stdout)['deleted']);
        self::assertSame(["$pending/cs_01JFQ8000000000000000000N4.json"], glob("$pending/*") ?: []);
        self::assertSame($other, $this->read('content/.changes/pending/cs_01JFQ8000000000000000000N4.json'), 'a rejected set about another Field stays');
        self::assertObjectNotHasProperty('note', $this->logEntries()[2]);
        self::assertStringNotContainsString('Anna Müller', (string) json_encode($this->logEntries(), JSON_UNESCAPED_UNICODE));
    }

    public function testRedactFollowsAFieldBackThroughAFormatStepThatRenamedIt(): void
    {
        $this->releaseWithoutSteps();
        $hero = 'inhalt/' . self::HERO;
        $publish = fn (string $id, string $field, string $before, string $after) => $this->publishChanges($id, [['page' => self::BACKSTUBE, 'field' => $field, 'before' => $before, 'after' => $after]]);
        $publish('cs_01JFQ8000000000000000000G1', "$hero/titel", 'Brot vom Hafen', 'Brot von Anna Müller');
        $publish('cs_01JFQ8000000000000000000G2', "$hero/titel", 'Brot von Anna Müller', 'Brot von Anna M.');
        $publish('cs_01JFQ8000000000000000000G3', 'inhalt/' . self::HOURS . '/titel', 'Öffnungszeiten', 'Zeiten');
        $step = ['LEPORELLO_TEST_MIGRATIONS' => __DIR__ . '/fixtures/migrations/rename'];
        self::assertSame(0, $this->leporello(['migrate'], $step)[0]);                       // seq 4
        file_put_contents("$this->site/site/schema.php", preg_replace("/Text::make\\('titel', 'Überschrift'\\)->required\\(\\)/", "Text::make('ueberschrift', 'Überschrift')->required()", $this->read('site/schema.php'), 1));
        file_put_contents("$this->site/content/.changes/pending/cs_01JFQ8000000000000000000G5.json", json_encode([
            'id' => 'cs_01JFQ8000000000000000000G5', 'status' => 'approved', 'format' => 2, 'author' => 'user:anna',
            'changes' => [['page' => self::BACKSTUBE, 'field' => "$hero/ueberschrift", 'before' => 'Brot von Anna M.', 'after' => 'Brot vom Hafen']],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        [$exitCode, $stdout] = $this->leporello(['publish', 'cs_01JFQ8000000000000000000G5'], $step);
        self::assertSame(0, $exitCode, $stdout);
        $log = $this->logEntries();

        [$exitCode, $stdout] = $this->leporello(['redact', self::BACKSTUBE, "$hero/ueberschrift", 'Löschantrag'], $step);

        self::assertSame(0, $exitCode, $stdout);
        $answer = self::decode($stdout);
        self::assertSame([[1, 2, 4, 5], []], [$answer['seqs'], $answer['warnings']]);
        $entries = $this->logEntries();
        self::assertStringNotContainsString('Anna M', (string) json_encode($entries, JSON_UNESCAPED_UNICODE));
        self::assertSame('Brot vom Hafen', self::change($entries[1], 0)->before, 'the live value stays under its old name too');
        self::assertEquals($log[3], $entries[3], 'another Section\'s titel keeps its history');
        self::assertSame([], self::decode($this->leporello(['check'], $step)[1])['drift']);
    }

    public function testRedactNamesTheFormatStepItCouldNotSeeThrough(): void
    {
        $this->releaseWithoutSteps();
        $this->publishChanges('cs_01JFQ8000000000000000000H1', [['page' => self::KONTAKT_PAGE, 'field' => 'title', 'before' => 'Kontakt', 'after' => 'Anna Müller']]);
        self::assertSame(0, $this->leporello(['migrate'], ['LEPORELLO_TEST_MIGRATIONS' => __DIR__ . '/fixtures/migrations/title'])[0]);

        // This release ships no such step any more, so nothing says that `name` was called `title`.
        [$exitCode, $stdout] = $this->leporello(['redact', self::KONTAKT_PAGE, 'name', 'Löschantrag']);

        self::assertSame(1, $exitCode, $stdout);
        self::assertStringContainsString('no old value', self::error($stdout));
        self::assertStringContainsString('0002-title-name from format 1 to 2: the log entries up to seq 1 may hold an old value under another name', self::error($stdout));
    }

    public function testRedactSaysThatALiveTranslationOfTheErasedTextStays(): void
    {
        $this->publishChanges('cs_01JFQ8000000000000000000T1', [
            ['page' => self::KONTAKT_PAGE, 'field' => 'title', 'before' => 'Kontakt', 'after' => 'Fragen an Anna Müller'],
            ['page' => self::KONTAKT_PAGE, 'field' => 'title', 'lang' => 'en', 'before' => null, 'after' => ['value' => 'Ask Anna Müller', 'source' => self::source('Fragen an Anna Müller')]],
        ]);
        $this->publishChanges('cs_01JFQ8000000000000000000T2', [['page' => self::KONTAKT_PAGE, 'field' => 'title', 'before' => 'Fragen an Anna Müller', 'after' => 'Kontakt']]);

        [$exitCode, $stdout] = $this->leporello(['redact', self::KONTAKT_PAGE, 'title', 'Löschantrag']);

        self::assertSame(0, $exitCode, $stdout);
        $left = self::decode($stdout)['left'];
        self::assertIsArray($left);
        self::assertContains('the en Translation of title', array_column($left, 'where'));
    }

    public function testRedactAddressesAFieldNotAPagesStructure(): void
    {
        $this->publishHistoryNamingAnna();

        foreach (['$page', '$path', 'inhalt/se_01JFQA0HER0000000000000000', 'inhalt/$order'] as $path) {
            [$exitCode, $stdout] = $this->leporello(['redact', self::NEW, $path, 'Löschantrag']);
            self::assertSame(1, $exitCode, $path);
            self::assertStringContainsString('Field', self::error($stdout), $path);
        }

        $this->publishChanges('cs_01JFQ8000000000000000000S1', [['page' => self::BACKSTUBE, 'field' => 'inhalt/$order', 'before' => [self::HERO, self::HOURS, self::TEXT], 'after' => [self::HOURS, self::HERO, self::TEXT]]]);
        $log = $this->logEntries();
        [$exitCode, $stdout] = $this->leporello(['redact', self::BACKSTUBE, 'inhalt', 'Löschantrag']);
        self::assertSame(1, $exitCode, 'a sections Field is structure, and its order must replay');
        self::assertStringContainsString('inhalt holds Sections', self::error($stdout));
        self::assertEquals($log, $this->logEntries());
    }

    public function testRedactRewritesAMediaFieldAndPurgesTheOldBytes(): void
    {
        $id = $this->importMedia(self::MEDIA . '/foto.jpg');                                      // seq 1
        $first = $this->versionFiles($id, $this->currentVersion($id));
        $this->publishChanges('cs_01JFQ8000000000000000000M1', [['page' => $id, 'field' => 'credit', 'before' => null, 'after' => 'Foto: Anna Müller']]);
        $this->replaceMedia($id, self::MEDIA . '/foto-neu.jpg');                                  // seq 3
        $second = $this->versionFiles($id, $this->currentVersion($id));
        $this->publishChanges('cs_01JFQ8000000000000000000M2', [['page' => $id, 'field' => 'credit', 'before' => 'Foto: Anna Müller', 'after' => 'Foto: Backstube']]);
        $live = $this->siteTree();

        $credit = self::decode($this->leporello(['redact', $id, 'credit', 'Löschantrag'])[1]);
        $bytes = self::decode($this->leporello(['redact', $id, '$file', 'Löschantrag'])[1]);

        self::assertSame([[2, 4], []], [$credit['seqs'], $credit['purged']]);
        self::assertSame([[], $first], [$bytes['seqs'], $bytes['purged']]);
        foreach ($first as $file) {
            self::assertFileDoesNotExist("$this->site/$file");
        }
        foreach ($second as $file) {
            self::assertFileExists("$this->site/$file", 'the current version stays');
        }
        self::assertSame($live, $this->siteTree());
        $entries = $this->logEntries();
        self::assertSame(range(1, 6), array_keys($entries));
        self::assertEquals((object) ['page' => $id, 'field' => '$file', 'reason' => 'Löschantrag', 'seqs' => [], 'purged' => $first], $entries[6]->redaction);
        foreach ($entries as $seq => $entry) {
            self::assertStringNotContainsString('Anna', (string) json_encode($entry, JSON_UNESCAPED_UNICODE), "seq $seq");
        }
        [, $check] = $this->leporello(['check']);
        self::assertSame([], self::decode($check)['drift'], $check);

        [$exitCode] = $this->leporello(['redact', $id, '$file', 'Löschantrag']);
        self::assertSame(1, $exitCode, 'no old bytes are left to purge');
    }

    /**
     * A new Page whose subtitle names Anna, then a shorter name and its English Translation, then
     * neither, and last a change to another Page.
     */
    private function publishHistoryNamingAnna(): void
    {
        $page = json_decode($this->read('content/termine/brotbackkurs/page.json'), flags: JSON_THROW_ON_ERROR);
        self::assertInstanceOf(\stdClass::class, $page);
        self::assertInstanceOf(\stdClass::class, $page->fields);
        $page->id = self::NEW;
        $page->fields->title = 'Brotkurs am Abend';
        $page->fields->untertitel = 'Mit Anna Müller';
        $this->publishChanges('cs_01JFQ8000000000000000000R1', [
            ['page' => self::NEW, 'field' => '$path', 'before' => null, 'after' => 'termine/abendkurs'],
            ['page' => self::NEW, 'field' => '$page', 'before' => null, 'after' => $page],
        ]);
        $this->publishChanges('cs_01JFQ8000000000000000000R2', [
            ['page' => self::NEW, 'field' => 'untertitel', 'before' => 'Mit Anna Müller', 'after' => 'Mit Anna M.'],
            ['page' => self::NEW, 'field' => 'untertitel', 'lang' => 'en', 'before' => null, 'after' => ['value' => 'With Anna M.', 'source' => self::source('Mit Anna M.')]],
        ]);
        $this->publishChanges('cs_01JFQ8000000000000000000R3', [
            ['page' => self::NEW, 'field' => 'untertitel', 'before' => 'Mit Anna M.', 'after' => 'Mit unserer Bäckerin'],
            ['page' => self::NEW, 'field' => 'untertitel', 'lang' => 'en', 'before' => ['value' => 'With Anna M.', 'source' => self::source('Mit Anna M.')], 'after' => ['value' => 'With our baker', 'source' => self::source('Mit unserer Bäckerin')]],
        ]);
        $this->publishChanges('cs_01JFQ8000000000000000000R4', [
            ['page' => self::KONTAKT_PAGE, 'field' => 'title', 'before' => 'Kontakt', 'after' => 'Anfahrt'],
        ]);
    }

    private static function change(\stdClass $entry, int $i): \stdClass
    {
        self::assertIsArray($entry->changes);
        self::assertInstanceOf(\stdClass::class, $entry->changes[$i] ?? null);

        return $entry->changes[$i];
    }

    /** The Backstube's Sections as they are live. */
    private function inhalt(): mixed
    {
        $page = json_decode($this->read('content/backstube/page.json'));
        self::assertInstanceOf(\stdClass::class, $page);
        self::assertInstanceOf(\stdClass::class, $page->fields);

        return $page->fields->inhalt;
    }

    private static function error(string $stdout): string
    {
        $error = self::decode($stdout)['error'] ?? null;
        self::assertIsString($error, $stdout);

        return $error;
    }

    /** The `source` of a Translation made from $german. */
    private static function source(string $german): string
    {
        return substr(hash('sha256', json_encode($german, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)), 0, 16);
    }

    private function importMedia(string $file): string
    {
        [$exitCode, $stdout] = $this->leporello(['media:import', $file]);
        self::assertSame(0, $exitCode, $stdout);
        $id = self::decode($stdout)['media'];
        self::assertIsString($id);

        return $id;
    }

    private function replaceMedia(string $id, string $file): void
    {
        [$exitCode, $stdout] = $this->leporello(['media:replace', $id, $file]);
        self::assertSame(0, $exitCode, $stdout);
    }

    /** The name of the file's current version, as its record names it. */
    private function currentVersion(string $id): string
    {
        $record = self::decode($this->read("media/$id/media.json"));
        self::assertIsArray($record['file']);
        self::assertIsString($record['file']['name']);

        return $record['file']['name'];
    }

    /** @return list<string> the master and the derived files of a version, as paths in the Site, sorted, without its `.old` mark */
    private function versionFiles(string $id, string $name): array
    {
        $files = array_map(
            fn (string $path) => substr($path, strlen($this->site) + 1),
            glob("$this->site/media/$id/" . pathinfo($name, PATHINFO_FILENAME) . '*[!d]') ?: [],
        );
        self::assertNotEmpty($files, "$name has files");
        sort($files);

        return $files;
    }

    /**
     * @param int<1, max> $width
     * @param int<1, max> $height
     */
    private function writePhoto(int $width, int $height): string
    {
        $file = "$this->site/../" . basename($this->site) . "-$width.jpg";
        file_put_contents($file, self::photo($width, $height));
        $this->tempFiles[] = $file;

        return $file;
    }

    /** @var list<string> files written beside the Site, deleted in tearDown */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            @unlink($file);
        }
        self::removeTree($this->site);
    }
}
