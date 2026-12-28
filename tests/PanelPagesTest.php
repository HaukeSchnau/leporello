<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Seam 2: through the panel's JSON API an editor creates a Page from a Template, moves it, changes its
 * slugs and deletes it. Each is the editor's editing Change set, which the CLI's Publish takes live.
 */
final class PanelPagesTest extends TestCase
{
    use EditingTab;
    use SecondFactorLogin;
    use FirstAdmin;
    use RedirectChanges;
    use Webspace {
        setUp as private setUpWebspace;
    }

    private const string EMAIL = 'anna@backstube-moewe.test';
    private const string PASSWORD = 'Sauerteig seit 1987';
    private const string KONTAKT = 'pg_01JFQ9K0NTAKT0000000000000';
    private const string FOTO = 'md_01JFQB00000000000000000000';

    /** @var array{cookie: string, csrf: string} */
    private array $anna;

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->createFirstAdmin(self::EMAIL, self::PASSWORD);
        $this->anna = $this->logIn();
    }

    public function testThePageForPathsWithoutOneStartsOutsideTheMenu(): void
    {
        $created = $this->api('POST', 'pages', ['template' => 'seite', 'path' => '404', 'fields' => ['title' => 'Hier ist nichts']]);

        self::assertSame(201, $created['status'], $created['body']);
        self::assertStringContainsString('"status": "unlisted"', $this->read(self::string($this->pendingFile())));
    }

    public function testAnEditorCreatesATerminFromItsTemplateAndItGoesLiveOnPublish(): void
    {
        $created = $this->api('POST', 'pages', ['template' => 'termin', 'path' => 'termine/osterbacken', 'fields' => ['title' => 'Osterbacken']]);

        self::assertSame(201, $created['status'], $created['body']);
        $id = self::string(self::decode($created['body'])['id']);
        self::assertMatchesRegularExpression('/\Apg_[0-9A-HJKMNP-TV-Z]{26}\z/', $id);
        $set = self::changeSet($created);
        self::assertSame(1, $set['rev']);
        self::assertSame([
            ['field' => 'title', 'before' => null, 'after' => 'Osterbacken'],
            ['field' => '$path', 'before' => null, 'after' => 'termine/osterbacken'],
        ], $set['changes'], 'The panel sees a new Page as its Fields set from nothing.');

        $onDisk = self::decode($this->read(self::string($this->pendingFile())));
        $page = ['format' => 2, 'id' => $id, 'template' => 'termin', 'status' => 'listed', 'fields' => [
            'title' => 'Osterbacken', 'untertitel' => null, 'raum' => null, 'teaser' => null, 'bild' => null, 'anmeldung' => null,
            'start' => null, 'ende' => null, 'einlass' => null, 'preis' => null, 'plaetze' => null, 'kategorie' => null,
            'ausgebucht' => null, 'telefon' => null, 'email' => null,
        ]];
        self::assertSame([
            ['page' => $id, 'field' => '$page', 'before' => null, 'after' => $page],
            ['page' => $id, 'field' => '$path', 'before' => null, 'after' => 'termine/osterbacken'],
        ], $onDisk['changes'], 'On disk it is the $page and $path change the spec defines.');
        self::assertContains(['id' => $id, 'path' => 'termine/osterbacken', 'template' => 'termin', 'status' => 'listed', 'title' => 'Osterbacken', 'sections' => [], 'urls' => [], 'translations' => ['en' => ['current' => 0, 'stale' => 0, 'missing' => 1]], 'created' => true, 'draft' => ['changes' => 2, 'days' => 0]], $this->pages());
        $read = self::decode($this->api('GET', "pages/$id")['body']);
        self::assertSame(['termine/osterbacken', true, $page], [$read['path'], $read['created'], $read['page']]);

        $early = $this->api('POST', "pages/$id/change-set/publish", ['rev' => 1]);
        self::assertSame([422, ['bild', 'start']], [$early['status'], self::problemFields($early)], 'A required Field cannot be empty at Publish: ' . $early['body']);

        $filled = $this->autosave($id, 1, ['title' => 'Osterbacken', '$path' => 'termine/osterbacken', 'bild' => self::FOTO, 'start' => '2027-03-27T10:00', 'plaetze' => 8]);

        self::assertSame(200, $filled['status'], $filled['body']);
        self::assertSame(['title', 'bild', 'start', 'plaetze', '$path'], array_column(self::list(self::changeSet($filled)['changes']), 'field'));
        $publish = $this->api('POST', "pages/$id/change-set/publish", ['rev' => 2]);

        self::assertSame(200, $publish['status'], $publish['body']);
        self::assertSame(200, $this->get('/termine/osterbacken/')['status']);
        self::assertStringContainsString('>Osterbacken</h1>', $this->get('/termine/osterbacken/')['body']);
        $live = self::list(self::decode($this->read('content/termine/osterbacken/page.json'))['fields']);
        self::assertSame(['2027-03-27T10:00', 8], [$live['start'] ?? null, $live['plaetze'] ?? null]);
        self::assertNull($this->pendingFile());
        self::assertNotContains(true, array_column($this->pages(), 'created'));
    }

    public function testANewPageIsDiscardedByEmptyingItsSet(): void
    {
        $id = self::string(self::decode($this->api('POST', 'pages', ['template' => 'seite', 'path' => 'neu', 'fields' => ['title' => 'Neu']])['body'])['id']);

        $missingPath = $this->autosave($id, 1, ['title' => 'Neuer']);
        $discarded = $this->api('PUT', "pages/$id/change-set", ['rev' => 1, 'changes' => []]);

        self::assertSame([422, ['$path']], [$missingPath['status'], self::problemFields($missingPath)], $missingPath['body']);
        self::assertSame(200, $discarded['status'], $discarded['body']);
        self::assertNull(self::decode($discarded['body'])['changeSet']);
        self::assertNull($this->pendingFile());
        self::assertSame(404, $this->api('GET', "pages/$id")['status']);
    }

    /** @return iterable<string, array{array<string, mixed>, string, string}> */
    public static function badNewPages(): iterable
    {
        yield 'a reserved top-level slug' => [['template' => 'seite', 'path' => 'panel'], '$path', 'Diese Adresse braucht Leporello selbst. Wähl bitte eine andere.'];
        yield 'a language code' => [['template' => 'seite', 'path' => 'en'], '$path', 'Diese Adresse braucht Leporello selbst. Wähl bitte eine andere.'];
        yield 'under the home Page' => [['template' => 'seite', 'path' => 'home/neu'], '$path', 'Unter der Startseite liegen keine Seiten.'];
        yield 'a taken path' => [['template' => 'seite', 'path' => 'termine/brotbackkurs'], '$path', 'Unter dieser Adresse liegt schon eine Seite.'];
        yield 'no Page above it' => [['template' => 'seite', 'path' => 'nirgends/neu'], '$path', 'Die Seite darüber gibt es nicht.'];
        yield 'not a slug' => [['template' => 'seite', 'path' => 'Oster Backen'], '$path', 'Eine Adresse besteht aus Kleinbuchstaben, Ziffern und einzelnen Bindestrichen.'];
        yield 'an unknown Template' => [['template' => 'gibt-es-nicht', 'path' => 'neu'], 'template', 'Diese Vorlage gibt es nicht.'];
    }

    /** @param array<string, mixed> $body */
    #[\PHPUnit\Framework\Attributes\DataProvider('badNewPages')]
    public function testANewPageInAPlaceNoPageCanBeIsRefusedInGerman(array $body, string $field, string $message): void
    {
        $refused = $this->api('POST', 'pages', $body + ['fields' => ['title' => 'Neu']]);

        self::assertSame(422, $refused['status'], $refused['body']);
        self::assertSame([['field' => $field, 'message' => $message]], array_map(
            static fn (mixed $problem): array => is_array($problem) ? array_intersect_key($problem, ['field' => true, 'message' => true]) : [],
            self::list(self::decode($refused['body'])['problems']),
        ));
        self::assertNull($this->pendingFile());
    }

    public function testAMovePublishesAndTheOldUrlsRedirectPermanently(): void
    {
        $moved = $this->autosave(self::KURS, 0, ['$path' => 'kontakt/brotbackkurs', 'title' => 'Brotbackkurs am Hafen']);

        self::assertSame(200, $moved['status'], $moved['body']);
        self::assertSame([
            ['field' => '$path', 'before' => 'termine/brotbackkurs', 'after' => 'kontakt/brotbackkurs'],
            ['field' => 'title', 'before' => 'Brotbackkurs', 'after' => 'Brotbackkurs am Hafen'],
        ], self::changeSet($moved)['changes']);
        self::assertSame(200, $this->api('POST', 'pages/' . self::KURS . '/change-set/publish', ['rev' => 1])['status']);

        self::assertStringContainsString('>Brotbackkurs am Hafen</h1>', $this->get('/kontakt/brotbackkurs/')['body']);
        self::assertRedirect(301, '/kontakt/brotbackkurs/', $this->get('/termine/brotbackkurs/'));
    }

    public function testRenamingAPageSlugRedirectsItsOldUrlAndThoseOfItsChildPages(): void
    {
        $renamed = $this->autosave(self::TERMINE, 0, ['$path' => 'veranstaltungen']);
        self::assertSame(200, $this->api('POST', 'pages/' . self::TERMINE . '/change-set/publish', ['rev' => 1])['status'], $renamed['body']);

        self::assertRedirect(301, '/veranstaltungen/', $this->get('/termine/'));
        self::assertRedirect(301, '/veranstaltungen/brotbackkurs/', $this->get('/termine/brotbackkurs/'));
        self::assertSame(200, $this->get('/veranstaltungen/brotbackkurs/')['status']);
    }

    /** PHP turns `2027` into an integer as an array key, so every map keyed by a path must take one back. */
    public function testASlugOfDigitsOnlyWorksForTheEditorAndForVisitors(): void
    {
        $this->publish(self::translateTermine());
        $renamed = $this->autosave(self::TERMINE, 0, ['$path' => '2027']);
        self::assertSame(200, $renamed['status'], $renamed['body']);
        self::assertSame(200, $this->publishDraft(self::TERMINE, $renamed)['status']);

        $home = $this->get('/');
        self::assertSame(200, $home['status'], $this->serverLog());
        self::assertStringContainsString('<a href="/2027/">Termine</a>', $home['body'], 'The menu links it.');
        self::assertStringContainsString('<h1 data-field="title">Termine</h1>', $this->get('/2027/')['body']);
        self::assertSame(200, $this->get('/2027/brotbackkurs/')['status']);
        self::assertRedirect(301, '/2027/', $this->get('/termine/'));
        self::assertRedirect(301, '/2027/brotbackkurs/', $this->get('/termine/brotbackkurs/'));
        self::assertStringContainsString('<loc>https://backstube-moewe.test/2027/</loc>', $this->get('/sitemap.xml')['body']);
        self::assertContains('2027', array_column($this->pages(), 'path'));

        $under = $this->autosave(self::KONTAKT, 0, ['$path' => '2027/2028']);
        self::assertSame(200, $this->publishDraft(self::KONTAKT, $under)['status'], $under['body']);
        self::assertSame(200, $this->get('/2027/2028/')['status']);
        $back = $this->autosave(self::TERMINE, 0, ['$path' => 'termine']);
        self::assertSame(200, $this->publishDraft(self::TERMINE, $back)['status'], $back['body']);
        self::assertRedirect(301, '/termine/', $this->get('/2027/'));
        self::assertRedirect(301, '/termine/2028/', $this->get('/2027/2028/'));

        $taken = $this->autosave(self::KONTAKT, 0, ['$path' => 'termine/brotbackkurs']);
        self::assertSame(['taken'], array_column(self::problems($taken), 'code'), $taken['body']);
    }

    public function testAnEnglishSlugAutosavesWithItsSourceStampedAndAChangeRedirects(): void
    {
        $this->publish(self::translateTermine());

        $saved = $this->api('PUT', 'pages/' . self::KURS . '/change-set', ['rev' => 0, 'changes' => [['field' => '$slug', 'lang' => 'en', 'after' => ['value' => 'baking-class']]]]);

        self::assertSame(200, $saved['status'], $saved['body']);
        self::assertSame([[
            'field' => '$slug', 'lang' => 'en',
            'before' => self::translation('bread-class', 'brotbackkurs'),
            'after' => self::translation('baking-class', 'brotbackkurs'),
        ]], self::changeSet($saved)['changes'], 'A slug sent without a source keeps the one it had.');
        self::assertSame(200, $this->api('POST', 'pages/' . self::KURS . '/change-set/publish', ['rev' => 1])['status']);
        self::assertSame(200, $this->get('/en/events/baking-class/')['status']);
        self::assertRedirect(301, '/en/events/baking-class/', $this->get('/en/events/bread-class/'));

        $first = $this->api('PUT', 'pages/' . self::KONTAKT . '/change-set', ['rev' => 0, 'changes' => [['field' => '$slug', 'lang' => 'en', 'after' => ['value' => 'contact']]]]);
        self::assertSame(self::translation('contact', 'kontakt'), self::list(self::list(self::changeSet($first)['changes'])[0])['after'] ?? null, 'A first slug gets the hash of the German slug.');
    }

    public function testAMoveUnderItsOwnChildPageIsRefusedInGerman(): void
    {
        $refused = $this->autosave(self::TERMINE, 0, ['$path' => 'termine/brotbackkurs/termine']);

        self::assertSame(422, $refused['status'], $refused['body']);
        self::assertSame([['field' => '$path', 'code' => 'insideItself', 'message' => 'Eine Seite kann nicht unter eine ihrer eigenen Unterseiten wandern.']], self::problems($refused));
        self::assertNull($this->pendingFile(), 'A refused autosave stores nothing.');
    }

    public function testAMoveOrSlugThatClashesIsRefusedInGerman(): void
    {
        $reserved = $this->autosave(self::KONTAKT, 0, ['$path' => 'media']);
        $taken = $this->autosave(self::KONTAKT, 0, ['$path' => 'termine']);
        $this->publish(self::translateTermine());
        $clash = $this->api('PUT', 'pages/' . self::KONTAKT . '/change-set', ['rev' => 0, 'changes' => [['field' => '$slug', 'lang' => 'en', 'after' => ['value' => 'events']]]]);
        $badSlug = $this->api('PUT', 'pages/' . self::KONTAKT . '/change-set', ['rev' => 0, 'changes' => [['field' => '$slug', 'lang' => 'en', 'after' => ['value' => 'Contact Us']]]]);

        self::assertSame([['field' => '$path', 'code' => 'reservedPath', 'message' => 'Diese Adresse braucht Leporello selbst. Wähl bitte eine andere.']], self::problems($reserved));
        self::assertSame([['field' => '$path', 'code' => 'taken', 'message' => 'Unter dieser Adresse liegt schon eine Seite.']], self::problems($taken));
        self::assertSame([['field' => '$slug', 'lang' => 'en', 'code' => 'urlClash', 'message' => 'Diese Adresse hat schon eine andere Seite.']], self::problems($clash));
        self::assertSame([['field' => '$slug', 'lang' => 'en', 'code' => 'slug', 'message' => 'Eine Adresse besteht aus Kleinbuchstaben, Ziffern und einzelnen Bindestrichen.']], self::problems($badSlug));
        self::assertNull($this->pendingFile());
    }

    public function testADeletedPagePublishesTo410AndItsRevertBringsItBack(): void
    {
        $before = $this->read('content/kontakt/page.json');

        $deleting = $this->api('PUT', 'pages/' . self::KONTAKT . '/change-set', ['rev' => 0, 'changes' => [['field' => '$page', 'after' => null], ['field' => '$path', 'after' => null]]]);

        self::assertSame(200, $deleting['status'], $deleting['body']);
        self::assertSame([
            ['field' => '$page', 'before' => self::decode($before), 'after' => null],
            ['field' => '$path', 'before' => 'kontakt', 'after' => null],
        ], self::changeSet($deleting)['changes']);
        $publish = $this->api('POST', 'pages/' . self::KONTAKT . '/change-set/publish', ['rev' => 1]);
        self::assertSame(200, $publish['status'], $publish['body']);
        self::assertSame(410, $this->get('/kontakt/')['status']);
        self::assertNotContains(self::KONTAKT, array_column($this->pages(), 'id'));

        // Rückgängig in the panel is #38's. Its Change set is this one: the log entry's inverse, with `reverts`.
        $entry = self::decode((string) file_get_contents("$this->site/content/.changes/log/0000/00000001.json"));
        $revert = 'cs_01JFQ8M3XK7T9V2B5N4R6WREV0';
        file_put_contents("$this->site/content/.changes/pending/$revert.json", (string) json_encode([
            'id' => $revert, 'status' => 'approved', 'format' => 2, 'author' => 'user:anna', 'reverts' => $entry['id'],
            'changes' => array_map(static fn (mixed $change): array => ['page' => self::list($change)['page'], 'field' => self::list($change)['field'], 'before' => self::list($change)['after'], 'after' => self::list($change)['before']], self::list($entry['changes'])),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        [$exitCode, $stdout] = $this->leporello(['publish', $revert]);

        self::assertSame(0, $exitCode, $stdout);
        self::assertSame($before, $this->read('content/kontakt/page.json'), 'The Page comes back byte for byte.');
        self::assertSame(200, $this->get('/kontakt/')['status']);
    }

    public function testDeletingAPageWithChildPagesOrWithFieldEditsIsRefused(): void
    {
        $parent = $this->api('PUT', 'pages/' . self::TERMINE . '/change-set', ['rev' => 0, 'changes' => [['field' => '$page', 'after' => null], ['field' => '$path', 'after' => null]]]);
        $edited = $this->api('PUT', 'pages/' . self::KONTAKT . '/change-set', ['rev' => 0, 'changes' => [['field' => '$page', 'after' => null], ['field' => '$path', 'after' => null], ['field' => 'title', 'after' => 'Weg']]]);

        self::assertSame([['field' => '$page', 'code' => 'hasChildren', 'message' => 'Diese Seite hat Unterseiten. Verschieb oder lösch sie bitte zuerst.']], self::problems($parent));
        self::assertSame([422, ['title']], [$edited['status'], self::problemFields($edited)], $edited['body']);
        self::assertNull($this->pendingFile());
    }

    public function testTheMediaListOffersTheLibrarysFilesNewestFirst(): void
    {
        $media = self::decode($this->api('GET', 'media')['body'])['media'];

        self::assertSame([
            ['id' => 'md_01JFQD00000000000000000000', 'type' => 'application/pdf', 'url' => '/panel/api/media/md_01JFQD00000000000000000000/file/Preisliste.pdf?name=0c57c5334ee55103.pdf', 'thumbnail' => null, 'title' => 'Preisliste', 'alt' => null, 'record' => self::decode($this->read('media/md_01JFQD00000000000000000000/media.json')), 'uses' => [], 'since' => null],
            ['id' => self::FOTO, 'type' => 'image/jpeg', 'url' => '/media/md_01JFQB00000000000000000000/06d0819da0373ed5.jpg', 'thumbnail' => '/media/md_01JFQB00000000000000000000/06d0819da0373ed5.jpg', 'title' => null, 'alt' => 'Ein Laib Brot', 'record' => self::decode($this->read('media/' . self::FOTO . '/media.json')), 'uses' => [
                ['page' => 'pg_01JFQ9ABSCHN1TTE0000000000', 'path' => 'backstube', 'title' => 'Über die Backstube'],
                ['page' => 'pg_01JFQ9BR0T0000000000000000', 'path' => 'termine/brotbackkurs', 'title' => 'Brotbackkurs'],
            ], 'since' => null],
        ], $media);
    }

    /**
     * @param array<string, mixed> $after Field path => value after
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function autosave(string $page, int $rev, array $after): array
    {
        $changes = array_map(static fn (string $field, mixed $value) => ['field' => $field, 'after' => $value], array_keys($after), $after);

        return $this->api('PUT', "pages/$page/change-set", ['rev' => $rev, 'changes' => $changes]);
    }

    /**
     * Publishes the draft an autosave answered with.
     *
     * @param array{status: int, headers: array<string, string>, body: string} $saved
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function publishDraft(string $page, array $saved): array
    {
        $set = self::changeSet($saved);

        return $this->api('POST', "pages/$page/change-set/publish", ['changeSet' => $set['id'], 'rev' => $set['rev']]);
    }

    /** @return list<array<mixed>> */
    private function pages(): array
    {
        $pages = self::decode($this->api('GET', 'pages')['body'])['pages'];
        self::assertIsArray($pages);

        return array_values(array_filter($pages, is_array(...)));
    }

    private function pendingFile(): ?string
    {
        $files = glob("$this->site/content/.changes/pending/cs_*.json") ?: [];
        self::assertLessThanOrEqual(1, count($files));

        return $files === [] ? null : substr($files[0], strlen("$this->site/"));
    }

    /**
     * @param array{status: int, headers: array<string, string>, body: string} $response
     * @return array<mixed>
     */
    private static function changeSet(array $response): array
    {
        $set = self::decode($response['body'])['changeSet'] ?? null;
        self::assertIsArray($set, $response['body']);

        return $set;
    }

    /**
     * The problems of a refused autosave, which must be a 422.
     *
     * @param array{status: int, headers: array<string, string>, body: string} $response
     * @return list<mixed>
     */
    private static function problems(array $response): array
    {
        self::assertSame(422, $response['status'], $response['body']);
        $problems = self::decode($response['body'])['problems'];
        self::assertIsArray($problems);

        return array_values($problems);
    }

    /**
     * @param array{status: int, headers: array<string, string>, body: string} $response
     * @return list<mixed>
     */
    private static function problemFields(array $response): array
    {
        return array_map(static fn (mixed $problem) => is_array($problem) ? $problem['field'] : null, self::problems($response));
    }

    /** @return array<mixed> */
    private static function list(mixed $value): array
    {
        self::assertIsArray($value);

        return $value;
    }

    private static function string(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }

    /** @param array{status: int, headers: array<string, string>, body: string} $response */
    private static function assertRedirect(int $status, string $location, array $response): void
    {
        self::assertSame([$status, $location], [$response['status'], $response['headers']['location'] ?? null], $response['body']);
    }

    /** @return array{cookie: string, csrf: string} */
    private function logIn(): array
    {
        $login = $this->finishLogin($this->request('POST', '/panel/api/login', ['Content-Type' => 'application/json'], (string) json_encode(['email' => self::EMAIL, 'password' => self::PASSWORD])), self::EMAIL);
        self::assertSame(200, $login['status'], $login['body']);
        if (preg_match('/\Aleporello_session=([^;]*)/', $login['headers']['set-cookie'], $match) !== 1) {
            self::fail('The login sets no session cookie.');
        }
        $csrf = self::decode($login['body'])['csrf'];
        self::assertIsString($csrf);

        return ['cookie' => 'leporello_session=' . $match[1], 'csrf' => $csrf];
    }

    /**
     * A request to the API as Anna, with her CSRF token on every write.
     *
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function api(string $method, string $path, mixed $body = null): array
    {
        $headers = ['Cookie' => $this->anna['cookie'], ...($method === 'GET' ? [] : ['X-Leporello-Csrf' => $this->anna['csrf'], 'Content-Type' => 'application/json'])];

        $body = $this->namingItsSet($this->anna['cookie'], $path, $body);

        return $this->seeing($this->anna['cookie'], $path, $this->request($method, "/panel/api/$path", $headers, $body === null ? '' : (string) json_encode($body, JSON_UNESCAPED_UNICODE)));
    }
}
