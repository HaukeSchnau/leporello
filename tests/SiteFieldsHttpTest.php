<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/** Seam 2: the Site Fields on a running Site: what visitors, an editor in the panel and an Assistant see of them. */
final class SiteFieldsHttpTest extends TestCase
{
    use DeclaresSiteFields;
    use Editors;
    use EditingTab;
    use FirstAdmin;
    use McpCalls;
    use SecondFactorLogin;
    use Webspace {
        startServer as private startWebspace;
    }

    private const string KONTAKT = 'pg_01JFQ9K0NTAKT0000000000000';

    /** Declares them before the server's first request, and builds the release again. */
    private function startServer(): void
    {
        self::declareSiteFields($this->release());
        self::assertSame(0, $this->leporello(['build'])[0]);
        $this->startWebspace();
        $this->connectAssistant('anna@backstube-moewe.test', 'Sauerteig seit 1987');
    }

    public function testAChangeShowsOnEveryPageAndThePagesOwnUrlIsNone(): void
    {
        foreach (['/', '/kontakt/', '/termine/brotbackkurs/'] as $path) {
            self::assertStringContainsString('Tel: .', $this->get($path)['body']);
            self::assertFileExists("$this->site/cache{$path}index.html");
        }

        $this->publishFromThePanel(['telefon' => '04651 000000']);

        foreach (['/', '/kontakt/', '/termine/brotbackkurs/'] as $path) {
            self::assertFileDoesNotExist("$this->site/cache{$path}index.html", 'Apache would go on serving the old number.');
            self::assertStringContainsString('Tel: 04651 000000.', $this->get($path)['body']);
        }
        foreach (['/site/', '/en/site/'] as $path) {
            self::assertSame(404, $this->get($path)['status']);
        }
    }

    public function testThePanelListsThemApartFromThePages(): void
    {
        $body = self::decode($this->api('GET', 'pages')['body']);
        self::assertIsArray($body['site']);
        self::assertSame([self::SITE, 'Auf allen Seiten', ['de' => '/'], ['en' => ['current' => 0, 'stale' => 0, 'missing' => 0]]], [$body['site']['id'], $body['site']['title'], $body['site']['urls'], $body['site']['translations']]);
        self::assertArrayNotHasKey('draft', $body['site']);

        $this->publishFromThePanel(['slogan' => 'Brot & Meer']);
        $this->save(['slogan' => 'Brot & Wind']);

        $body = self::decode($this->api('GET', 'pages')['body']);
        self::assertIsArray($body['site']);
        self::assertSame([['en' => ['current' => 0, 'stale' => 0, 'missing' => 1]], ['changes' => 1, 'days' => 0]], [$body['site']['translations'], $body['site']['draft']]);
        self::assertIsArray($body['pages']);
        self::assertNotContains('site', array_column($body['pages'], 'path'));
    }

    public function testASiteWithoutThemHasNoneInThePanelAndForItsAssistant(): void
    {
        file_put_contents($this->release() . '/site/schema.php', preg_replace('/    ->site\(.*?\n    \)\n/s', '', (string) file_get_contents($this->release() . '/site/schema.php')));

        self::assertNull(self::decode($this->api('GET', 'pages')['body'])['site']);
        self::assertArrayNotHasKey('siteFields', $this->tool('get_site', new \stdClass()));
    }

    public function testThePanelWarnsWhileAPageSitsAtTheirPlace(): void
    {
        self::assertSame(['warnings' => []], self::decode($this->api('GET', 'warnings')['body']));
        rename("$this->site/content/kontakt", "$this->site/content/site");

        self::assertNull(self::decode($this->api('GET', 'pages')['body'])['site']);
        self::assertSame(['warnings' => [[
            'code' => 'siteFieldsTaken',
            'message' => 'Unter der Adresse /site/ liegt die Seite „Kontakt“. Diesen Platz braucht die Website für „Auf allen Seiten“, also für Angaben wie die Telefonnummer. Sie bleiben leer, bis du der Seite eine andere Adresse gibst.',
            'page' => self::KONTAKT,
        ]]], self::decode($this->api('GET', 'warnings')['body']));

        $moved = $this->api('PUT', 'pages/' . self::KONTAKT . '/change-set', ['rev' => 0, 'changes' => [['field' => '$path', 'after' => 'kontakt']]]);
        self::assertSame(200, $moved['status'], $moved['body']);
        self::assertSame(200, $this->api('POST', 'pages/' . self::KONTAKT . '/change-set/publish', ['rev' => 1])['status']);
        self::assertSame(['warnings' => []], self::decode($this->api('GET', 'warnings')['body']));
        self::assertNotNull(self::decode($this->api('GET', 'pages')['body'])['site']);
    }

