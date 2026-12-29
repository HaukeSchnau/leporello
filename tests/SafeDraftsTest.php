<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;

/**
 * Seam 2: nobody loses what they saved. A person has one draft of each record, so what they write about a photo is in one
 * place wherever they write it, an undoing is what was asked for, what belongs together happens together, and a request
 * sent twice counts once.
 */
final class SafeDraftsTest extends TestCase
{
    use Editors;
    use FirstAdmin;
    use PanelClient;
    use SecondFactorLogin;
    use TestImages;
    use TestPdfs;
    use Webspace {
        setUp as private setUpWebspace;
    }

    private const string BROT = 'md_01JFQB00000000000000000000';
    private const string PREISLISTE = 'md_01JFQD00000000000000000000';
    private const string BACKSTUBE = 'pg_01JFQ9ABSCHN1TTE0000000000';
    private const string HERO = 'se_01JFQA0HER0000000000000000';
    private const string ZEITEN = 'se_01JFQA0ZTS0000000000000000';
    private const string TEXT = 'se_01JFQA0TXT0000000000000000';
    private const string DRAFT = 'pages/' . self::KURS . '/change-set';

    /** @var array{cookie: string, csrf: string} */
    private array $ben;

    /** The draft a request that is sent twice names. */
    private string $id = '';

