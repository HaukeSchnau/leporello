<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/** Seam 2: the versions of a Page or a file, what each held, and the page as it looked then. */
final class VersionsApiTest extends TestCase
{
    use FirstAdmin;
    use LogHistory;
    use PanelClient;
    use PublishedSets;
    use SecondFactorLogin;
    use TestImages;
    use Webspace {
        setUp as private setUpWebspace;
    }

    private const string HERO = 'se_01JFQA0HER0000000000000000';
    private const string BACKSTUBE = 'pg_01JFQ9ABSCHN1TTE0000000000';

    private string $annaId;

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->annaId = $this->createFirstAdmin(self::EMAIL, self::PASSWORD);
        $this->anna = $this->logIn();
    }

    public function testEachVersionHoldsThePageAsItWasAfterThatEntry(): void
    {
        $this->publishAsAnna(['title' => 'Erste', 'raum' => 'Keller']);
        $this->publishSet('user:x', [[self::KURS, 'title', 'Erste', 'Zweite'], [self::KURS, 'title', null, (object) ['value' => 'Second', 'source' => 'abc'], 'en']]);

        $list = $this->answered('pages/' . self::KURS . '/history');

        self::assertSame([2, 1, 0], array_column(self::rows($list['versions']), 'seq'));
        self::assertSame([['Titel: „Zweite“ statt „Erste“', 'Titel auf Englisch: „Second“, vorher leer'], ['Titel: „Erste“ statt „Brotbackkurs“', 'Raum: „Keller“ statt „Backstube“'], ['Stand davor']], array_column(self::rows($list['versions']), 'what'));
        self::assertSame([['id' => $this->annaId, 'name' => 'anna@backstube-moewe.test'], null], [self::rows($list['versions'])[1]['who'], self::rows($list['versions'])[2]['who']]);
        self::assertFalse($list['more']);
        self::assertSame(['Zweite', 'Keller'], [$this->was(2)['title'], $this->was(2)['raum']]);
        self::assertSame(['Erste', 'Keller'], [$this->was(1)['title'], $this->was(1)['raum']]);
        self::assertSame(['Brotbackkurs', 'Backstube'], [$this->was(0)['title'], $this->was(0)['raum']], 'What was there before the log began can come back too.');
        self::assertSame(['Titel: „Erste“ statt „Zweite“', 'Titel auf Englisch: jetzt leer, vorher „Second“'], $this->answered('pages/' . self::KURS . '/history/1')['what'], 'What bringing it back would change online.');
        self::assertStringContainsString('Erste</h1>', $this->shown(self::KURS, 1));
        self::assertStringNotContainsString('Zweite', $this->shown(self::KURS, 1));
    }

    public function testASectionThatIsGoneSinceStandsWhereItStood(): void
    {
        self::assertSame(0, $this->leporello(['adopt', '--all'])[0]);
        $page = $this->pageAsJson('content/backstube/page.json');
        $fields = $page->fields;
        self::assertInstanceOf(\stdClass::class, $fields);
        self::assertIsArray($fields->inhalt);
        [$hero, , $text] = $fields->inhalt;
        self::assertInstanceOf(\stdClass::class, $text);
        self::assertIsString($text->id);
        $new = (object) ['id' => 'se_01JFQANEW00000000000000000', 'type' => 'hero', 'variant' => 'schlicht', 'tone' => 'hell', 'fields' => (object) ['titel' => 'Neu', 'bild' => null]];
        $this->publishSet('user:x', [[self::BACKSTUBE, "inhalt/$new->id", null, $new]]);
        $this->publishSet('user:x', [[self::BACKSTUBE, "inhalt/$text->id", $text, null]]);
        $this->publishSet('user:x', [[self::BACKSTUBE, 'inhalt/' . self::HERO, $hero, null]]);

        $then = fn (int $seq): array => self::rows(self::map(self::map($this->answered('pages/' . self::BACKSTUBE . "/history/$seq")['page'])['fields'])['inhalt']);

        self::assertEquals(json_decode((string) json_encode($fields->inhalt), true), $then(1));
        self::assertSame([self::HERO, 'se_01JFQA0ZTS0000000000000000', $text->id, $new->id], array_column($then(2), 'id'));
        self::assertSame([self::HERO, 'se_01JFQA0ZTS0000000000000000', $new->id], array_column($then(3), 'id'));
        self::assertStringContainsString('Brot vom Hafen', $this->shown(self::BACKSTUBE, 1));
        self::assertStringNotContainsString('Brot vom Hafen', $this->shown(self::BACKSTUBE, 4));
        self::assertSame(['Neu eingespielt'], array_column(self::rows($this->answered('pages/' . self::BACKSTUBE . '/history')['versions']), 'what', 'seq')[1]);
    }

    public function testEachChangeSaysWhetherItCanBeUndoneAndUndoingItLeavesTheLaterOnes(): void
    {
        self::assertSame(0, $this->leporello(['adopt', '--all'])[0]);
        $this->publishAsAnna(['title' => 'Falsch', 'raum' => 'Keller']);
        $this->publishSet('user:x', [[self::KURS, 'plaetze', 12, 8]]);
        $undo = fn (): array => array_column(self::rows($this->answered('pages/' . self::KURS . '/history')['versions']), 'undo', 'seq');
        self::assertSame([3 => 'can', 2 => 'can'], $undo(), 'The first entry took the Page over as it was found.');

        $id = self::rows($this->answered('pages/' . self::KURS . '/history')['versions'])[1]['id'];
        self::assertSame(200, $this->api('POST', 'pages/' . self::KURS . '/revert', ['id' => $id])['status']);

        self::assertSame(['Brotbackkurs', 'Backstube', 8], [$this->live('title'), $this->live('raum'), $this->live('plaetze')]);
        self::assertSame([4 => 'can', 3 => 'can', 2 => 'done'], $undo());
        self::assertSame(['Veröffentlichung zurückgenommen. Titel: „Brotbackkurs“ statt „Falsch“', 'Raum: „Backstube“ statt „Keller“'], self::rows($this->answered('pages/' . self::KURS . '/history')['versions'])[0]['what']);
    }

    public function testAnAddressAndAVisibilityOfThenAreNamedAsOther(): void
    {
        $this->publishSet('user:x', [[self::KURS, '$path', 'termine/brotbackkurs', 'termine/kurs'], [self::KURS, '$status', 'listed', 'unlisted']]);

        $before = $this->answered('pages/' . self::KURS . '/history/0');

        self::assertSame([true, true], [$before['address'], $before['status']]);
        $now = $this->answered('pages/' . self::KURS . '/history/1');
        self::assertSame([false, false], [$now['address'], $now['status']]);
    }

    public function testAPhotoDeletedSinceIsNamedAndLeftOut(): void
    {
        $photo = $this->import('sommerfest');
        $bild = 'inhalt/' . self::HERO . '/bild';
        $this->publishSet('user:x', [[self::BACKSTUBE, $bild, 'md_01JFQB00000000000000000000', $photo]]);
        $this->publishSet('user:x', [[self::BACKSTUBE, $bild, $photo, 'md_01JFQB00000000000000000000']]);
        self::assertSame(0, $this->leporello(['media:delete', $photo])[0]);

        $then = $this->answered('pages/' . self::BACKSTUBE . '/history/2');

        self::assertSame([['record' => $photo, 'title' => 'sommerfest', 'trash' => true]], $then['gone']);
        self::assertStringNotContainsString($photo, (string) json_encode($then['page']), 'A draft can hold no photo that is not there.');
        self::assertStringContainsString("/media/$photo/", $this->shown(self::BACKSTUBE, 2), 'It still looks as it did, while the bytes are kept.');
    }

    public function testNoErasedValueComesBack(): void
    {
        $this->publishAsAnna(['raum' => 'Geheimer Raum']);
        $this->publishSet('user:x', [[self::KURS, 'raum', 'Geheimer Raum', 'Keller']]);
        $this->publishSet('user:x', [[self::KURS, 'title', 'Brotbackkurs', 'Kurs']]);
        self::assertSame('Geheimer Raum', $this->was(1)['raum']);

        self::assertSame(0, $this->leporello(['redact', self::KURS, 'raum', 'Anfrage'])[0]);

        $list = $this->api('GET', 'pages/' . self::KURS . '/history');
        foreach ([$list['body'], ...array_map(fn (int $seq): string => $this->api('GET', 'pages/' . self::KURS . "/history/$seq")['body'] . $this->shown(self::KURS, $seq), [0, 1, 2, 3]), $this->read('storage/state/history.json')] as $answer) {
            self::assertStringNotContainsString('Geheimer Raum', $answer);
        }
    }

    public function testAFilesVersionsAreItsOwnAndSayWhetherItsBytesAreKept(): void
    {
        $photo = $this->import('sommerfest');
        $this->publishSet('user:x', [[$photo, 'alt', null, 'Kinder am Ofen']]);

        $list = $this->answered("media/$photo/history");

        self::assertSame([['Beschreibung: „Kinder am Ofen“, vorher leer'], ['Hochgeladen']], array_column(self::rows($list['versions']), 'what'));
        $then = $this->answered("media/$photo/history/1");
        self::assertNull(self::map(self::map($then['record'])['fields'])['alt']);
        self::assertTrue($then['kept']);
        self::assertSame(404, $this->api('GET', "media/$photo/history/0")['status'], 'It was not there before it was uploaded.');
    }

    public function testALongHistoryComesThirtyAtATimeAndFollowsTheLog(): void
    {
        $this->plantHistory(1200);

        $first = $this->answered('pages/' . self::KONTAKT_PAGE . '/history');
        self::assertSame([range(1200, 1171), true], [array_column(self::rows($first['versions']), 'seq'), $first['more']]);
        $last = $this->answered('pages/' . self::KONTAKT_PAGE . '/history?before=5');
        self::assertSame([[4, 3, 2, 1, 0], false], [array_column(self::rows($last['versions']), 'seq'), $last['more']]);

        $this->publishSet('user:x', [[self::KONTAKT_PAGE, 'title', 'Kontakt', 'Anfahrt']]);
        self::assertSame(1201, self::rows($this->answered('pages/' . self::KONTAKT_PAGE . '/history')['versions'])[0]['seq']);

        self::assertSame(0, $this->leporello(['prune', '999'])[0]);
        $kept = $this->answered('pages/' . self::KONTAKT_PAGE . '/history?before=1002');
        self::assertSame([1001, 1000, 0], array_column(self::rows($kept['versions']), 'seq'), 'What the pruned entries left is the oldest version.');
        self::assertSame([], self::rows($this->answered('pages/' . self::KURS . '/history')['versions']));
    }

    public function testVersionsFromBeforeAContentFormatStepComeInTheFormatOfToday(): void
    {
        $this->releaseWithoutSteps();
        $this->restartServer(['LEPORELLO_TEST_MIGRATIONS' => (string) getenv('LEPORELLO_TEST_MIGRATIONS')]);
        file_put_contents("$this->site/content/.changes/pending/cs_01JFQ0PVB00000000000000009.json", (string) json_encode(['id' => 'cs_01JFQ0PVB00000000000000009', 'status' => 'approved', 'format' => 1, 'author' => 'user:x', 'changes' => [['page' => self::KURS, 'field' => 'raum', 'before' => 'Backstube', 'after' => 'Keller']]]));
        self::assertSame(0, $this->leporello(['publish', 'cs_01JFQ0PVB00000000000000009'])[0]);
        $steps = ['LEPORELLO_TEST_MIGRATIONS' => __DIR__ . '/fixtures/migrations/identity'];
        [$exitCode, $stdout] = $this->leporello(['migrate'], $steps);
        self::assertSame(0, $exitCode, $stdout);
        $this->restartServer($steps);

        $list = $this->answered('pages/' . self::KURS . '/history');

        self::assertSame([['Raum: „Keller“ statt „Backstube“'], ['Stand davor']], array_column(self::rows($list['versions']), 'what'), 'A step is nobody\'s change.');
        self::assertSame([$this->siteFormat(), 'Backstube'], [self::map($this->answered('pages/' . self::KURS . '/history/0')['page'])['format'], $this->was(0)['raum']]);
    }

    public function testADraftNamesTheColleagueWhoChangedTheSameFieldSince(): void
    {
        self::assertSame(200, $this->autosave(0, ['raum' => 'Keller'])['status']);
        self::assertNull(self::map($this->answered('pages/' . self::KURS)['changeSet'])['movedBy']);
        self::assertSame(200, $this->api('PUT', 'account/name', ['name' => 'Anna Möwe'])['status']);

        $this->publishSet("user:$this->annaId", [[self::KURS, 'raum', 'Backstube', 'Saal']]);

        self::assertSame('Anna Möwe', self::map($this->answered('pages/' . self::KURS)['changeSet'])['movedBy']);
    }

    /** @return array<mixed> the Kurs Page's Fields in a version */
    private function was(int $seq): array
    {
        return self::map(self::map($this->answered('pages/' . self::KURS . "/history/$seq")['page'])['fields']);
    }

    private function shown(string $page, int $seq): string
    {
        $answer = $this->api('GET', "pages/$page/history/$seq/preview");
        self::assertSame(200, $answer['status'], $answer['body']);
        self::assertStringContainsString("script-src 'none'", $answer['headers']['content-security-policy']);

        return $answer['body'];
    }

    private function import(string $name): string
    {
        file_put_contents("$this->site/$name.jpg", self::photo(40, 30));
        [$exitCode, $stdout] = $this->leporello(['media:import', "$name.jpg"]);
        self::assertSame(0, $exitCode, $stdout);
        $media = self::decode($stdout)['media'];
        self::assertIsString($media);

        return $media;
    }

    /** @return array<mixed> */
    private function answered(string $route): array
    {
        $answer = $this->api('GET', $route);
        self::assertSame(200, $answer['status'], $answer['body']);

        return self::decode($answer['body']);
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
