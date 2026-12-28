<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;

/**
 * Seam 2: nobody loses what they saved. A draft keeps the record it is about whatever is left in it, an undoing is of the
 * record it was asked from, what belongs together happens together, and a request sent twice counts once.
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

    public function testADraftThatOnlyDescribesAPhotoIsOneOfItsPageWhereverItGoes(): void
    {
        $id = $this->describesThePhoto('Ein dunkler Laib');

        self::assertSame([self::KURS], $this->drafted(), 'The team sees it at its Page.');

        $this->ok('POST', self::DRAFT . '/discard', ['rev' => 1]);
        self::assertSame([self::KURS], array_column($this->rows($this->ok('GET', 'trash')['drafts']), 'record'));
        $this->ok('POST', self::DRAFT . '/restore', ['id' => $id]);
        self::assertSame(['Ein dunkler Laib'], $this->held());

        $this->ok('POST', self::DRAFT . '/schedule', ['rev' => 2, 'start' => '2090-12-20T10:00', 'end' => null]);
        self::assertSame(self::KURS, $this->ok('POST', "scheduled/$id/draft")['record']);
        self::assertSame(['Ein dunkler Laib'], $this->held());

        self::assertSame(self::KURS, $this->asBen(fn (): mixed => $this->ok('POST', "drafts/$id/take")['record']));
        self::assertSame(['Ein dunkler Laib'], $this->asBen(fn (): array => $this->held()));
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
        self::assertNotNull($this->ok('GET', 'pages/' . self::KURS)['revert'], 'The one asked for on the Page waits on.');
        $this->ok('POST', 'pages/' . self::KURS . '/revert/cancel', ['id' => $id]);
        self::assertSame([], $this->pendingFiles());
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
        $send = fn (string $key, string $name): array => $this->request('PUT', '/panel/api/media/' . self::PREISLISTE . '/file', ['Cookie' => $this->anna['cookie'], 'X-Leporello-Csrf' => $this->anna['csrf'], 'Content-Type' => 'application/octet-stream', 'X-Leporello-File-Name' => "$name.pdf", 'X-Leporello-Upload' => $key], self::textPdf([$name]));
        [$old, $new, $dying] = ['01JFQA0HER0000000000000001', '01JFQA0HER0000000000000002', '01JFQA0HER0000000000000003'];
        $first = $send($old, 'Alt');
        self::assertSame(201, $first['status'], $first['body']);
        self::assertSame(201, $send($new, 'Neu')['status']);

        $again = $send($old, 'Alt');

        self::assertSame([$first['status'], $first['body']], [$again['status'], $again['body']], 'It gets the answer it had.');
        self::assertSame('Neu.pdf', $this->chosen());

        // One that chose its version and died before it could say so, and another after it.
        for ($point = 1, $done = false; !$done && $point < 12; $point++) {
            $died = $this->dyingAt($point, fn (): array => $send($dying, 'Sterbend'));
            $done = $this->chosen() === 'Sterbend.pdf';
            self::assertTrue($died || $done);
        }
        self::assertTrue($done);
        self::assertSame(201, $send('01JFQA0HER0000000000000004', 'Danach')['status']);
        self::assertSame(201, $send($dying, 'Sterbend')['status']);
        self::assertSame('Danach.pdf', $this->chosen());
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

        $this->autosave(0, ['title' => 'Kurs am Hafen']);
        $this->id = $this->draft();
        $drop = fn (): array => $this->ok('POST', self::DRAFT . '/discard', ['changeSet' => $this->id, 'rev' => 1]);
        self::assertSame($drop(), $drop());
        $restore = fn (): array => $this->ok('POST', self::DRAFT . '/restore', ['id' => $this->id]);
        self::assertSame($restore(), $restore());

        $plan = fn (): array => $this->ok('POST', self::DRAFT . '/schedule', ['changeSet' => $this->id, 'rev' => 2, 'start' => '2090-12-20T10:00', 'end' => null]);
        self::assertSame($plan(), $plan());
        $back = fn (): array => $this->ok('POST', "scheduled/$this->id/draft");
        self::assertSame($back(), $back());
        self::assertSame(['Kurs am Hafen'], $this->held());

        $describe = fn (): array => $this->ok('POST', 'media/details', ['changes' => [['file' => self::BROT, 'field' => 'alt', 'before' => 'Ein Laib Brot', 'after' => 'Ein dunkler Laib']]]);
        self::assertSame($describe()['id'], $describe()['id']);
        self::assertNotNull($this->logEntry(2));
        self::assertNull($this->logEntry(3), 'Each went online once.');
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

    private function described(): mixed
    {
        $fields = self::decode($this->read('media/' . self::BROT . '/media.json'))['fields'];
        self::assertIsArray($fields);

        return $fields['alt'];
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