    /** Anna, as a Change set names its author. */
    private ?string $author = null;

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->createFirstAdmin(self::EMAIL, self::PASSWORD);
        $this->anna = $this->logIn();
        [$email, $password] = ['ben.otto@backstube-moewe.test', 'Roggen und Dinkel 42'];
        $this->createEditor($this->anna, $email, $password);
        $login = $this->request('POST', '/panel/api/login', ['Content-Type' => 'application/json'], (string) json_encode(['email' => $email, 'password' => $password]));
        self::assertSame(200, $login['status'], $login['body']);
        $csrf = self::body($login)['csrf'];
        self::assertIsString($csrf);
        $this->ben = ['cookie' => explode(';', $login['headers']['set-cookie'])[0], 'csrf' => $csrf];
    }

    public function testWhatIsWrittenAboutAPhotoOnAPageIsTheDraftOfThePhotoWhereverItGoes(): void
    {
        $id = $this->describesThePhoto('Ein dunkler Laib');

        self::assertSame([self::BROT], $this->drafted(), 'The team sees it at the photo.');
        self::assertSame(['Ein dunkler Laib'], array_column($this->changesOn(self::BROT), 'after'), 'The library shows it too.');
        self::assertSame(['Ein dunkler Laib'], array_column($this->changesOn(self::BACKSTUBE), 'after'), 'And so does the other Page that shows the photo.');

        $this->ok('POST', self::DRAFT . '/discard', ['rev' => 1]);
        self::assertSame([], $this->held());
        self::assertSame([self::BROT], array_column($this->rows($this->ok('GET', 'trash')['drafts']), 'record'));
        $this->ok('POST', self::DRAFT . '/restore', ['id' => $id]);
        self::assertSame(['Ein dunkler Laib'], $this->held());

        $this->ok('POST', self::DRAFT . '/schedule', ['rev' => 2, 'start' => '2090-12-20T10:00', 'end' => null]);
        self::assertSame([], $this->held());
        self::assertSame(self::BROT, $this->ok('POST', "scheduled/$id/draft")['record']);
        self::assertSame(['Ein dunkler Laib'], $this->held());

        self::assertSame(self::BROT, $this->asBen(fn (): mixed => $this->ok('POST', "drafts/$id/take")['record']));
        self::assertSame(['Ein dunkler Laib'], $this->asBen(fn (): array => $this->held()));
        self::assertSame([], $this->held());
    }

    public function testWhatIsWrittenAboutAPhotoInTwoPlacesIsOneDraft(): void
    {
        $this->ok('PUT', 'media/' . self::BROT . '/change-set', ['rev' => 0, 'changes' => [['field' => 'alt', 'after' => 'Aus der Bibliothek'], ['field' => 'caption', 'after' => 'Frisch aus dem Ofen']]]);
        self::assertSame(['Aus der Bibliothek', 'Frisch aus dem Ofen'], $this->held(), 'The Page shows what waits at its photo.');

        $this->ok('PUT', self::DRAFT, ['rev' => 1, 'changes' => [['field' => 'title', 'after' => 'Kurs am Deich'], ['page' => self::BROT, 'field' => 'alt', 'after' => 'Von der Seite']]]);

        self::assertEquals(['alt' => 'Von der Seite', 'caption' => 'Frisch aus dem Ofen'], array_column($this->changesOn(self::BROT), 'after', 'field'), 'What the Page did not say again stays.');
        self::assertCount(2, $this->pendingFiles());
        $this->ok('POST', self::DRAFT . '/publish', ['rev' => 1]);
        self::assertSame(['Kurs am Deich', 'Von der Seite'], [$this->live('title'), $this->described()]);
        self::assertSame([], $this->pendingFiles(), 'One press put all of it online, as one entry.');
        self::assertNull($this->logEntry(2));
    }

    public function testANewVersionThatWaitsGoesOnlineAtItsFileAndNotWithAPage(): void
    {
        $this->replacesThePhoto('neu.jpg', 1200, 800);

        self::assertSame([], $this->held(), 'It is no part of the draft of a Page that shows the photo.');
        $refused = $this->api('PUT', self::DRAFT, ['rev' => 0, 'changes' => [['page' => self::BROT, 'field' => 'alt', 'after' => 'Ein dunkler Laib']]]);
        self::assertSame([422, 'fileWaits'], [$refused['status'], self::at(self::body($refused), 'problems', 0, 'code')], $refused['body']);
        $this->publishAsAnna(['title' => 'Kurs am Deich']);
        self::assertSame(['$file'], array_column($this->changesOn(self::BROT), 'field'), 'It still waits.');
    }

    public function testTakingAPageOffTheWebsiteLeavesWhatWasWrittenAboutItsPhoto(): void
    {
        $this->ok('PUT', self::DRAFT, ['rev' => 0, 'changes' => [['field' => '$status', 'after' => 'draft'], ['page' => self::BROT, 'field' => 'alt', 'after' => 'Ein dunkler Laib']]]);

        $this->ok('POST', 'pages/' . self::KURS . '/offline');

        self::assertSame(['Ein dunkler Laib'], $this->held());
    }

    public function testAnUndoingWaitsWhereItWasAskedForAndDecidesNothingElsewhere(): void
    {
        $this->ok('PUT', self::DRAFT, ['rev' => 0, 'changes' => [['field' => 'title', 'after' => 'Kurs am Deich'], ['page' => self::BROT, 'field' => 'alt', 'after' => 'Ein dunkler Laib']]]);
        $id = $this->ok('POST', self::DRAFT . '/publish', ['rev' => 1])['id'];
        $this->ok('POST', 'media/details', ['changes' => [['file' => self::BROT, 'field' => 'alt', 'before' => 'Ein dunkler Laib', 'after' => 'Ein heller Laib']]]);
        self::assertSame(409, $this->api('POST', 'pages/' . self::KURS . '/revert', ['id' => $id])['status']);

        $photo = $this->api('POST', 'media/' . self::BROT . '/revert', ['id' => $id, 'alone' => true]);

        self::assertSame(409, $photo['status'], $photo['body']);
        $revert = self::body($photo)['revert'];
        self::assertIsArray($revert);
        self::assertSame(['alt'], array_column($this->rows($revert['changes']), 'field'), 'The question at the photo is about the photo.');
        $this->ok('POST', 'media/' . self::BROT . '/revert', ['id' => $id, 'resolutions' => [['field' => 'alt', 'keep' => 'mine', 'now' => 'Ein heller Laib']]]);
        self::assertSame('Ein Laib Brot', $this->described());
        self::assertSame('Kurs am Deich', $this->live('title'), 'Nobody asked for the title back there.');
        self::assertNull($this->ok('GET', 'media/' . self::BROT)['revert']);
        self::assertNull($this->ok('GET', 'pages/' . self::KURS)['revert'], 'Asked anew at the photo, the question from the Page is no longer open.');
        self::assertSame([], $this->pendingFiles());
    }

    public function testAnAnswerToAQuestionThatIsNoLongerOpenDecidesNothing(): void
    {
        $other = $this->newPhoto(700);
        $id = $this->ok('POST', 'media/details', ['changes' => [
            ['file' => self::BROT, 'field' => 'alt', 'before' => 'Ein Laib Brot', 'after' => 'Ein dunkler Laib'],
            ['file' => $other, 'field' => 'alt', 'before' => null, 'after' => 'Ein Korb'],
        ]])['id'];
        $this->ok('POST', 'media/details', ['changes' => [['file' => self::BROT, 'field' => 'alt', 'before' => 'Ein dunkler Laib', 'after' => 'Ein heller Laib']]]);
        $route = 'media/' . self::BROT . '/revert';
        $choice = ['resolutions' => [['field' => 'alt', 'keep' => 'mine', 'now' => 'Ein heller Laib']]];
        $ask = function () use ($route, $id): string {
            $asked = $this->api('POST', $route, ['id' => $id, 'alone' => true]);
            self::assertSame(409, $asked['status'], $asked['body']);
            $revert = self::body($asked)['revert'];
            self::assertIsArray($revert);
            self::assertCount(1, $this->rows($revert['changes']));
            self::assertIsString($revert['id']);

            return $revert['id'];
        };

        $first = $ask();
        $this->ok('POST', "$route/cancel", ['id' => $id]);
        self::assertSame([409, 'gone'], $this->refused('POST', $route, ['id' => $id] + $choice), 'A tab left open answers a question that was cancelled.');

        // Asked for whole from the same place, and the tab from before answers for one photo.
        self::assertSame(409, $this->api('POST', $route, ['id' => $id])['status']);
        self::assertSame([409, 'gone'], $this->refused('POST', $route, ['id' => $id, 'revert' => $first] + $choice));
        self::assertSame(['Ein heller Laib', 'Ein Korb'], [$this->described(), $this->described($other)]);

        $second = $ask();
        $done = $this->ok('POST', $route, ['id' => $id, 'revert' => $second] + $choice);
        self::assertSame(['Ein Laib Brot', 'Ein Korb'], [$this->described(), $this->described($other)]);
        self::assertSame(['already', $done['id']], array_values(array_intersect_key($this->ok('POST', $route, ['id' => $id, 'revert' => $second] + $choice), ['result' => 1, 'id' => 1])), 'Sent again, it is told that it went online.');
    }

    public function testTheQuestionBeforeUndoingANewPageSaysWhatElseGoesBack(): void
    {
        $photo = $this->newPhoto(760);
        $page = $this->ok201('POST', 'pages', ['template' => 'termin', 'path' => 'termine/osterbacken', 'fields' => ['title' => 'Osterbacken']])['id'];
        self::assertIsString($page);
        $this->ok('PUT', "pages/$page/change-set", ['rev' => 1, 'changes' => [['field' => 'title', 'after' => 'Osterbacken'], ['field' => '$path', 'after' => 'termine/osterbacken'], ['field' => 'start', 'after' => '2027-03-27T10:00'], ['field' => 'bild', 'after' => $photo], ['page' => $photo, 'field' => 'alt', 'after' => 'Ein Osterhase']]]);
        $set = self::text($this->ok('POST', "pages/$page/change-set/publish", ['rev' => 2])['id']);
        self::assertSame('Ein Osterhase', $this->described($photo));

        $asked = $this->ok('GET', "pages/$page/revert?id=$set")['what'];

        self::assertSame(['Soll gelöscht werden', 'Beschreibung beim Foto „760“: jetzt leer, vorher „Ein Osterhase“'], $asked);
        $this->ok('POST', "pages/$page/revert", ['id' => $set]);
        self::assertNull($this->described($photo));
    }

    public function testTheQuestionBeforeUndoingSaysWhatIsOnlineAfterwards(): void
    {
        $id = $this->publishAsAnna(['title' => 'Kurs am Deich FALSCH']);
        $ask = fn (string $id): array => $this->ok('GET', 'pages/' . self::KURS . "/revert?id=$id&alone=1");
        self::assertSame(['what' => ['Titel: „Brotbackkurs“ statt „Kurs am Deich FALSCH“'], 'asks' => false], $ask($id));

        $this->ok('POST', 'pages/' . self::KURS . '/revert', ['id' => $id, 'alone' => true]);

        [$undone, $first] = $this->rows($this->ok('GET', 'pages/' . self::KURS . '/history')['versions']);
        self::assertSame(['Veröffentlichung zurückgenommen. Titel: „Brotbackkurs“ statt „Kurs am Deich FALSCH“'], $undone['what']);
        self::assertSame([true, 'done'], [$undone['undoes'], $first['undo']]);
        self::assertSame(['what' => [], 'asks' => false, 'result' => 'alreadyReverted'], $ask($id));
        self::assertIsString($undone['id']);
        self::assertSame(['Titel: „Kurs am Deich FALSCH“ statt „Brotbackkurs“'], $ask($undone['id'])['what'], 'Undoing the undoing brings the mistake back, and says so.');

        $this->ok('POST', 'pages/' . self::KURS . '/revert', ['id' => $undone['id'], 'alone' => true]);

        $again = $this->rows($this->ok('GET', 'pages/' . self::KURS . '/history')['versions'])[0];
        self::assertSame(['Wieder veröffentlicht. Titel: „Kurs am Deich FALSCH“ statt „Brotbackkurs“'], $again['what']);
        self::assertArrayNotHasKey('undoes', $again, 'It is a Publish again, which can be taken back.');
        self::assertSame('Kurs am Deich FALSCH', $this->live('title'));
    }

    public function testTheQuestionSaysWhenSomeoneChangedTheSameSince(): void
    {
        $id = $this->publishAsAnna(['title' => 'Kurs am Deich', 'raum' => 'Keller']);
        $this->publishAsColleague(['title' => ['Kurs am Deich', 'Kurs am Hafen']]);

        self::assertTrue($this->ok('GET', 'pages/' . self::KURS . "/revert?id=$id")['asks']);
        self::assertSame(400, $this->api('GET', 'pages/' . self::KURS . '/revert?id=../x')['status']);
        self::assertSame([], $this->pendingFiles(), 'Asking changes nothing.');
    }

    public function testWhatWaitsForItsTimeSaysWhatItChanges(): void
    {
        $this->autosave(0, ['raum' => 'Keller']);
        $this->ok('POST', self::DRAFT . '/schedule', ['rev' => 1, 'start' => '2090-12-20T10:00', 'end' => '2091-01-02T10:00']);
        self::assertSame([['Raum: „Keller“ statt „Backstube“']], array_column($this->rows($this->ok('GET', 'scheduled')['scheduled']), 'what'));

        self::assertSame(0, $this->leporello(['due'], ['LEPORELLO_TEST_NOW' => '2090-12-21T00:00:00Z'])[0]);

        self::assertSame([['Raum: „Backstube“ statt „Keller“']], array_column($this->rows($this->ok('GET', 'scheduled')['scheduled']), 'what'));
    }

    /** @return iterable<string, array{list<string>, list<string>, list<string>, ?list<string>}> Anna's order, Ben's, hers after taking his over, and what is left with him */
    public static function orders(): iterable
    {
        [$a, $b, $c, $d] = [self::HERO, self::ZEITEN, self::TEXT, 'se_01JFQANEWB0000000000000000'];
        yield 'both moved Sections, and not alike' => [[$c, $b, $a], [$b, $a, $c, $d], [$c, $d, $b, $a], [$b, $a, $c]];
        yield 'both moved them alike' => [[$c, $b, $a], [$c, $b, $a, $d], [$c, $b, $a, $d], null];
        yield 'only Ben moved any' => [[$a, $b, $c, 'se_01JFQANEWA0000000000000000'], [$c, $a, $b, $d], [$c, 'se_01JFQANEWA0000000000000000', $a, $b, $d], null];
    }

    /**
     * @param list<string> $annas
     * @param list<string> $bens
     * @param list<string> $together
     * @param ?list<string> $left
     */
    #[DataProvider('orders')]
    public function testTakingOverLosesNobodysOrderOfSections(array $annas, array $bens, array $together, ?array $left): void
    {
        $order = [self::HERO, self::ZEITEN, self::TEXT];
        $route = 'pages/' . self::BACKSTUBE . '/change-set';
        $this->ok('PUT', $route, ['rev' => 0, 'changes' => self::arranged($order, $annas)]);
        $draft = $this->asBen(fn (): mixed => $this->ok('PUT', $route, ['rev' => 0, 'changes' => self::arranged($order, $bens)])['changeSet']);
        self::assertIsArray($draft);
        self::assertIsString($draft['id']);

        $this->ok('POST', "drafts/{$draft['id']}/take");

        $row = function (): ?array {
            $row = array_column($this->changesOn(self::BACKSTUBE), 'after', 'field')['inhalt/$order'] ?? null;

            return is_array($row) ? array_values(array_filter($row, is_string(...))) : null;
        };
        self::assertEqualsCanonicalizing($together, $row());
        self::assertSame(array_values(array_intersect($together, $order)), array_values(array_intersect($row() ?? [], $order)));
        self::assertSame($left, $this->asBen($row));
    }

    public function testATakeoverThatDiesHappenedWholeOrNotAtAll(): void
    {
        $before = null;
        for ($point = 1; $point <= 6; $point++) {
            $draft = $this->asBen(fn (): mixed => $this->ok('PUT', self::DRAFT, ['rev' => 0, 'changes' => [['field' => 'title', 'after' => 'Ben'], ['field' => 'raum', 'after' => 'Keller']]])['changeSet']);
            $this->autosave(0, ['title' => 'Anna']);
            self::assertIsArray($draft);
            self::assertIsString($draft['id']);
            $died = $this->dyingAt($point, fn (): array => $this->api('POST', "drafts/{$draft['id']}/take"));

            $both = [array_column($this->changesOn(self::KURS), 'after', 'field'), $this->asBen(fn (): array => array_column($this->changesOn(self::KURS), 'after', 'field'))];
            self::assertContains($both, [[['title' => 'Anna'], ['title' => 'Ben', 'raum' => 'Keller']], [['title' => 'Anna', 'raum' => 'Keller'], ['title' => 'Ben']]], "killed at write $point");
            self::assertSame([self::KURS, self::KURS], $this->drafted(), 'Nobody has two.');
            $this->ok('POST', "drafts/{$draft['id']}/take");
            self::assertSame(['title' => 'Ben'], $this->asBen(fn (): array => array_column($this->changesOn(self::KURS), 'after', 'field')));
            self::assertFileDoesNotExist("$this->site/content/.changes/together.json");

            $discard = function (): void {
                $set = $this->ok('GET', 'pages/' . self::KURS)['changeSet'];
                self::assertIsArray($set);
                $this->ok('POST', self::DRAFT . '/discard', ['rev' => $set['rev']]);
            };
            $discard();
            $this->asBen($discard);
            if (!$died) {
                break;
            }
            $before = $point;
        }
        self::assertGreaterThan(2, $before, 'It was killed at several writes.');
    }

    public function testAnOldUploadSentAgainNeverTakesThePlaceOfANewerOne(): void
    {
        [$old, $new, $dying] = ['01JFQA0HER0000000000000001', '01JFQA0HER0000000000000002', '01JFQA0HER0000000000000003'];
        $first = $this->sends($old, 'Alt');
        self::assertSame(201, $first['status'], $first['body']);
        self::assertSame(201, $this->sends($new, 'Neu')['status']);

        $again = $this->sends($old, 'Alt');

        self::assertSame([$first['status'], $first['body']], [$again['status'], $again['body']], 'It gets the answer it had.');
        self::assertSame('Neu.pdf', $this->chosen());

        // One that chose its version and died before it could say so, and another after it.
        for ($point = 1, $done = false; !$done && $point < 12; $point++) {
            $died = $this->dyingAt($point, fn (): array => $this->sends($dying, 'Sterbend'));
            $done = $this->chosen() === 'Sterbend.pdf';
            self::assertTrue($died || $done);
        }
        self::assertTrue($done);
        self::assertSame(201, $this->sends('01JFQA0HER0000000000000004', 'Danach')['status']);
        self::assertSame(201, $this->sends($dying, 'Sterbend')['status']);
        self::assertSame('Danach.pdf', $this->chosen());
    }

    public function testAnUploadIsDoneWhateverBecameOfItsDraftAndItsAnswer(): void
    {
        [$old, $dying] = ['01JFQA0HER0000000000000001', '01JFQA0HER0000000000000003'];
        self::assertSame(201, $this->sends($old, 'Alt')['status']);
        self::assertSame(201, $this->sends('01JFQA0HER0000000000000002', 'Neu')['status']);

        // Erasing something else takes the answers away, which may name it. That the upload is done stays.
        $photo = $this->newPhoto(830);
        self::assertSame(0, $this->leporello(['media:delete', $photo])[0]);
        $this->ok('DELETE', "trash/$photo");
        self::assertSame([$old], $this->ok('POST', 'media/received', ['uploads' => [$old]])['stored']);
        self::assertSame(201, $this->sends($old, 'Alt')['status']);
        self::assertSame('Neu.pdf', $this->chosen());

        // A receipt as the release before wrote it says that it is stored, and no more.
        $receipt = "$this->site/storage/state/uploads/$old";
        $who = strtok((string) file_get_contents($receipt), ' ');
        file_put_contents($receipt, "$who begun\n$who stored\n");
        self::assertSame(201, $this->sends($old, 'Alt')['status']);
        self::assertSame('Neu.pdf', $this->chosen());

        // One that died right after it chose its version, whose draft went online with another version since.
        $this->ok('POST', 'media/' . self::PREISLISTE . '/change-set/discard', ['rev' => 2]);
        for ($point = 1, $done = false; !$done && $point < 12; $point++) {
            $died = $this->dyingAt($point, fn (): array => $this->sends($dying, 'Sterbend'));
            $done = $this->chosen() === 'Sterbend.pdf';
            self::assertTrue($died || $done);
        }
        self::assertTrue($done);
        self::assertSame(201, $this->sends('01JFQA0HER0000000000000004', 'Danach')['status']);
        $this->ok('POST', 'media/' . self::PREISLISTE . '/change-set/publish', ['rev' => 2]);
        self::assertNull($this->chosen());
        self::assertSame([$dying], $this->ok('POST', 'media/received', ['uploads' => [$dying]])['stored']);
        self::assertSame(201, $this->sends($dying, 'Sterbend')['status']);
        self::assertNull($this->chosen(), 'It chose once, and what the person put online since stands.');
    }

    public function testTheSameKeyWithAnotherFileGetsTheAnswerOfTheFirst(): void
    {
        $key = '01JFQA0HER0000000000000001';
        $first = $this->sends($key, 'Alt');

        $again = $this->sends($key, 'Anders');

        self::assertSame([$first['status'], $first['body']], [$again['status'], $again['body']]);
        self::assertSame('Alt.pdf', $this->chosen());
    }

    public function testANewVersionOfTheSameShapeKeepsThePointChosenInTheDraft(): void
    {
        $point = fn (): mixed => array_column($this->changesOn(self::BROT), 'after', 'field')['focus'] ?? null;
        $this->replacesThePhoto('quer.jpg', 1200, 800);
        $held = $this->changesOn(self::BROT);
        $this->ok('PUT', 'media/' . self::BROT . '/change-set', ['rev' => 1, 'changes' => [...$held, ['field' => 'focus', 'before' => null, 'after' => ['x' => 17, 'y' => 32]]]]);

        $this->replacesThePhoto('auch-quer.jpg', 900, 600);
        self::assertSame(['x' => 17, 'y' => 32], $point());

        $this->replacesThePhoto('hoch.jpg', 600, 900);
        self::assertNull($point(), 'On another shape it would be somewhere else.');
    }

    public function testAnotherVersionChosenOverAColleaguesNewOneAsksFirst(): void
    {
        $send = fn (string $name): array => $this->request('PUT', '/panel/api/media/' . self::PREISLISTE . '/file', ['Cookie' => $this->anna['cookie'], 'X-Leporello-Csrf' => $this->anna['csrf'], 'Content-Type' => 'application/octet-stream', 'X-Leporello-File-Name' => "$name.pdf"], self::textPdf([$name]));
        self::assertSame(201, $send('Von Anna')['status']);
        $this->asBen(function () use ($send): void {
            self::assertSame(201, $send('Von Ben')['status']);
            self::assertCount(1, $this->changesOn(self::PREISLISTE));
            $this->ok('POST', 'media/' . self::PREISLISTE . '/change-set/publish', ['rev' => 1]);
        });

        self::assertSame(201, $send('Noch eine von Anna')['status']);
        self::assertCount(1, $this->changesOn(self::PREISLISTE));

        self::assertSame(409, $this->api('POST', 'media/' . self::PREISLISTE . '/change-set/publish', ['rev' => 2])['status']);
    }

    public function testWhatIsSentAgainAfterALostAnswerCountsOnce(): void
    {
        $this->autosave(0, ['title' => 'Kurs am Deich']);
        $publish = fn (): array => $this->ok('POST', self::DRAFT . '/publish', ['changeSet' => $this->id, 'rev' => 1]);
        $this->id = $this->draft();
        self::assertSame(['live', 'already'], [$publish()['result'], $publish()['result']]);

        $this->ok('PUT', self::DRAFT, ['rev' => 0, 'changes' => [['field' => 'title', 'after' => 'Kurs am Hafen'], ['page' => self::BROT, 'field' => 'alt', 'after' => 'Ein dunkler Laib']]]);
        $this->id = $this->draft();
        $seen = $this->seen();
        $drop = fn (): array => $this->ok('POST', self::DRAFT . '/discard', $seen);
        self::assertSame($drop(), $drop());
        $restore = fn (): array => $this->ok('POST', self::DRAFT . '/restore', ['id' => $this->id]);
        self::assertSame($restore(), $restore());

        $seen = $this->seen();
        $plan = fn (): array => $this->ok('POST', self::DRAFT . '/schedule', $seen + ['start' => '2090-12-20T10:00', 'end' => null]);
        self::assertSame($plan(), $plan());
        self::assertSame(404, $this->api('POST', self::DRAFT . '/schedule', $seen + ['start' => '2090-11-11T12:00', 'end' => null])['status'], 'Another time is another question, and there is no draft to ask it of.');
        self::assertSame(['2090-12-20T10:00'], array_column($this->rows($this->ok('GET', 'scheduled')['scheduled']), 'start'));
        $back = fn (): array => $this->ok('POST', "scheduled/$this->id/draft");
        self::assertSame($back(), $back());
        self::assertSame(['Kurs am Hafen', 'Ein dunkler Laib'], $this->held());
        self::assertCount(2, $this->pendingFiles(), 'Each record has its draft again.');
    }

    public function testAPressThatArrivesAgainIsToldWhatItMadeWhateverHappenedSince(): void
    {
        // The panel names the set a press makes, so the request is the same one however late it arrives.
        $change = ['as' => $this->press(), 'changes' => [['file' => self::BROT, 'field' => 'alt', 'before' => 'Ein Laib Brot', 'after' => 'Ein dunkler Laib']]];
        $first = $this->ok('POST', 'media/details', $change);
        self::assertSame($change['as'], $first['id']);
        $this->asBen(fn (): array => $this->ok('POST', 'media/details', ['changes' => [['file' => self::BROT, 'field' => 'credit', 'before' => null, 'after' => 'Ben Otto']]]));

        $again = $this->ok('POST', 'media/details', $change);

        self::assertSame(['already', $first['id']], [$again['result'], $again['id']], 'Not the colleague\'s entry, which is the last on the photo.');
        $this->asBen(fn (): array => $this->ok('POST', 'media/' . self::BROT . '/revert', ['id' => $first['id']]));
        self::assertSame('already', $this->ok('POST', 'media/details', $change)['result']);
        $fields = self::decode($this->read('media/' . self::BROT . '/media.json'))['fields'];
        self::assertIsArray($fields);
        self::assertSame(['Ein Laib Brot', 'Ben Otto'], [$fields['alt'], $fields['credit']], 'What a colleague undid since stays undone.');
        self::assertNull($this->logEntry(4), 'It went online once.');

        self::assertSame(['already', 'Ein Laib Brot'], [$this->asBen(fn (): mixed => $this->ok('POST', 'media/details', $change)['result']), $this->described()], 'Nobody else makes a set under that ID.');
        $draft = self::text(self::at($this->ok('PUT', self::DRAFT, ['rev' => 0, 'changes' => [['field' => 'title', 'after' => 'Kurs am Deich']]]), 'changeSet', 'id'));
        self::assertSame([403, ['Kurs am Deich']], [$this->asBen(fn (): int => $this->api('POST', 'media/details', ['as' => $draft] + $change)['status']), $this->held()], 'Nor under the ID of a colleague\'s draft.');
        self::assertSame('live', $this->ok('POST', 'media/details', ['as' => $this->press()] + $change)['result'], 'Another press is another set.');
    }

    public function testAPlanToGoOfflineThatArrivesAgainIsThePlanThatWaitsAlsoOnceAColleagueMovedIt(): void
    {
        $plan = ['as' => $this->press(), 'start' => '2090-10-12T10:00', 'end' => null];
        $id = self::text($this->ok('POST', 'pages/' . self::KURS . '/offline', $plan)['id']);
        $this->asBen(fn (): array => $this->ok('PUT', "scheduled/$id", ['before' => ['start' => '2090-10-12T10:00', 'end' => null], 'start' => '2090-11-12T10:00', 'end' => null]));

        self::assertSame(['result' => 'approved', 'id' => $id], $this->ok('POST', 'pages/' . self::KURS . '/offline', $plan));
        $this->asBen(fn (): array => $this->ok('POST', "scheduled/$id/draft"));
        self::assertSame('unchanged', $this->ok('POST', 'pages/' . self::KURS . '/offline', $plan)['result'], 'Once the colleague took it back, it is their draft, and the press plans nothing anew.');
        self::assertSame([], $this->rows($this->ok('GET', 'scheduled')['scheduled']));
        $this->asBen(fn (): array => $this->ok('POST', 'pages/' . self::KURS . '/change-set/schedule', $this->seen() + ['start' => '2090-11-12T10:00', 'end' => null]));

        self::assertSame(['2090-11-12T10:00'], array_column($this->rows($this->ok('GET', 'scheduled')['scheduled']), 'start'), 'One plan, at the time the colleague gave it.');
        self::assertSame(0, $this->leporello(['due'], ['LEPORELLO_TEST_NOW' => '2090-11-13T00:00:00Z'])[0]);
        self::assertSame('unchanged', $this->ok('POST', 'pages/' . self::KURS . '/offline', $plan)['result'], 'And once it went as planned, nothing is left to plan.');
        self::assertSame([], $this->rows($this->ok('GET', 'scheduled')['scheduled']));
    }

    public function testTakingOverAgainSaysWhatStaysWithTheColleague(): void
    {
        $this->autosave(0, ['title' => 'Anna']);
        $draft = $this->asBen(fn (): mixed => self::body($this->autosave(0, ['title' => 'Ben', 'raum' => 'Keller']))['changeSet']);
        self::assertIsArray($draft);
        self::assertIsString($draft['id']);

        $first = $this->ok('POST', "drafts/{$draft['id']}/take");

        self::assertSame(['Titel: „Ben“ statt „Brotbackkurs“'], $first['left']);
        self::assertSame($first, $this->ok('POST', "drafts/{$draft['id']}/take"));
        $this->ok('POST', self::DRAFT . '/publish', ['rev' => 2]);
        self::assertSame($first, $this->ok('POST', "drafts/{$draft['id']}/take"), 'Also once what was taken is online.');
    }

    public function testTakingOverADraftOfAPageLeavesTheColleagueWhatTheyWroteAboutTheirPhoto(): void
    {
        [$mine, $theirs] = [$this->newPhoto(740), $this->newPhoto(760)];
        $this->ok('PUT', self::DRAFT, ['rev' => 0, 'changes' => [['field' => 'bild', 'after' => $mine]]]);
        $this->asBen(fn (): array => $this->ok('PUT', self::DRAFT, ['rev' => 0, 'changes' => [['field' => 'bild', 'after' => $theirs], ['page' => $theirs, 'field' => 'alt', 'after' => 'Noch nicht fertig'], ['field' => 'raum', 'after' => 'Keller']]]));
        $draft = array_values(array_filter($this->rows($this->ok('GET', 'pages')['drafts']), static fn (array $draft): bool => $draft['record'] === self::KURS && $draft['mine'] === false))[0]['id'];
        self::assertIsString($draft);

        $this->ok('POST', "drafts/$draft/take");
        $this->ok('POST', self::DRAFT . '/publish', ['rev' => 2]);

        self::assertSame([$mine, 'Keller', null], [$this->live('bild'), $this->live('raum'), $this->described($theirs)]);
        self::assertSame([$theirs, 'Noch nicht fertig'], $this->asBen(fn (): array => $this->held()), 'Ben keeps his photo and what he wrote about it.');
    }

    public function testKeepingAColleaguesPhotoPutsNothingOnlineAboutTheOneLetGoOf(): void
    {
        [$mine, $theirs] = [$this->newPhoto(600), $this->newPhoto(700)];
        $this->ok('PUT', "media/$mine/change-set", ['rev' => 0, 'changes' => [['field' => 'caption', 'after' => 'Aus der Bibliothek']]]);
        $this->ok('PUT', self::DRAFT, ['rev' => 0, 'changes' => [['field' => 'title', 'after' => 'Konzert'], ['field' => 'bild', 'after' => $mine], ['page' => $mine, 'field' => 'alt', 'after' => 'Von der Seite']]]);
        $this->publishAsColleague(['bild' => [$this->live('bild'), $theirs]]);

        $kept = $this->ok('POST', self::DRAFT . '/resolve', ['rev' => 1, 'resolutions' => [['field' => 'bild', 'keep' => 'theirs', 'now' => $theirs]]]);

        self::assertSame([$mine], $kept['aside']);
        self::assertSame(['Konzert'], $this->held());
        $this->ok('POST', self::DRAFT . '/publish', ['rev' => 2]);
        self::assertSame(['Konzert', $theirs, null], [$this->live('title'), $this->live('bild'), $this->described($mine)]);
        self::assertEquals(['alt' => 'Von der Seite', 'caption' => 'Aus der Bibliothek'], array_column($this->changesOn($mine), 'after', 'field'), 'Every word about it is still its draft.');
    }

    public function testAPageThatGoesOfflineLaterTakesAlongNothingThatWaits(): void
    {
        $this->ok('PUT', self::DRAFT, ['rev' => 0, 'changes' => [['field' => 'title', 'after' => 'Kurs am Deich'], ['page' => self::BROT, 'field' => 'alt', 'after' => 'Ein dunkler Laib']]]);
        $press = $this->press();
        $plan = fn (): array => $this->ok('POST', 'pages/' . self::KURS . '/offline', ['as' => $press, 'start' => '2090-12-20T10:00', 'end' => null]);

        self::assertSame(422, $this->api('POST', 'pages/' . self::KURS . '/offline', ['start' => 'morgen'])['status']);
        self::assertSame($plan(), $plan());

        $waits = $this->rows($this->ok('GET', 'scheduled')['scheduled']);
        self::assertSame([[self::KURS, 1, true]], array_map(static fn (array $set): array => [$set['record'], $set['changes'], $set['offline'] ?? false], $waits));
        self::assertSame(0, $this->leporello(['due'], ['LEPORELLO_TEST_NOW' => '2090-12-21T00:00:00Z'])[0]);
        self::assertSame(['draft', 'Brotbackkurs', 'Ein Laib Brot'], [self::decode($this->read(self::KURS_FILE))['status'], $this->live('title'), $this->described()]);
        self::assertSame(['Kurs am Deich', 'Ein dunkler Laib'], $this->held(), 'The draft lies where it lay.');
    }

    public function testTheEndOfAPlannedChangeIsAboutTheSameRecordWhenItsStartWasInterrupted(): void
    {
        $this->describesThePhoto('Ein dunkler Laib');
        $this->ok('POST', self::DRAFT . '/schedule', ['rev' => 1, 'start' => '2090-12-20T10:00', 'end' => '2091-01-02T10:00']);
        $about = fn (): array => array_column($this->rows($this->ok('GET', 'scheduled')['scheduled']), 'record');
        $whole = $about();

        self::assertSame(9, $this->leporello(['due'], ['LEPORELLO_TEST_NOW' => '2090-12-21T00:00:00Z', 'LEPORELLO_TEST_CRASH_AT' => '3'])[0]);
        self::assertNotNull($this->logEntry(1));
        self::assertSame(0, $this->leporello(['due'], ['LEPORELLO_TEST_NOW' => '2090-12-21T00:00:00Z'])[0]);

        self::assertSame([[self::BROT], [self::BROT]], [$whole, $about()]);
        self::assertSame('rv_', substr($this->pendingFiles()[0], 0, 3));
    }

    public function testADraftOfAPageFromAnOlderReleaseIsADraftOfEachRecordAndItsOpenTabSavesNothingOverWhatItDoesNotKnow(): void
    {
        $id = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y01';
        $this->ok('PUT', 'media/' . self::BROT . '/change-set', ['rev' => 0, 'changes' => [['field' => 'caption', 'after' => 'Frisch aus dem Ofen']]]);
        // As the release before wrote it: what the person said about the photo lies in their draft of the Page, which it names.
        $this->writesAsBefore($id, '2026-12-01T10:05:00Z', ['record' => self::KURS], [
            ['page' => self::KURS, 'field' => 'title', 'before' => 'Brotbackkurs', 'after' => 'Kurs am Deich'],
            ['page' => self::BROT, 'field' => 'alt', 'before' => 'Ein Laib Brot', 'after' => 'Ein dunkler Laib'],
        ]);

        self::assertEqualsCanonicalizing(['Kurs am Deich', 'Ein dunkler Laib', 'Frisch aus dem Ofen'], $this->held(), 'Before anyone writes, the panel shows all of it.');

        // The tab that was open during the update names the one draft it knows. There are two now, so it is told to look again.
        $old = ['changeSet' => $id, 'rev' => 3, 'changes' => [['field' => 'title', 'before' => 'Brotbackkurs', 'after' => 'Kurs am Deich'], ['field' => 'raum', 'before' => 'Backstube', 'after' => 'Keller']]];
        self::assertSame([409, 'stale'], $this->refused('PUT', self::DRAFT, $old), 'Left out, the description would have looked withdrawn.');
        self::assertSame([409, 'stale'], $this->refused('POST', self::DRAFT . '/publish', ['changeSet' => $id, 'rev' => 3]));

        self::assertEqualsCanonicalizing(['Kurs am Deich', 'Ein dunkler Laib', 'Frisch aus dem Ofen'], $this->held(), 'Nothing it saved before is gone.');
        self::assertCount(2, $this->pendingFiles());
        $this->ok('POST', self::DRAFT . '/publish', $this->seen());
        self::assertSame(['Kurs am Deich', 'Ein dunkler Laib'], [$this->live('title'), $this->described()]);
    }

    public function testADraftFromAnOlderReleaseThatChangesOneRecordGoesOnInItsOpenTab(): void
    {
        $id = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y01';
        // A Page's draft that says something about its photo alone was a draft of the Page in that release.
        $this->writesAsBefore($id, '2026-12-01T10:05:00Z', ['record' => self::KURS], [['page' => self::BROT, 'field' => 'alt', 'before' => 'Ein Laib Brot', 'after' => 'Ein dunkler Laib']]);

        $this->ok('PUT', self::DRAFT, ['changeSet' => $id, 'rev' => 3, 'changes' => [['page' => self::BROT, 'field' => 'alt', 'before' => 'Ein Laib Brot', 'after' => 'Ein heller Laib']]]);

        self::assertSame(['Ein heller Laib'], $this->held());
        $this->ok('POST', self::DRAFT . '/publish', ['changeSet' => $id, 'rev' => 4]);
        self::assertSame('Ein heller Laib', $this->described());
    }

    public function testWhatTheNewestDraftBeatsAtTheUpdateIsInThePersonsTrash(): void
    {
        // In the release before, a person could have another word for one photo in the draft of each Page that shows it, and in the library.
        $this->author = 'user:' . self::text(self::at($this->ok('GET', 'session'), 'account', 'id'));
        $this->writesAsBefore('cs_01JFQ8M3XK7T9V2B5N4R6W8Y01', '2026-12-01T10:05:00Z', [], [
            ['page' => self::KURS, 'field' => 'title', 'before' => 'Brotbackkurs', 'after' => 'Kurs am Deich'],
            ['page' => self::BROT, 'field' => 'alt', 'before' => 'Ein Laib Brot', 'after' => 'Vom Kurs'],
        ]);
        $this->writesAsBefore('cs_01JFQ8M3XK7T9V2B5N4R6W8Y02', '2026-12-03T10:05:00Z', [], [
            ['page' => self::BACKSTUBE, 'field' => 'title', 'before' => 'Über die Backstube', 'after' => 'Die Backstube'],
            ['page' => self::BROT, 'field' => 'alt', 'before' => 'Ein Laib Brot', 'after' => 'Von der Backstube'],
        ]);
        $this->writesAsBefore('cs_01JFQ8M3XK7T9V2B5N4R6W8Y03', '2026-12-02T10:05:00Z', [], [['page' => self::BROT, 'field' => 'alt', 'before' => 'Ein Laib Brot', 'after' => 'Aus der Bibliothek']]);

        // The first thing anyone saves after the update gives every draft its record.
        $this->asBen(fn (): array => $this->autosave(0, ['raum' => 'Keller']));

        self::assertSame(['Von der Backstube'], array_column($this->changesOn(self::BROT), 'after'), 'The one saved last holds.');

        $trash = $this->rows($this->ok('GET', 'trash')['drafts']);
        self::assertSame([self::BROT, self::BROT], array_column($trash, 'record'));
        $this->ok('POST', 'media/' . self::BROT . '/change-set/discard', $this->seen(self::BROT));
        foreach ($trash as $beaten) {
            $this->ok('POST', 'media/' . self::BROT . '/change-set/restore', ['id' => $beaten['id'], 'rev' => $beaten['rev']]);
            $words[] = array_column($this->changesOn(self::BROT), 'after')[0];
            $this->ok('POST', 'media/' . self::BROT . '/change-set/discard', $this->seen(self::BROT));
        }
        self::assertEqualsCanonicalizing(['Vom Kurs', 'Aus der Bibliothek'], $words ?? [], 'Each of the other two comes back with one press.');
        self::assertSame(['Kurs am Deich'], $this->held(), 'And each Page keeps what was written on it.');
    }

    public function testATabActsOnWhatItShowedAndOnNothingAnotherTabWroteSince(): void
    {
        $this->autosave(0, ['title' => 'Herbstfest']);
        $tab = $this->seen();
        $this->asBen(fn (): array => $this->ok('PUT', 'media/' . self::BROT . '/change-set', ['rev' => 0, 'changes' => [['field' => 'alt', 'after' => 'Ben schreibt noch']]]));
        // In another tab, on another Page that shows the same photo.
        $this->ok('PUT', 'pages/' . self::BACKSTUBE . '/change-set', ['rev' => 0, 'changes' => [['page' => self::BROT, 'field' => 'alt', 'after' => 'Noch nicht fertig']]]);

        foreach (['publish' => [], 'schedule' => ['start' => '2090-10-12T10:00', 'end' => null], 'discard' => [], 'resolve' => ['resolutions' => []]] as $verb => $more) {
            self::assertSame([409, 'stale'], $this->refused('POST', self::DRAFT . "/$verb", $tab + $more), $verb);
        }
        self::assertSame([409, 'stale'], $this->refused('PUT', self::DRAFT, $tab + ['changes' => [['field' => 'title', 'before' => 'Brotbackkurs', 'after' => 'Herbstfest am Deich']]]), 'Nor does it save on without a look.');

        self::assertSame(['Brotbackkurs', 'Ein Laib Brot'], [$this->live('title'), $this->described()]);
        self::assertSame(['Herbstfest', 'Noch nicht fertig'], $this->held(), 'The answer shows the tab what is new.');
        self::assertSame(['Ben schreibt noch'], $this->asBen(fn (): array => array_column($this->changesOn(self::BROT), 'after')));
        self::assertSame([], $this->rows($this->ok('GET', 'scheduled')['scheduled']));

        $this->ok('POST', self::DRAFT . '/publish', $this->seen());
        self::assertSame(['Herbstfest', 'Noch nicht fertig'], [$this->live('title'), $this->described()], 'Pressed again with all of it in view, all of it goes.');
    }

    public function testWhatGoesOnlineIsWhatTheFormHoldsWhateverThePanelHeardOf(): void
    {
        $this->autosave(0, ['title' => 'Herbstfest']);
        $form = [['field' => 'title', 'before' => 'Brotbackkurs', 'after' => 'Herbstfest']];
        // On another Page that shows the photo, the person begins a description. This tab hears of that draft, as in the answer to a save of its own, and shows nothing of it.
        $this->ok('PUT', 'pages/' . self::BACKSTUBE . '/change-set', ['rev' => 0, 'changes' => [['page' => self::BROT, 'field' => 'alt', 'after' => 'Noch nicht fertig']]]);
        $heard = $this->seen();

        foreach (['publish' => [], 'schedule' => ['start' => '2090-10-12T10:00', 'end' => null], 'discard' => []] as $verb => $more) {
            self::assertSame([409, 'stale'], $this->refused('POST', self::DRAFT . "/$verb", $heard + $more + ['changes' => $form]), "$verb: the form holds the title alone.");
        }
        $other = [...$form, ['page' => self::BROT, 'field' => 'alt', 'before' => 'Ein Laib Brot', 'after' => 'Etwas anderes']];
        self::assertSame([409, 'stale'], $this->refused('POST', self::DRAFT . '/publish', $heard + ['changes' => $other]), 'Nor do other words at the same place count.');
        self::assertSame(['Brotbackkurs', 'Ein Laib Brot'], [$this->live('title'), $this->described()]);

        $shown = [...$form, ['page' => self::BROT, 'field' => 'alt', 'before' => 'Ein Laib Brot', 'after' => 'Noch nicht fertig']];
        $this->ok('POST', self::DRAFT . '/publish', ['changeSet' => $heard['changeSet'], 'rev' => $heard['rev'], 'changes' => $shown]);
        self::assertSame(['Herbstfest', 'Noch nicht fertig'], [$this->live('title'), $this->described()], 'With the same words on the form, they go.');

        // A draft of the Page that is about its photo alone goes by the list too, though the tab names that very draft.
        $this->describesThePhoto('Nur das Foto');
        self::assertSame([409, 'stale'], $this->refused('POST', self::DRAFT . '/publish', $this->seen() + ['changes' => []]));
        self::assertSame('Noch nicht fertig', $this->described());
    }

    public function testALinkToShowSomeoneIsThePagesForListingEndingAndOpeningAlike(): void
    {
        $this->describesThePhoto('Bitte Korrektur lesen');
        $link = self::at($this->ok201('POST', 'pages/' . self::KURS . '/preview-links', null), 'link');
        self::assertIsArray($link);
        $path = (string) parse_url(self::text($link['url']), PHP_URL_PATH);
        $links = fn (): array => array_column($this->rows($this->ok('GET', 'pages/' . self::KURS . '/preview-links')['links']), 'id');
        // The person chooses another photo, so the draft the link was made of is no part of the Page's any more.
        $this->ok('PUT', self::DRAFT, $this->seen() + ['changes' => [['field' => 'bild', 'after' => $this->newPhoto(640)]]]);
        self::assertSame(['bild'], array_column($this->changesOn(self::KURS), 'field'));

        self::assertSame([[$link['id']], 303], [$links(), $this->request('GET', $path)['status']], 'It is listed and opens while the Page has a draft.');
        self::assertSame(200, $this->api('DELETE', 'pages/' . self::KURS . '/preview-links/' . self::text($link['id']))['status']);
        self::assertSame([[], 404], [$links(), $this->request('GET', $path)['status']], 'Ended, it is over for whoever has it.');
    }

    public function testAnAutosaveStillOnItsWayExcusesWhatItWroteAndNothingElse(): void
    {
        $this->autosave(0, ['title' => 'Konzert']);
        $tab = $this->seen();
        $onItsWay = [['field' => 'title', 'before' => 'Brotbackkurs', 'after' => 'Konzert am Freitag']];
        $this->ok('PUT', self::DRAFT, $tab + ['changes' => $onItsWay]);
        // Before its answer is back, the person corrects the photo's description in another tab.
        $this->ok('PUT', 'pages/' . self::BACKSTUBE . '/change-set', ['rev' => 0, 'changes' => [['page' => self::BROT, 'field' => 'alt', 'after' => 'Die letzte Korrektur']]]);

        $next = [...$onItsWay, ['page' => self::BROT, 'field' => 'alt', 'before' => 'Ein Laib Brot', 'after' => 'Aus dem alten Tab']];
        self::assertSame([409, 'stale'], $this->refused('PUT', self::DRAFT, $tab + ['inFlight' => $onItsWay, 'changes' => $next]));
        self::assertSame(['Konzert am Freitag', 'Die letzte Korrektur'], $this->held());

        $this->ok('POST', 'pages/' . self::BACKSTUBE . '/change-set/discard', $this->seen(self::BACKSTUBE));
        self::assertSame(200, $this->api('PUT', self::DRAFT, $tab + ['inFlight' => $onItsWay, 'changes' => [['field' => 'title', 'before' => 'Brotbackkurs', 'after' => 'Konzert am Samstag']]])['status'], 'On top of its own save alone, it is taken.');
    }

    public function testAPressIsTakenForADayAndMakesOneThingUnderItsId(): void
    {
        $change = ['changes' => [['file' => self::BROT, 'field' => 'alt', 'before' => 'Ein Laib Brot', 'after' => 'Ein dunkler Laib']]];
        self::assertSame(400, $this->api('POST', 'media/details', ['as' => 'abc'] + $change)['status']);
        // An ID says when it was made. This one is of December 2024.
        self::assertSame([409, 'pressAgain'], $this->refused('POST', 'media/details', ['as' => 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y02'] + $change));
        self::assertSame('Ein Laib Brot', $this->described());

        $press = $this->press();
        $plan = ['as' => $press, 'start' => '2090-10-12T10:00', 'end' => null];
        $this->ok('POST', 'pages/' . self::KURS . '/offline', $plan);
        self::assertSame(409, $this->api('POST', 'media/details', ['as' => $press] + $change)['status'], 'A plan waits under that ID.');
        self::assertSame([[$press], 'Ein Laib Brot'], [array_column($this->rows($this->ok('GET', 'scheduled')['scheduled']), 'id'), $this->described()]);

        $press = $this->press();
        $this->ok('POST', 'media/details', ['as' => $press] + $change);
        self::assertSame(409, $this->api('POST', 'pages/' . self::KURS . '/offline', ['as' => $press] + $plan)['status'], 'A description went online under that one.');
        self::assertCount(1, $this->rows($this->ok('GET', 'scheduled')['scheduled']));
    }

    /** @return array{changeSet: mixed, rev: mixed, with: object} all that a tab which opens the record now has seen of the person's draft of it */
    private function seen(string $record = self::KURS): array
    {
        $set = $this->ok('GET', (str_starts_with($record, 'md_') ? 'media/' : 'pages/') . $record)['changeSet'];
        self::assertIsArray($set);
        self::assertIsArray($set['with']);

        return ['changeSet' => $set['id'], 'rev' => $set['rev'], 'with' => (object) $set['with']];
    }

    /**
     * Puts a draft of Anna's into `pending/` as the release before wrote it: one set for all a person changed on a Page.
     *
     * @param array<string, string> $more
     * @param list<array<string, mixed>> $changes
     */
    private function writesAsBefore(string $id, string $savedAt, array $more, array $changes): void
    {
        // Asked before the first of them is written, since any request of a person gives every draft one record.
        $author = $this->author ??= 'user:' . self::text(self::at($this->ok('GET', 'session'), 'account', 'id'));
        file_put_contents("$this->site/content/.changes/pending/$id.json", (string) json_encode(['id' => $id, 'status' => 'editing', 'rev' => 3, 'baseSeq' => 0, 'format' => 2, 'author' => $author, 'createdAt' => '2026-12-01T10:00:00Z', 'updatedAt' => $savedAt, 'changes' => $changes] + $more));
    }

    private function draft(): string
    {
        $set = $this->ok('GET', 'pages/' . self::KURS)['changeSet'];
        self::assertIsArray($set);
        self::assertIsString($set['id']);

        return $set['id'];
    }

    /**
     * The changes that put the Sections $before in the order $to, with each that is new there.
     *
     * @param list<string> $before
     * @param list<string> $to
     * @return list<array<string, mixed>>
     */
    private static function arranged(array $before, array $to): array
    {
        $changes = [['field' => 'inhalt/$order', 'before' => $before, 'after' => $to]];
        foreach (array_diff($to, $before) as $id) {
            $changes[] = ['field' => "inhalt/$id", 'before' => null, 'after' => ['id' => $id, 'type' => 'hero', 'variant' => 'schlicht', 'tone' => 'hell', 'fields' => ['titel' => "Neu $id", 'bild' => null]]];
        }

        return $changes;
    }

    /**
     * @param int<1, max> $width
     * @param int<1, max> $height
     */
    private function replacesThePhoto(string $name, int $width, int $height): void
    {
        $sent = $this->request('PUT', '/panel/api/media/' . self::BROT . '/file', ['Cookie' => $this->anna['cookie'], 'X-Leporello-Csrf' => $this->anna['csrf'], 'Content-Type' => 'application/octet-stream', 'X-Leporello-File-Name' => $name], self::photo($width, $height));
        self::assertSame(201, $sent['status'], $sent['body']);
    }

    /**
     * @phpstan-impure
     * @return mixed what the version is called that the draft of the price list chose
     */
    private function chosen(): mixed
    {
        $next = $this->ok('GET', 'media/' . self::PREISLISTE)['next'];

        return is_array($next) ? $next['called'] : null;
    }

    private function describesThePhoto(string $text): string
    {
        $this->ok('PUT', self::DRAFT, ['rev' => 0, 'changes' => [['page' => self::BROT, 'field' => 'alt', 'after' => $text]]]);

        return $this->draft();
    }

    private function described(string $photo = self::BROT): mixed
    {
        $fields = self::decode($this->read("media/$photo/media.json"))['fields'];
        self::assertIsArray($fields);

        return $fields['alt'];
    }

    /** @return string the ID of a new photo in the library */
    private function newPhoto(int $width): string
    {
        $sent = $this->request('PUT', '/panel/api/media', ['Cookie' => $this->anna['cookie'], 'X-Leporello-Csrf' => $this->anna['csrf'], 'Content-Type' => 'application/octet-stream', 'X-Leporello-File-Name' => "$width.jpg"], self::photo(max(1, $width), 400));
        self::assertSame(201, $sent['status'], $sent['body']);

        return self::text(self::at(self::body($sent), 'media', 'id'));
    }

    /** @return array{status: int, headers: array<string, string>, body: string} the answer to a new version of the price list, sent under the key $key */
    private function sends(string $key, string $name): array
    {
        return $this->request('PUT', '/panel/api/media/' . self::PREISLISTE . '/file', ['Cookie' => $this->anna['cookie'], 'X-Leporello-Csrf' => $this->anna['csrf'], 'Content-Type' => 'application/octet-stream', 'X-Leporello-File-Name' => "$name.pdf", 'X-Leporello-Upload' => $key], self::textPdf([$name]));
    }

    /** @return array{int, mixed} the status and the code of an answer that refuses */
    private function refused(string $method, string $path, mixed $body): array
    {
        $answer = $this->api($method, $path, $body);

        return [$answer['status'], self::body($answer)['code'] ?? null];
    }

    /** @return array<mixed> the answer, once it is a 201 */
    private function ok201(string $method, string $path, mixed $body): array
    {
        $answer = $this->api($method, $path, $body);
        self::assertSame(201, $answer['status'], "$path: {$answer['body']}");

        return self::body($answer);
    }

    private static function text(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }

    private static function at(mixed $value, string|int ...$path): mixed
    {
        foreach ($path as $step) {
            $value = is_array($value) ? $value[$step] ?? null : null;
        }

        return $value;
    }

    /** @return list<array<mixed>> what the person's draft of $record holds */
    private function changesOn(string $record): array
    {
        $set = $this->ok('GET', (str_starts_with($record, 'md_') ? 'media/' : 'pages/') . $record)['changeSet'];

        return is_array($set) ? $this->rows($set['changes']) : [];
    }

    /** @return list<mixed> the values in the person's draft of the Page */
    private function held(): array
    {
        return array_column($this->changesOn(self::KURS), 'after');
    }

    /** @return list<mixed> the record of each draft the team has */
    private function drafted(): array
    {
        return array_column($this->rows($this->ok('GET', 'pages')['drafts']), 'record');
    }

    /**
     * Sends a request to a server that dies at its write $point.
     *
     * @param \Closure(): array<mixed> $send
     * @return bool whether it died
     */
    private function dyingAt(int $point, \Closure $send): bool
    {
        $this->restartServer(['LEPORELLO_TEST_CRASH_AT' => (string) $point]);
        try {
            $send();
            $died = false;
        } catch (AssertionFailedError $e) {
            self::assertStringContainsString('killed by signal 9', $e->getMessage());
            $died = true;
        }
        $this->restartServer([]);

        return $died;
    }

    /**
     * @template T
     * @param \Closure(): T $does
     * @return T
     */
    private function asBen(\Closure $does): mixed
    {
        [$anna, $this->anna] = [$this->anna, $this->ben];
        try {
            return $does();
        } finally {
            $this->anna = $anna;
        }
    }

    /** @return array<mixed> the answer, once it is a 200 */
    private function ok(string $method, string $path, mixed $body = null): array
    {
        $answer = $this->api($method, $path, $body);
        self::assertSame(200, $answer['status'], "$path: {$answer['body']}");

        return self::body($answer);
    }

    /** @return list<array<mixed>> */
    private function rows(mixed $value): array
    {
        self::assertIsArray($value);

        return array_values(array_map(static function (mixed $row): array {
            self::assertIsArray($row);

            return $row;
        }, $value));
    }
}