    public function testThePreviewShowsTheHomePageWithTheDraftAndTagsOnlyTheSiteFields(): void
    {
        $this->save(['slogan' => 'Brot & Meer']);

        $preview = $this->api('GET', 'pages/' . self::SITE . '/preview');

        self::assertSame(200, $preview['status'], $preview['body'] . $this->serverLog());
        self::assertStringContainsString('<title>Backstube Möwe', $preview['body']);
        self::assertStringContainsString('<span data-leporello-field="slogan">Brot &amp; Meer</span>', $preview['body']);
        self::assertSame(1, substr_count($preview['body'], 'data-leporello-field='));
        self::assertStringNotContainsString('data-section=', $preview['body']);
        self::assertStringContainsString('Slogan: .', $this->get('/')['body'], 'The draft is not online.');
    }

    public function testAPagesPreviewSaysWhichTextsAreSiteFields(): void
    {
        $this->publishFromThePanel(['slogan' => 'Brot & Meer']);

        $preview = $this->api('GET', 'pages/' . self::KONTAKT . '/preview')['body'];

        self::assertStringContainsString('<span data-leporello-field="$site/slogan">Brot &amp; Meer</span>', $preview);
        self::assertStringNotContainsString('leporello-field', $this->get('/kontakt/')['body']);
    }

    public function testAPreviewLinkShowsTheDraftOnEveryPage(): void
    {
        $this->save(['slogan' => 'Brot & Meer']);
        $link = self::decode($this->api('POST', 'pages/' . self::SITE . '/preview-links')['body'])['link'];
        self::assertIsArray($link);

        $landing = $this->get((string) parse_url(self::str($link['url']), PHP_URL_PATH));
        $cookie = ['Cookie' => explode(';', $landing['headers']['set-cookie'])[0]];

        self::assertSame('/', $landing['headers']['location']);
        self::assertStringContainsString('Slogan: Brot &amp; Meer.', $this->get('/kontakt/', $cookie)['body']);
        self::assertStringContainsString('Slogan: .', $this->get('/kontakt/')['body']);
    }

    public function testTwoPeopleFillInDifferentFieldsBeforeTheFileExistsAndBothGoLive(): void
    {
        $this->createEditor($this->owner, 'ben@backstube-moewe.test', 'Roggen und Dinkel 42');
        $anna = $this->owner;
        $ben = $this->panelSession('ben@backstube-moewe.test', 'Roggen und Dinkel 42');
        $this->save(['telefon' => '04651 000000']);
        $this->owner = $ben;
        $this->publishFromThePanel(['slogan' => 'Brot & Meer']);
        $this->owner = $anna;

        $published = $this->api('POST', 'pages/' . self::SITE . '/change-set/publish', ['rev' => 1]);

        self::assertSame(200, $published['status'], $published['body']);
        self::assertSame(['slogan' => 'Brot & Meer', 'telefon' => '04651 000000'], self::decode($this->read(self::SITE_FILE))['fields']);
        $reverted = $this->api('POST', 'pages/' . self::SITE . '/revert', ['id' => self::decode($published['body'])['id']]);
        self::assertSame(200, $reverted['status'], $reverted['body']);
        self::assertSame(['slogan' => 'Brot & Meer', 'telefon' => null], self::decode($this->read(self::SITE_FILE))['fields']);
    }

    public function testTheLibraryNamesThemWhereTheyShowAFile(): void
    {
        $photo = 'md_01JFQB00000000000000000000';
        $this->publishFromThePanel(['siegel' => $photo]);

        $file = self::decode($this->api('GET', "media/$photo")['body']);

        self::assertIsArray($file['uses']);
        self::assertContains(['page' => self::SITE, 'path' => 'site', 'title' => 'Auf allen Seiten', 'says' => []], $file['uses']);
    }

    public function testThePageForPathsWithoutOneShowsThemToo(): void
    {
        mkdir("$this->site/content/404");
        file_put_contents("$this->site/content/404/page.json", json_encode(['format' => 2, 'id' => 'pg_01JFQ9N0PAGE00000000000000', 'template' => 'seite', 'status' => 'unlisted', 'fields' => ['title' => 'Nichts gefunden']], JSON_THROW_ON_ERROR));
        $this->publishFromThePanel(['telefon' => '04651 000000']);

        $missing = $this->get('/gibt-es-nicht/');

        self::assertSame(404, $missing['status']);
        self::assertStringContainsString('<title>Nichts gefunden</title>', $missing['body']);
        self::assertStringContainsString('Tel: 04651 000000.', $missing['body']);
    }

    public function testThePanelOrdersPagesWithoutThem(): void
    {
        $this->publishFromThePanel(['slogan' => 'Brot & Meer']);

        $ordered = $this->api('POST', 'pages/order', ['under' => null, 'pages' => [self::KONTAKT, 'pg_01JFQ9ABSCHN1TTE0000000000', 'pg_01JFQ9TERM0000000000000000']]);

        self::assertSame(200, $ordered['status'], $ordered['body']);
    }

