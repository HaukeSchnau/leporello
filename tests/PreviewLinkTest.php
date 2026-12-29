<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Seam 2: preview links. An editor shares a link to their editing Change set; whoever opens it sees
 * the whole Site with the set applied, under a banner, logged out and read-only. The link lives 7
 * days, until it is revoked, or until its set is published or discarded.
 */
final class PreviewLinkTest extends TestCase
{
    use SecondFactorLogin;
    use FirstAdmin;
    use PanelClient;
    use Webspace {
        setUp as private setUpWebspace;
    }

    private const string BANNER = 'Vorschau, noch nicht veröffentlicht';
    private const string KURS_URL = '/termine/brotbackkurs/';
    private const string KONTAKT = 'pg_01JFQ9K0NTAKT0000000000000';

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->createFirstAdmin(self::EMAIL, self::PASSWORD);
        $this->anna = $this->logIn();
    }

    public function testALinkShowsTheWholeSiteWithTheDraftAppliedUnderTheBanner(): void
    {
        self::assertSame(200, $this->autosave(0, ['title' => 'Brotbackkurs am Hafen'])['status']);
        $link = $this->createLink();

        $landing = $this->get(self::pathOf($link['url']));

        self::assertSame(303, $landing['status'], $landing['body']);
        self::assertSame(self::KURS_URL, $landing['headers']['location'], 'The link opens the Page the draft changes.');
        $cookie = self::previewCookie($landing);
        self::assertStringContainsString('HttpOnly', $landing['headers']['set-cookie']);
        self::assertStringContainsString('Path=/;', $landing['headers']['set-cookie']);
        self::assertPreviewHeaders($landing);

        $page = $this->get(self::KURS_URL, ['Cookie' => $cookie]);
        self::assertSame(200, $page['status'], $page['body']);
        self::assertStringContainsString('<title>Brotbackkurs am Hafen</title>', $page['body']);
        self::assertStringContainsString(self::BANNER, $page['body']);
        self::assertPreviewHeaders($page);

        $menu = $this->get('/', ['Cookie' => $cookie]);
        self::assertSame(200, $menu['status'], $menu['body']);
        self::assertStringContainsString(self::BANNER, $menu['body'], 'Every Page of the Site is in the preview.');

        $live = $this->get(self::KURS_URL);
        self::assertStringContainsString('<title>Brotbackkurs</title>', $live['body'], 'Visitors still get the live Page.');
        self::assertStringNotContainsString(self::BANNER, $live['body']);
    }

    public function testALinkShowsThePageWithAllThePersonHasOpenOnItAlsoWhenThatIsAboutItsPhotoAlone(): void
    {
        $photo = 'md_01JFQB00000000000000000000';
        $draft = 'pages/' . self::KURS . '/change-set';
        $saved = $this->api('PUT', $draft, ['rev' => 0, 'changes' => [['page' => $photo, 'field' => 'alt', 'after' => 'Bitte Korrektur lesen']]]);
        self::assertSame(200, $saved['status'], $saved['body']);

        $link = $this->createLink();

        $landing = $this->get(self::pathOf($link['url']));
        self::assertSame(self::KURS_URL, $landing['headers']['location'] ?? null, 'It opens the Page, though the draft is one of its photo.');
        $cookie = self::previewCookie($landing);
        self::assertStringContainsString('alt="Bitte Korrektur lesen"', $this->get('/backstube/', ['Cookie' => $cookie])['body'], 'Every Page that shows the photo has it in the preview.');

        // The person writes on: the link shows what they have open on the Page now, and stays the Page's.
        self::assertSame(200, $this->autosave(1, ['title' => 'Brotbackkurs am Hafen'])['status']);
        self::assertStringContainsString('<title>Brotbackkurs am Hafen</title>', $this->get(self::KURS_URL, ['Cookie' => $cookie])['body']);
        self::assertStringContainsString('alt="Bitte Korrektur lesen"', $this->get('/backstube/', ['Cookie' => $cookie])['body']);
        self::assertSame([$link['id']], array_column(self::links($this->api('GET', 'pages/' . self::KURS . '/preview-links')), 'id'));
        self::assertSame([], self::links($this->api('GET', 'pages/pg_01JFQ9ABSCHN1TTE0000000000/preview-links')), 'Another Page that shows the photo has no link.');
        self::assertSame(200, $this->api('DELETE', 'pages/' . self::KURS . '/preview-links/' . $link['id'])['status']);
        self::assertSame(404, $this->get(self::pathOf($link['url']))['status']);
    }

    public function testEveryPageShowsTheDraftWhereItNamesThePage(): void
    {
        $saved = $this->api('PUT', 'pages/' . self::KONTAKT . '/change-set', ['rev' => 0, 'changes' => [['field' => 'title', 'after' => 'Schreib uns']]]);
        self::assertSame(200, $saved['status'], $saved['body']);
        $landing = $this->get(self::pathOf($this->createLink(self::KONTAKT)['url']));
        self::assertSame('/kontakt/', $landing['headers']['location']);

        $home = $this->get('/', ['Cookie' => self::previewCookie($landing)]);

        self::assertStringContainsString('<a href="/kontakt/">Schreib uns</a>', $home['body'], 'The menu on another Page has the new title.');
        self::assertStringContainsString('<a href="/kontakt/">Kontakt</a>', $this->get('/')['body']);
    }

    public function testAPageThatIsNotPublicShowsInThePreviewOfItsOwnDraftAlone(): void
    {
        foreach ([self::KONTAKT => ['$status', 'listed', 'draft', '/kontakt/'], self::KURS => ['title', 'Brotbackkurs', 'Brotbackkurs am Hafen', self::KURS_URL]] as $page => [$field, $before, $after, $url]) {
            $file = "$this->site/content{$url}page.json";
            $page === self::KURS && file_put_contents($file, str_replace('"status": "listed"', '"status": "draft"', (string) file_get_contents($file)));
            $saved = $this->api('PUT', "pages/$page/change-set", ['rev' => 0, 'changes' => [['field' => $field, 'before' => $before, 'after' => $after]]]);
            self::assertSame(200, $saved['status'], $saved['body']);

            $landing = $this->get(self::pathOf($this->createLink($page)['url']));
            self::assertSame($url, $landing['headers']['location']);
            $shown = $this->get($url, ['Cookie' => self::previewCookie($landing)]);
            self::assertSame(200, $shown['status'], $shown['body']);
            self::assertStringContainsString(self::BANNER, $shown['body']);
        }
        self::assertSame(404, $this->get(self::KURS_URL)['status'], 'Visitors get none.');
        $kontakt = $this->get(self::pathOf($this->createLink(self::KONTAKT)['url']));
        self::assertSame(404, $this->get(self::KURS_URL, ['Cookie' => self::previewCookie($kontakt)])['status'], 'Nor does the preview of another Page.');
    }

    public function testAListOfPagesShowsTheDraftInThePreviewOnly(): void
    {
        file_put_contents($this->release() . '/site/templates/seite.php', '<?php foreach ($pages->of(\Site\TerminPage::class) as $termin): ?><li><?= $termin->title ?></li><?php endforeach ?>');
        self::assertSame(200, $this->autosave(0, ['title' => 'Brotbackkurs am Hafen'])['status']);

        $preview = $this->get('/termine/', ['Cookie' => self::previewCookie($this->get(self::pathOf($this->createLink()['url'])))]);

        self::assertStringContainsString('<li>Brotbackkurs am Hafen</li>', $preview['body']);
        self::assertStringContainsString('<li>Brotbackkurs</li>', $this->get('/termine/')['body']);
    }

    public function testAPageTheDraftCreatesIsThereInThePreviewOnly(): void
    {
        $created = $this->api('POST', 'pages', ['template' => 'termin', 'path' => 'termine/osterbacken', 'fields' => ['title' => 'Osterbacken']]);
        self::assertSame(201, $created['status'], $created['body']);
        $id = self::body($created)['id'];
        self::assertIsString($id);
        $link = $this->createLink($id);

        $landing = $this->get(self::pathOf($link['url']));
        self::assertSame('/termine/osterbacken/', $landing['headers']['location']);
        $page = $this->get('/termine/osterbacken/', ['Cookie' => self::previewCookie($landing)]);

        self::assertSame(200, $page['status'], $page['body']);
        self::assertStringContainsString('<title>Osterbacken</title>', $page['body']);
        self::assertSame(404, $this->get('/termine/osterbacken/')['status']);
    }

    public function testTheTokenHas128BitsAndLiesOnlyBesideTheLinksOwnRecord(): void
    {
        self::assertSame(200, $this->autosave(0, ['title' => 'Brotbackkurs am Hafen'])['status']);
        $link = $this->createLink();

        if (preg_match('#/_leporello/vorschau/lpv_([A-Za-z0-9_-]{22})\z#', $link['url'], $match) !== 1) {
            self::fail("The link has no token of 22 characters: {$link['url']}");
        }
        self::assertSame(16, strlen((string) base64_decode(strtr($match[1], '-_', '+/'), true)), '128 random bits');
        $token = 'lpv_' . $match[1];
        $stored = array_map(fn (string $file): string => substr($file, strlen("$this->site/")), self::filesUnder("$this->site/storage"));
        self::assertContains('storage/preview-links/' . hash('sha256', $token) . '.json', $stored);
        $holding = array_filter(self::filesUnder($this->site), static fn (string $file): bool => str_contains((string) file_get_contents($file), $match[1]));
        self::assertSame(['storage/preview-links/' . hash('sha256', $token) . '.json'], array_values(array_map(fn (string $file): string => substr($file, strlen("$this->site/")), $holding)), 'Nothing that a backup or the repository holds.');
        self::assertSame(404, $this->get('/_leporello/vorschau/lpv_' . str_repeat('A', 22))['status'], 'A guessed token opens nothing.');
    }

    public function testTheLinkStopsWorkingAfter7Days(): void
    {
        self::assertSame(200, $this->autosave(0, ['title' => 'Brotbackkurs am Hafen'])['status']);
        $link = $this->createLink();
        $expiresAt = (new \DateTimeImmutable($link['expiresAt']))->getTimestamp();
        self::assertSame(7 * 86400, $expiresAt - (new \DateTimeImmutable($link['createdAt']))->getTimestamp());
        $cookie = self::previewCookie($this->get(self::pathOf($link['url'])));

        $this->restartServer(['LEPORELLO_TEST_NOW' => gmdate('Y-m-d\TH:i:s\Z', $expiresAt - 1)]);
        self::assertSame(303, $this->get(self::pathOf($link['url']))['status'], 'A second before, it still works.');
        self::assertStringContainsString(self::BANNER, $this->get(self::KURS_URL, ['Cookie' => $cookie])['body']);

        $this->restartServer(['LEPORELLO_TEST_NOW' => gmdate('Y-m-d\TH:i:s\Z', $expiresAt)]);
        $this->assertDead($link, $cookie);
    }

    public function testARevokedLinkStopsWorking(): void
    {
        self::assertSame(200, $this->autosave(0, ['title' => 'Brotbackkurs am Hafen'])['status']);
        $link = $this->createLink();
        $other = $this->createLink();
        $cookie = self::previewCookie($this->get(self::pathOf($link['url'])));

        $revoked = $this->api('DELETE', 'pages/' . self::KURS . '/preview-links/' . $link['id']);

        self::assertSame(200, $revoked['status'], $revoked['body']);
        self::assertSame([$other['id']], array_column(self::links($revoked), 'id'));
        $this->assertDead($link, $cookie);
        self::assertSame(303, $this->get(self::pathOf($other['url']))['status'], 'The other link still works.');
    }

    public function testPublishingTheDraftEndsItsLinks(): void
    {
        self::assertSame(200, $this->autosave(0, ['title' => 'Brotbackkurs am Hafen'])['status']);
        $link = $this->createLink();
        $cookie = self::previewCookie($this->get(self::pathOf($link['url'])));

        $published = $this->api('POST', 'pages/' . self::KURS . '/change-set/publish', ['rev' => 1]);

        self::assertSame(200, $published['status'], $published['body']);
        $this->assertDead($link, $cookie);
        self::assertSame([], self::links($this->api('GET', 'pages/' . self::KURS . '/preview-links')));
        self::assertSame(200, $this->autosave(0, ['title' => 'Brotbackkurs am Deich'])['status']);
        self::assertSame(404, $this->get(self::pathOf($link['url']))['status'], 'A new draft is a new Change set, which the old link never showed.');
    }

    public function testDiscardingTheDraftEndsItsLinks(): void
    {
        $this->restartServer(['LEPORELLO_TEST_NOW' => '2027-01-01T10:00:00Z']);
        self::assertSame(200, $this->autosave(0, ['title' => 'Brotbackkurs am Hafen'])['status']);
        $this->restartServer(['LEPORELLO_TEST_NOW' => '2027-03-30T10:00:00Z']);
        $link = $this->createLink();
        self::assertSame(303, $this->get(self::pathOf($link['url']))['status']);

        // 90 days after the last save the draft is discarded, five days into the link's seven.
        $this->restartServer(['LEPORELLO_TEST_NOW' => '2027-04-01T10:00:00Z']);
        self::assertSame(200, $this->api('GET', 'pages')['status']);

        self::assertSame(404, $this->get(self::pathOf($link['url']))['status']);
    }

    public function testUndoingEveryChangeEndsTheLinks(): void
    {
        self::assertSame(200, $this->autosave(0, ['title' => 'Brotbackkurs am Hafen'])['status']);
        $link = $this->createLink();

        self::assertSame(200, $this->autosave(1, [])['status']);

        self::assertSame(404, $this->get(self::pathOf($link['url']))['status']);
    }

    public function testThePreviewIsNeverCachedAndHasFormsAndMcpSwitchedOff(): void
    {
        self::assertSame(200, $this->autosave(0, ['title' => 'Brotbackkurs am Hafen'])['status']);
        $link = $this->createLink();
        $token = basename(self::pathOf($link['url']));
        $cookie = self::previewCookie($this->get(self::pathOf($link['url'])));

        self::assertSame(200, $this->get(self::KURS_URL, ['Cookie' => $cookie])['status']);
        self::assertFileDoesNotExist("$this->site/cache/termine/brotbackkurs/index.html", 'A preview never lands in the cache.');
        $this->get(self::KURS_URL);
        self::assertStringNotContainsString('am Hafen', (string) file_get_contents("$this->site/cache/termine/brotbackkurs/index.html"));
        self::assertStringContainsString('am Hafen', $this->get(self::KURS_URL, ['Cookie' => $cookie])['body'], 'With a cached Page, the preview still renders.');

        $post = $this->request('POST', self::KURS_URL, ['Cookie' => $cookie, 'Content-Type' => 'application/x-www-form-urlencoded'], 'name=Ben');
        self::assertSame(405, $post['status'], 'Nothing is sent from a preview.');
        self::assertSame('GET, HEAD', $post['headers']['allow']);
        self::assertPreviewHeaders($post);

        $mcp = $this->request('POST', '/mcp', ['Cookie' => $cookie, 'Content-Type' => 'application/json', 'Accept' => 'application/json, text/event-stream'], '{"jsonrpc":"2.0","id":1,"method":"ping"}');
        self::assertSame(403, $mcp['status'], 'The MCP endpoint is off in a preview.');
        $bearer = $this->request('POST', '/mcp', ['Authorization' => "Bearer $token", 'Content-Type' => 'application/json', 'Accept' => 'application/json, text/event-stream'], '{"jsonrpc":"2.0","id":1,"method":"tools/list"}');
        self::assertSame(401, $bearer['status'], 'A preview token is no MCP token.');
    }

    public function testOnlyTheDraftsAuthorManagesItsLinks(): void
    {
        self::assertSame(409, $this->api('POST', 'pages/' . self::KURS . '/preview-links')['status'], 'Without a draft there is nothing to preview.');
        self::assertSame(200, $this->autosave(0, ['title' => 'Brotbackkurs am Hafen'])['status']);
        $link = $this->createLink();
        self::assertSame(401, $this->request('POST', '/panel/api/pages/' . self::KURS . '/preview-links')['status']);
        self::assertSame(403, $this->request('POST', '/panel/api/pages/' . self::KURS . '/preview-links', ['Cookie' => $this->anna['cookie']])['status'], 'A write needs the CSRF token.');

        self::assertSame([[
            'id' => $link['id'],
            'createdAt' => $link['createdAt'],
            'expiresAt' => $link['expiresAt'],
            'url' => $link['url'],
        ]], self::links($this->api('GET', 'pages/' . self::KURS . '/preview-links')), 'The link shows for as long as it lives.');
        $record = "$this->site/storage/preview-links/" . hash('sha256', basename(self::pathOf($link['url']))) . '.json';
        file_put_contents($record, json_encode(array_diff_key(self::decode((string) file_get_contents($record)), ['token' => true]), JSON_THROW_ON_ERROR));
        self::assertSame([null], array_column(self::links($this->api('GET', 'pages/' . self::KURS . '/preview-links')), 'url'), 'One from a release that kept no token.');
        self::assertSame(404, $this->api('DELETE', 'pages/' . self::KURS . '/preview-links/pv_01JFQZZZZZZZZZZZZZZZZZZZZZ')['status']);
    }

    /**
     * @param array{id: string, url: string, createdAt: string, expiresAt: string} $link
     */
    private function assertDead(array $link, string $cookie): void
    {
        $landing = $this->get(self::pathOf($link['url']));
        self::assertSame(404, $landing['status']);
        self::assertStringContainsString('Vorschau', $landing['body']);
        self::assertStringNotContainsString('am Hafen', $landing['body']);
        self::assertPreviewHeaders($landing);

        $page = $this->get(self::KURS_URL, ['Cookie' => $cookie]);
        self::assertSame(200, $page['status']);
        self::assertSame($this->get(self::KURS_URL)['body'], $page['body'], 'A preview cookie it left shows the live Site.');
        self::assertStringContainsString('leporello_preview=;', $page['headers']['set-cookie'] ?? '', 'And is cleared.');
    }

    /** @param array{status: int, headers: array<string, string>, body: string} $response */
    private static function assertPreviewHeaders(array $response): void
    {
        self::assertSame('noindex', $response['headers']['x-robots-tag'] ?? null);
        self::assertSame('private, no-store', $response['headers']['cache-control'] ?? null);
    }

    /** @return array{id: string, url: string, createdAt: string, expiresAt: string} */
    private function createLink(string $page = self::KURS): array
    {
        $created = $this->api('POST', "pages/$page/preview-links");
        self::assertSame(201, $created['status'], $created['body']);
        $link = self::body($created)['link'];
        self::assertIsArray($link);
        [$id, $url, $createdAt, $expiresAt] = [$link['id'] ?? null, $link['url'] ?? null, $link['createdAt'] ?? null, $link['expiresAt'] ?? null];
        self::assertIsString($id);
        self::assertIsString($url);
        self::assertIsString($createdAt);
        self::assertIsString($expiresAt);
        self::assertStringStartsWith('https://backstube-moewe.test/_leporello/vorschau/', $url);

        return ['id' => $id, 'url' => $url, 'createdAt' => $createdAt, 'expiresAt' => $expiresAt];
    }

    /**
     * @param array{status: int, headers: array<string, string>, body: string} $response
     * @return list<array<mixed>>
     */
    private static function links(array $response): array
    {
        self::assertSame(200, $response['status'], $response['body']);
        $links = self::body($response)['links'];
        self::assertIsArray($links);

        return array_values(array_filter($links, is_array(...)));
    }

    /** @param array{status: int, headers: array<string, string>, body: string} $landing */
    private static function previewCookie(array $landing): string
    {
        if (preg_match('/\A(leporello_preview=lpv_[A-Za-z0-9_-]{22});/', $landing['headers']['set-cookie'] ?? '', $match) !== 1) {
            self::fail('The landing sets no preview cookie: ' . ($landing['headers']['set-cookie'] ?? 'none'));
        }

        return $match[1];
    }

    private static function pathOf(string $url): string
    {
        return (string) parse_url($url, PHP_URL_PATH);
    }

    /** @return list<string> */
    private static function filesUnder(string $folder): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile()) {
                $files[] = $file->getPathname();
            }
        }

        return $files;
    }
}
