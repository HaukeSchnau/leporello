<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Seam 2: Anna and Ben each have something open on the same Page. Each sees the other's, takes it over, and nothing of it is lost. */
final class TeamDraftsTest extends TestCase
{
    use Editors;
    use FirstAdmin;
    use PanelClient;
    use PublishedSets;
    use SecondFactorLogin;
    use TestImages;
    use Webspace {
        setUp as private setUpWebspace;
    }

    private const string BEN = 'ben.otto@backstube-moewe.test';
    private const string BENS_PASSWORD = 'Roggen und Dinkel 42';
    private const string BACKSTUBE = 'pg_01JFQ9ABSCHN1TTE0000000000';

    /** @var array{cookie: string, csrf: string} */
    private array $ben;

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->createFirstAdmin(self::EMAIL, self::PASSWORD);
        $this->anna = $this->logIn();
        $this->createEditor($this->anna, self::BEN, self::BENS_PASSWORD);
        $login = $this->request('POST', '/panel/api/login', ['Content-Type' => 'application/json'], (string) json_encode(['email' => self::BEN, 'password' => self::BENS_PASSWORD]));
        self::assertSame(200, $login['status'], $login['body']);
        $this->ben = ['cookie' => explode(';', $login['headers']['set-cookie'])[0], 'csrf' => self::string(self::decode($login['body'])['csrf'])];
    }

    public function testWhoSeesADraftWithoutALinkIsEveryoneElseWhoCanLogIn(): void
    {
        self::assertSame(['ben.otto@backstube-moewe.test'], self::body($this->api('GET', 'pages/' . self::KURS . '/preview-links'))['team']);
        self::assertSame(['anna@backstube-moewe.test'], self::body($this->asBen(fn (): array => $this->api('GET', 'pages/' . self::KURS . '/preview-links')))['team']);
    }

    public function testThePanelKnowsWhetherThereIsAnyoneElse(): void
    {
        self::assertTrue(self::body($this->api('GET', 'pages'))['team']);

        $ben = self::string(array_column(self::rows(self::body($this->api('GET', 'accounts'))['accounts']), 'id', 'email')[self::BEN] ?? null);
        self::assertSame(200, $this->api('POST', "accounts/$ben/disable")['status']);

        self::assertFalse(self::body($this->api('GET', 'pages'))['team']);
    }

    public function testAColleaguesDraftSaysWhoseItIsAndWhatItWouldChange(): void
    {
        $this->asBen(fn () => $this->save(self::KURS, 0, ['title' => 'Kurs am Hafen']));

        $other = $this->others(self::KURS)[0];

        self::assertSame(['ben.otto@backstube-moewe.test', false, 1, ['Titel: „Kurs am Hafen“ statt „Brotbackkurs“'], true], [$other['by'], $other['mine'], $other['changes'], $other['what'], $other['writing']]);
        self::assertSame([], $this->asBen(fn (): array => $this->others(self::KURS)), 'One\'s own draft is no colleague\'s.');
        self::assertStringContainsString('Kurs am Hafen', $this->api('GET', "drafts/{$this->id($other)}/preview")['body']);
        self::assertStringNotContainsString('Kurs am Hafen', $this->api('GET', "drafts/{$this->id($other)}/online")['body']);
        self::assertSame($other, self::map(self::body($this->api('GET', "drafts/{$this->id($other)}"))['draft']));
        self::assertSame(401, $this->request('GET', "/panel/api/drafts/{$this->id($other)}")['status']);
    }

    public function testSomeoneWhoSavedAMomentAgoIsWritingAndLaterIsNot(): void
    {
        $this->asBen(fn () => $this->save(self::KURS, 0, ['raum' => 'Keller']));
        self::assertTrue($this->others(self::KURS)[0]['writing']);
        self::assertSame([['by' => self::BEN, 'record' => self::KURS, 'title' => 'Brotbackkurs']], self::body($this->api('GET', 'writing'))['writing']);
        self::assertSame([], self::body($this->asBen(fn (): array => $this->api('GET', 'writing')))['writing'], 'Who else, that is.');

        $this->ageDrafts('-4 minutes');

        self::assertSame([], self::body($this->api('GET', 'writing'))['writing']);

        self::assertFalse($this->others(self::KURS)[0]['writing']);
        self::assertSame(['ben.otto@backstube-moewe.test', false], array_values(array_intersect_key(self::rows(self::body($this->api('GET', 'pages'))['drafts'])[0], ['by' => true, 'writing' => true])));
    }

    public function testTakingADraftOverMovesItAndTellsItsAuthor(): void
    {
        $this->asBen(fn () => $this->save(self::KURS, 0, ['raum' => 'Keller', 'title' => 'Kurs am Hafen']));
        $theirs = $this->id($this->others(self::KURS)[0]);
        $link = self::string(self::map(self::body($this->asBen(fn (): array => $this->api('POST', 'pages/' . self::KURS . '/preview-links')))['link'])['url']);

        $taken = $this->take($theirs);

        self::assertSame(['record' => self::KURS, 'by' => 'ben.otto@backstube-moewe.test', 'left' => []], $taken);
        self::assertSame(['raum' => 'Keller', 'title' => 'Kurs am Hafen'], $this->draft(self::KURS));
        self::assertSame([], $this->others(self::KURS));
        self::assertSame(303, $this->get((string) parse_url($link, PHP_URL_PATH))['status'], 'A link Ben sent goes on showing the draft.');
        $this->asBen(function () use ($theirs): void {
            self::assertNull($this->draft(self::KURS));
            self::assertSame('anna@backstube-moewe.test', $this->others(self::KURS)[0]['by']);
            $told = self::rows(self::body($this->api('GET', 'pages'))['discarded'])[0];
            self::assertSame([$theirs, self::KURS, 'anna@backstube-moewe.test'], [$told['id'], $told['page'], $told['by']]);
            self::assertSame('anna@backstube-moewe.test', self::body($this->api('GET', 'pages/' . self::KURS . "/change-set?seen=$theirs"))['takenBy'], 'So does a tab Ben still has open.');
        });

        $this->publish(self::KURS, 1);

        self::assertSame(['Keller', 'Kurs am Hafen'], [$this->live('raum'), $this->live('title')]);
        self::assertSame($taken, $this->take($theirs), 'Asked again, it is told the same, also once it is online.');
    }

    public function testTheHistoryNamesWhoWroteATakenDraftAndWhoPutItOnline(): void
    {
        $this->asBen(fn () => $this->save(self::KURS, 0, ['title' => 'Kurs am Hafen']));
        $this->take($this->id($this->others(self::KURS)[0]));
        $saved = $this->api('PUT', 'pages/' . self::KURS . '/change-set', ['changeSet' => $this->setOf('pages/' . self::KURS), 'rev' => 1, 'changes' => [['field' => 'title', 'after' => 'Kurs am Hafen'], ['field' => 'raum', 'after' => 'Keller']]]);
        self::assertSame(200, $saved['status'], $saved['body']);

        $this->publish(self::KURS, 2);

        $entry = self::rows(self::body($this->api('GET', 'history'))['history'])[0];
        self::assertSame(['anna@backstube-moewe.test', 'ben.otto@backstube-moewe.test'], [self::map($entry['who'])['name'], self::map($entry['wrote'])['name']]);
        $version = self::rows(self::body($this->api('GET', 'pages/' . self::KURS . '/history'))['versions'])[0];
        self::assertSame(['anna@backstube-moewe.test', 'ben.otto@backstube-moewe.test'], [self::map($version['who'])['name'], self::map($version['wrote'])['name']]);
        foreach ([$entry['who'], $entry['wrote']] as $person) {
            self::assertSame([$entry['seq']], array_column(self::rows(self::body($this->api('GET', 'history?who=' . self::string(self::map($person)['id'])))['history']), 'seq'), 'Both find it under their name.');
        }
    }

    public function testADraftThatTookInAColleaguesNamesThemTooAlsoWhenItGoesOnlineLater(): void
    {
        $this->save(self::KURS, 0, ['title' => 'Kurs am Deich']);
        $this->asBen(fn () => $this->save(self::KURS, 0, ['raum' => 'Keller']));
        $this->take($this->id($this->others(self::KURS)[0]));
        $scheduled = $this->api('POST', 'pages/' . self::KURS . '/change-set/schedule', ['changeSet' => $this->setOf('pages/' . self::KURS), 'rev' => 2, 'start' => date('Y-m-d\TH:i', time() + 7 * 86400), 'end' => null]);
        self::assertSame(200, $scheduled['status'], $scheduled['body']);
        $back = $this->api('POST', 'scheduled/' . self::string(self::body($scheduled)['id']) . '/draft');
        self::assertSame(200, $back['status'], $back['body']);

        $this->publish(self::KURS, 3);

        $entry = self::rows(self::body($this->api('GET', 'history'))['history'])[0];
        self::assertSame(['anna@backstube-moewe.test', 'ben.otto@backstube-moewe.test'], [self::map($entry['who'])['name'], self::map($entry['wrote'])['name']]);
    }

    public function testWhatIsTypedAfterATakeoverIsRefusedAsStaleAndNamesWhoTookIt(): void
    {
        $this->asBen(fn () => $this->save(self::KURS, 0, ['raum' => 'Keller']));
        $theirs = $this->id($this->others(self::KURS)[0]);
        $this->take($theirs);

        $late = $this->asBen(fn (): array => $this->api('PUT', 'pages/' . self::KURS . '/change-set', ['changeSet' => $theirs, 'rev' => 1, 'changes' => [['field' => 'raum', 'before' => 'Backstube', 'after' => 'Keller links']]]));

        self::assertSame([409, 'stale', 'anna@backstube-moewe.test'], [$late['status'], self::body($late)['code'], self::body($late)['takenBy']]);
        self::assertSame(['raum' => 'Keller'], $this->draft(self::KURS));
        $this->asBen(fn () => $this->save(self::KURS, 0, ['raum' => 'Keller links']));
        self::assertSame(['Raum: „Keller links“ statt „Backstube“'], $this->others(self::KURS)[0]['what'], 'Ben can go on with a draft of his own.');
    }

    public function testBackAndForthADraftIsAlwaysSomeones(): void
    {
        $this->asBen(fn () => $this->save(self::KURS, 0, ['raum' => 'Keller']));
        $this->take($this->id($this->others(self::KURS)[0]));

        $this->asBen(fn (): array => $this->take($this->id($this->others(self::KURS)[0])));

        self::assertNull($this->draft(self::KURS));
        self::assertSame(['raum' => 'Keller'], $this->asBen(fn (): ?array => $this->draft(self::KURS)));
    }

    public function testADraftOfOnesOwnTakesInWhatTheOtherChangesElsewhere(): void
    {
        $this->save(self::KURS, 0, ['title' => 'Kurs am Deich', 'plaetze' => 8]);
        $this->asBen(fn () => $this->save(self::KURS, 0, ['raum' => 'Keller', 'title' => 'Kurs am Hafen', 'plaetze' => 8]));

        $taken = $this->take($this->id($this->others(self::KURS)[0]));

        self::assertSame(['Titel: „Kurs am Hafen“ statt „Brotbackkurs“'], $taken['left'], 'Both changed the title, so Ben keeps his; both want 8 places, so nothing is left of that.');
        self::assertEquals(['title' => 'Kurs am Deich', 'plaetze' => 8, 'raum' => 'Keller'], $this->draft(self::KURS));
        self::assertSame(['title' => 'Kurs am Hafen'], $this->asBen(fn (): ?array => $this->draft(self::KURS)));

        $this->publish(self::KURS, 2);
        $moved = $this->asBen(fn (): array => self::rows(self::map(self::body($this->api('GET', 'pages/' . self::KURS))['changeSet'])['moved']));
        self::assertSame([['field' => 'title', 'now' => 'Kurs am Deich']], $moved, 'Ben decides, as after any Publish of a colleague.');
    }

    public function testWhereBothChangedTheSameNothingMoves(): void
    {
        $this->save(self::KURS, 0, ['title' => 'Kurs am Deich']);
        $this->asBen(fn () => $this->save(self::KURS, 0, ['title' => 'Kurs am Hafen']));
        $before = $this->pendingFiles();

        $answer = $this->api('POST', "drafts/{$this->id($this->others(self::KURS)[0])}/take");

        self::assertSame([409, 'same'], [$answer['status'], self::body($answer)['code']]);
        self::assertSame($before, $this->pendingFiles());
        self::assertSame(['title' => 'Kurs am Hafen'], $this->asBen(fn (): ?array => $this->draft(self::KURS)));
    }

    public function testTwoDraftsThatMakeNoSoundPageStayApart(): void
    {
        $schema = str_replace("Date::make('ende', 'Ende')", "Date::make('ende', 'Ende')->after('start')", (string) file_get_contents("{$this->release()}/site/schema.php"), $count);
        self::assertSame(1, $count);
        file_put_contents("{$this->release()}/site/schema.php", $schema);
        $this->save(self::KURS, 0, ['start' => '2027-03-10T10:00']);
        $this->asBen(fn () => $this->save(self::KURS, 0, ['ende' => '2027-02-20']));

        $answer = $this->api('POST', "drafts/{$this->id($this->others(self::KURS)[0])}/take");

        self::assertSame([409, 'unfit'], [$answer['status'], self::body($answer)['code']], $answer['body']);
        self::assertSame(['ende' => '2027-02-20'], $this->asBen(fn (): ?array => $this->draft(self::KURS)));
    }

    public function testSectionsBothAddedStandInOnePageAndAChangeInARemovedOneStaysBehind(): void
    {
        $zeiten = 'inhalt/se_01JFQA0ZTS0000000000000000';
        $order = ['se_01JFQA0HER0000000000000000', 'se_01JFQA0ZTS0000000000000000', 'se_01JFQA0TXT0000000000000000'];
        $new = static fn (string $id, string $titel): array => ['id' => $id, 'type' => 'hero', 'variant' => 'schlicht', 'tone' => 'hell', 'fields' => ['titel' => $titel, 'bild' => null]];
        [$mine, $theirs] = ['se_01JFQANEWA0000000000000000', 'se_01JFQANEWB0000000000000000'];
        $page = self::decode($this->read('content/backstube/page.json'));
        $section = self::rows(self::map($page['fields'])['inhalt'])[1];
        $this->saveChanges(self::BACKSTUBE, [
            ['field' => "inhalt/$mine", 'before' => null, 'after' => $new($mine, 'Von Anna')],
            ['field' => $zeiten, 'before' => $section, 'after' => null],
            ['field' => 'inhalt/$order', 'before' => $order, 'after' => [$mine, $order[0], $order[2]]],
        ]);
        $this->asBen(fn () => $this->saveChanges(self::BACKSTUBE, [
            ['field' => "inhalt/$theirs", 'before' => null, 'after' => $new($theirs, 'Von Ben')],
            ['field' => 'inhalt/$order', 'before' => $order, 'after' => [$order[0], $theirs, $order[1], $order[2]]],
            ['field' => "$zeiten/titel", 'before' => 'Öffnungszeiten', 'after' => 'Wann wir da sind'],
        ]));

        $taken = $this->take($this->id($this->others(self::BACKSTUBE)[0]));

        self::assertSame(['Überschrift im Abschnitt „Öffnungszeiten“: „Wann wir da sind“ statt „Öffnungszeiten“'], $taken['left']);
        $this->publish(self::BACKSTUBE, 2);
        $live = self::rows(self::map(self::decode($this->read('content/backstube/page.json'))['fields'])['inhalt']);
        self::assertSame([$mine, $order[0], $theirs, $order[2]], array_column($live, 'id'));
    }

    public function testAColleaguesNewPageCanBeReadAndTakenOver(): void
    {
        $page = self::string($this->asBen(fn (): mixed => self::body($this->api('POST', 'pages', ['template' => 'seite', 'path' => 'hoffest', 'fields' => ['title' => 'Hoffest']]))['id']));
        self::assertSame(404, $this->api('GET', "pages/$page")['status']);
        $draft = self::rows(self::body($this->api('GET', 'pages'))['drafts'])[0];
        self::assertSame([$page, 'seite', ['Neu, noch nie online']], [$draft['record'], $draft['created'], $draft['what']]);
        self::assertStringContainsString('Hoffest', $this->api('GET', "drafts/{$this->id($draft)}/preview")['body']);

        $this->take($this->id($draft));

        self::assertSame(200, $this->api('GET', "pages/$page")['status']);
        self::assertSame(404, $this->asBen(fn (): int => $this->api('GET', "pages/$page")['status']));
        $this->publish($page, 1);
        self::assertSame(200, $this->get('/hoffest/')['status']);
    }

    public function testADraftOfAFileIsTakenOverLikeOneOfAPage(): void
    {
        mkdir("$this->site/fotos");
        file_put_contents("$this->site/fotos/ofen.jpg", self::photo(40, 30));
        [$exitCode, $stdout] = $this->leporello(['media:import', 'fotos/ofen.jpg']);
        self::assertSame(0, $exitCode, $stdout);
        $photo = self::string(self::rows(self::body($this->api('GET', 'media'))['media'])[0]['id']);
        $this->asBen(fn (): array => $this->api('PUT', "media/$photo/change-set", ['rev' => 0, 'changes' => [['field' => 'alt', 'before' => null, 'after' => 'Der neue Ofen']]]));
        $other = self::rows(self::body($this->api('GET', "media/$photo"))['others'])[0];
        self::assertSame(['Beschreibung: „Der neue Ofen“, vorher leer'], $other['what']);

        $this->take($this->id($other));

        self::assertSame(200, $this->api('POST', "media/$photo/change-set/publish", ['changeSet' => $this->setOf("media/$photo"), 'rev' => 1])['status']);
        self::assertStringContainsString('Der neue Ofen', $this->read("media/$photo/media.json"));
    }

    public function testADraftOfAFileWithoutATitleHidesNothingOnASiteWhereNothingWasPublishedYet(): void
    {
        $photo = 'md_01JFQB00000000000000000000';
        self::assertNull(self::map(self::decode($this->read("media/$photo/media.json"))['fields'])['title']);
        $this->asBen(fn (): array => $this->api('PUT', "media/$photo/change-set", ['rev' => 0, 'changes' => [['field' => 'focus', 'before' => null, 'after' => ['x' => 20, 'y' => 10]]]]));

        foreach (['first', 'and again, with what the first left behind'] as $time) {
            $answer = $this->api('GET', 'pages');
            self::assertSame(200, $answer['status'], "$time: {$answer['body']}");
            self::assertSame(['Ausschnitt des Fotos neu gewählt'], self::rows(self::body($answer)['drafts'])[0]['what']);
        }
    }

    public function testAFileAColleagueWantsToPutInPlaceOfAnotherCanBeSeenBefore(): void
    {
        file_put_contents("$this->site/alt.jpg", self::photo(40, 30));
        file_put_contents("$this->site/neu.jpg", self::photo(80, 60));
        self::assertSame(0, $this->leporello(['media:import', 'alt.jpg'])[0]);
        $photo = self::string(self::rows(self::body($this->api('GET', 'media'))['media'])[0]['id']);
        $sent = $this->request('PUT', "/panel/api/media/$photo/file", ['Cookie' => $this->ben['cookie'], 'X-Leporello-Csrf' => $this->ben['csrf'], 'Content-Type' => 'application/octet-stream', 'X-Leporello-File-Name' => 'neu.jpg'], (string) file_get_contents("$this->site/neu.jpg"));
        self::assertSame(201, $sent['status'], $sent['body']);

        $other = self::rows(self::body($this->api('GET', "media/$photo"))['others'])[0];

        self::assertSame(['Neue Fassung der Datei'], $other['what']);
        $file = self::map($other['file']);
        self::assertSame('image/jpeg', $file['type']);
        self::assertSame(200, $this->request('GET', self::string($file['url']), ['Cookie' => $this->anna['cookie']])['status']);

        $set = self::map($this->asBen(fn (): array => self::map(self::body($this->api('GET', "media/$photo"))['changeSet'])));
        $title = ['field' => 'title', 'before' => 'alt', 'after' => 'Der Ofen'];
        $saved = $this->asBen(fn (): array => $this->api('PUT', "media/$photo/change-set", ['changeSet' => $set['id'], 'rev' => $set['rev'], 'changes' => [$title, ...self::rows($set['changes'])]]));
        self::assertSame(200, self::map($saved)['status']);
        self::assertSame(['Neue Fassung der Datei', 'Titel: „Der Ofen“ statt „alt“'], self::rows(self::body($this->api('GET', "media/$photo"))['others'])[0]['what'], 'A list has room for one line, and the file matters more.');
    }

    public function testATabHearsThatAColleaguePublishedWhatItShows(): void
    {
        $live = self::string(self::body($this->api('GET', 'pages/' . self::KURS))['live']);
        self::assertArrayNotHasKey('published', self::body($this->api('GET', 'pages/' . self::KURS . "/change-set?live=$live")));

        $this->asBen(function (): void {
            $this->save(self::KURS, 0, ['raum' => 'Keller']);
            $this->publish(self::KURS, 1);
        });

        self::assertSame('ben.otto@backstube-moewe.test', self::body($this->api('GET', 'pages/' . self::KURS . "/change-set?live=$live"))['published']);
    }

    /** @return iterable<string, array{string}> */
    public static function later(): iterable
    {
        yield 'the author is told for 30 days' => ['+29 days'];
        yield 'and then no more' => ['+31 days'];
    }

    #[DataProvider('later')]
    public function testTheRecordOfATakeoverExpires(string $later): void
    {
        $this->asBen(fn () => $this->save(self::KURS, 0, ['raum' => 'Keller']));
        $this->take($this->id($this->others(self::KURS)[0]));

        $this->restartServer(['LEPORELLO_TEST_NOW' => gmdate('Y-m-d\TH:i:s\Z', (int) strtotime($later))]);

        $told = $this->asBen(fn (): array => self::rows(self::body($this->api('GET', 'pages'))['discarded'] ?? []));
        self::assertCount($later === '+29 days' ? 1 : 0, $told);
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

    /** @param array<string, mixed> $after Field => value */
    private function save(string $page, int $rev, array $after): void
    {
        $saved = $this->api('PUT', "pages/$page/change-set", ['rev' => $rev, 'changes' => array_map(static fn (string $field, mixed $value): array => ['field' => $field, 'after' => $value], array_keys($after), $after)]);
        self::assertSame(200, $saved['status'], $saved['body']);
    }

    /** @param list<array{field: string, before: mixed, after: mixed}> $changes */
    private function saveChanges(string $page, array $changes): void
    {
        $saved = $this->api('PUT', "pages/$page/change-set", ['rev' => 0, 'changes' => $changes]);
        self::assertSame(200, $saved['status'], $saved['body']);
    }

    private function publish(string $page, int $rev): void
    {
        $published = $this->api('POST', "pages/$page/change-set/publish", ['changeSet' => $this->setOf("pages/$page"), 'rev' => $rev]);
        self::assertSame(200, $published['status'], $published['body']);
    }

    private function setOf(string $route): mixed
    {
        return self::map(self::body($this->api('GET', $route))['changeSet'])['id'];
    }

    /** @return array<mixed> the answer */
    private function take(string $id): array
    {
        $taken = $this->api('POST', "drafts/$id/take");
        self::assertSame(200, $taken['status'], $taken['body']);

        return self::body($taken);
    }

    /** @return list<array<mixed>> what colleagues have open on the Page */
    private function others(string $page): array
    {
        return self::rows(self::body($this->api('GET', "pages/$page/change-set"))['others']);
    }

    /** @return ?array<mixed> what one's own draft of the Page holds, by Field */
    private function draft(string $page): ?array
    {
        $set = self::body($this->api('GET', "pages/$page"))['changeSet'];

        return $set === null ? null : array_column(self::rows(self::map($set)['changes']), 'after', 'field');
    }

    /** Has every draft be saved last at $time instead of now. */
    private function ageDrafts(string $time): void
    {
        foreach (glob("$this->site/content/.changes/pending/*.json") ?: [] as $file) {
            $set = self::decode((string) file_get_contents($file));
            $at = gmdate('Y-m-d\TH:i:s\Z', (int) strtotime($time));
            file_put_contents($file, json_encode(['createdAt' => $at] + (isset($set['updatedAt']) ? ['updatedAt' => $at] : []) + $set, JSON_THROW_ON_ERROR));
        }
    }

    /** @param array<mixed> $draft */
    private function id(array $draft): string
    {
        return self::string($draft['id'] ?? null);
    }

    private static function string(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }

    /** @return array<mixed> */
    private static function map(mixed $value): array
    {
        self::assertIsArray($value);

        return $value;
    }

    /** @return list<array<mixed>> */
    private static function rows(mixed $value): array
    {
        return array_values(array_map(self::map(...), self::map($value)));
    }
}