    public function testAnAssistantReadsThemAndProposesAChangeAPersonAccepts(): void
    {
        $site = $this->tool('get_site', new \stdClass());
        self::assertIsArray($site['siteFields']);
        self::assertSame([self::SITE, 'Auf allen Seiten'], [$site['siteFields']['page'], $site['siteFields']['label']]);
        self::assertIsArray($site['siteFields']['fields']);
        self::assertSame(['slogan', 'telefon', 'impressum', 'siegel', 'profile'], array_column($site['siteFields']['fields'], 'name'));
        self::assertIsArray($site['pages']);
        self::assertNotContains(self::SITE, array_column($site['pages'], 'id'));
        self::assertIsArray($site['templates']);
        self::assertNotContains('site', array_column($site['templates'], 'name'));

        $read = $this->tool('get_page', ['page' => 'site']);
        self::assertSame([self::SITE, null], [$read['id'], $read['url']]);
        self::assertIsArray($read['fields']);
        self::assertSame(['Slogan', 'Telefon', 'Impressum', 'Siegel', 'Profile'], array_column($read['fields'], 'label'));

        $id = self::str($this->tool('propose_change', ['note' => 'Neue Nummer', 'changes' => [
            ['op' => 'set', 'page' => self::SITE, 'field' => 'telefon', 'value' => '04651 000000'],
            ['op' => 'set', 'page' => 'site', 'field' => 'slogan', 'value' => 'Brot & Meer'],
            ['op' => 'set', 'page' => 'site', 'field' => 'slogan', 'lang' => 'en', 'value' => 'Bread & sea'],
        ]])['id']);

        $proposal = self::decode($this->api('GET', "proposals/$id")['body'])['proposal'];
        self::assertIsArray($proposal);
        self::assertSame([['id' => self::SITE, 'title' => 'Auf allen Seiten', 'path' => 'site', 'template' => 'site', 'created' => false]], $proposal['pages']);
        self::assertSame([], $proposal['obstacles']);
        self::assertIsArray($proposal['changes']);
        self::assertSame(['Telefon', 'Slogan', 'Slogan'], array_column($proposal['changes'], 'label'));
        self::assertStringContainsString('Tel: <span data-leporello-field="telefon">04651 000000</span>', $this->api('GET', "proposals/$id/preview/" . self::SITE)['body']);

        self::assertSame(200, $this->api('POST', "proposals/$id/accept", ['hash' => $proposal['hash']])['status']);
        self::assertStringContainsString('Tel: 04651 000000.', $this->get('/')['body']);
        self::assertSame([], $this->tool('get_page', ['page' => 'site'])['pendingProposals']);
    }

    public function testAnAssistantCannotMakeASecondSetOfThem(): void
    {
        $why = $this->toolError('propose_change', ['note' => 'Noch einmal', 'changes' => [['op' => 'create_page', 'template' => 'site', 'path' => 'zweite', 'fields' => ['telefon' => '1']]]]);

        self::assertStringContainsString('which a Site has once', $why);
        self::assertSame(422, $this->api('POST', 'pages', ['template' => 'site', 'path' => 'zweite', 'fields' => ['telefon' => '1']])['status']);
        self::assertStringContainsString('holds the Site Fields', $this->toolError('propose_change', ['note' => 'Dorthin', 'changes' => [['op' => 'create_page', 'template' => 'seite', 'path' => 'site', 'fields' => ['title' => 'Seite']]]]));
    }

    /** @param array<string, mixed> $after */
    private function save(array $after): int
    {
        $now = self::decode($this->api('GET', 'pages/' . self::SITE)['body'])['changeSet'] ?? null;
        $rev = is_array($now) && is_int($now['rev'] ?? null) ? $now['rev'] : 0;
        $saved = $this->api('PUT', 'pages/' . self::SITE . '/change-set', ['rev' => $rev, 'changes' => array_map(static fn (string $field, mixed $value): array => ['field' => $field, 'after' => $value], array_keys($after), $after)]);
        self::assertSame(200, $saved['status'], $saved['body']);

        return $rev + 1;
    }

    /** @param array<string, mixed> $after */
    private function publishFromThePanel(array $after): void
    {
        $published = $this->api('POST', 'pages/' . self::SITE . '/change-set/publish', ['rev' => $this->save($after)]);
        self::assertSame(200, $published['status'], $published['body']);
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function api(string $method, string $path, mixed $body = null): array
    {
        $headers = ['Cookie' => $this->owner['cookie'], 'X-Leporello-Csrf' => $this->owner['csrf'], 'Content-Type' => 'application/json'];
        $body = $this->namingItsSet($this->owner['cookie'], $path, $body);

        return $this->seeing($this->owner['cookie'], $path, $this->request($method, "/panel/api/$path", $headers, $body === null ? '' : (string) json_encode($body)));
    }
}
