<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Seam 2: an editor gives the Pages of a folder an order in the panel. It is live at once, and the menu,
 * `$pages->of()`, the sitemap, `get_site` and the panel's own list all follow it.
 */
final class PageOrderApiTest extends TestCase
{
    use SecondFactorLogin;
    use Editors;
    use FirstAdmin;
    use McpCalls;
    use Webspace {
        setUp as private setUpWebspace;
    }

    private const string EMAIL = 'anna@backstube-moewe.test';
    private const string PASSWORD = 'Sauerteig seit 1987';
    private const string KURS = 'pg_01JFQ9BR0T0000000000000000';
    private const string HOME = 'pg_01JFQ9H0ME0000000000000000';
    private const string BACKSTUBE = 'pg_01JFQ9ABSCHN1TTE0000000000';
    private const string KONTAKT = 'pg_01JFQ9K0NTAKT0000000000000';
    private const string TERMINE = 'pg_01JFQ9TERM0000000000000000';
    private const string DEPLOY_SECRET = 'deploy-secret-of-the-backstube-moewe-0123456789';

    /** @var array{cookie: string, csrf: string} whose panel api() speaks for */
    private array $session;

    protected function setUp(): void
    {
        $this->setUpWebspace();
        // Every `seite` lists the Pages of its own Template, in place of what the fixture's template shows.
        file_put_contents($this->release() . '/site/templates/seite.php', '<?php foreach ($pages->of(\Site\SeitePage::class) as $seite): ?><li><?= $seite->title ?></li><?php endforeach ?>');
        $this->connectAssistant(self::EMAIL, self::PASSWORD);
        $this->session = $this->owner;
    }

    public function testEveryListOfPagesFollowsTheOrderAndChildPagesFollowTheirParent(): void
    {
        self::assertSame(['home', 'backstube', 'kontakt', 'termine', 'termine/brotbackkurs'], $this->panelPaths(), 'Without an order, by folder name.');

        $answer = $this->order(null, [self::TERMINE, self::KONTAKT, self::BACKSTUBE]);

        self::assertSame(200, $answer['status'], $answer['body']);
        $paths = ['home', 'termine', 'termine/brotbackkurs', 'kontakt', 'backstube'];
        self::assertSame($paths, $this->panelPaths());
        self::assertSame($paths, array_column(self::list($this->tool('get_site', new \stdClass())['pages']), 'path'));
        self::assertSame(array_map(static fn (string $path): string => $path === 'home' ? '/' : "/$path/", $paths), $this->sitemap());
        self::assertSame(['/', '/termine/', '/kontakt/', '/backstube/'], $this->menu('/'));
        self::assertSame(['Backstube Möwe – Brot &amp; Kuchen', 'Termine', 'Kontakt'], $this->listed('/kontakt/'));
    }

    public function testAnOrderIsOneChangeSetWithOnlyTheChangesItNeeds(): void
    {
        $this->order(null, [self::BACKSTUBE, self::KONTAKT, self::TERMINE]);

        $answer = $this->order(null, [self::BACKSTUBE, self::TERMINE, self::KONTAKT]);

        $live = self::decode($answer['body']);
        self::assertSame(['live', 2], [$live['result'], $live['seq']]);
        $entry = self::decode($this->read('content/.changes/log/0000/00000002.json'));
        self::assertSame([$live['id'], 'user:' . $this->owner['account']], [$entry['id'], $entry['author']]);
        self::assertSame([
            ['page' => self::TERMINE, 'field' => '$sort', 'before' => 3, 'after' => 2],
            ['page' => self::KONTAKT, 'field' => '$sort', 'before' => 2, 'after' => 3],
        ], $entry['changes']);
        self::assertSame([], glob("$this->site/content/.changes/pending/*") ?: []);

        $again = $this->order(null, [self::BACKSTUBE, self::TERMINE, self::KONTAKT]);
        self::assertSame([200, ['result' => 'unchanged']], [$again['status'], self::decode($again['body'])]);
        self::assertFileDoesNotExist("$this->site/content/.changes/log/0000/00000003.json");
    }

    public function testAnOrderOfOtherPagesThanTheFolderHoldsIsRefusedWithThoseThere(): void
    {
        $tree = $this->read('content/kontakt/page.json');
        $there = [self::BACKSTUBE, self::KONTAKT, self::TERMINE];
        $others = [
            'one is missing' => [null, [self::TERMINE, self::KONTAKT], $there],
            'one is twice' => [null, [self::TERMINE, self::KONTAKT, self::KONTAKT], $there],
            'the home Page' => [null, [self::TERMINE, self::KONTAKT, self::BACKSTUBE, self::HOME], $there],
            'one of another folder' => ['termine', [self::KONTAKT], [self::KURS]],
            'a folder that is not there' => ['weg', [self::KONTAKT], []],
        ];

        foreach ($others as $case => [$under, $pages, $now]) {
            $answer = $this->order($under, $pages);
            self::assertSame([409, 'otherPages', $now], [$answer['status'], self::decode($answer['body'])['code'], self::decode($answer['body'])['pages']], $case);
        }
        foreach ([['../storage', [self::KONTAKT]], [null, 'alle'], [null, ['kontakt']], [null, [1]], [7, [self::KONTAKT]]] as [$under, $pages]) {
            self::assertSame(400, $this->order($under, $pages)['status']);
        }
        self::assertSame($tree, $this->read('content/kontakt/page.json'));
    }

    public function testAnEditorMayOrderPagesAndAStrangerMayNot(): void
    {
        $this->createEditor($this->owner, 'ben@backstube-moewe.test', 'Roggen und Dinkel 42');
        $this->session = $this->login('ben@backstube-moewe.test', 'Roggen und Dinkel 42');

        self::assertSame(200, $this->order(null, [self::TERMINE, self::KONTAKT, self::BACKSTUBE])['status']);
        self::assertSame(401, $this->request('POST', '/panel/api/pages/order', ['Content-Type' => 'application/json'], '{"under": null, "pages": []}')['status']);
    }

    public function testRueckgaengigBringsBackTheOrderFromBefore(): void
    {
        $before = $this->read('content/kontakt/page.json');
        $id = self::decode($this->order(null, [self::TERMINE, self::KONTAKT, self::BACKSTUBE])['body'])['id'];

        $reverted = $this->api('POST', 'pages/' . self::KONTAKT . '/revert', ['id' => $id]);

        self::assertSame(200, $reverted['status'], $reverted['body']);
        self::assertSame(['/', '/backstube/', '/kontakt/', '/termine/'], $this->menu('/'));
        self::assertSame($before, $this->read('content/kontakt/page.json'));
        self::assertSame($id, self::decode($this->read('content/.changes/log/0000/00000002.json'))['reverts']);
    }

    public function testRueckgaengigLeavesAnOrderSomeoneGaveSince(): void
    {
        $id = self::decode($this->order(null, [self::TERMINE, self::KONTAKT, self::BACKSTUBE])['body'])['id'];
        $this->order(null, [self::KONTAKT, self::TERMINE, self::BACKSTUBE]);

        $reverted = $this->api('POST', 'pages/' . self::KONTAKT . '/revert', ['id' => $id]);

        self::assertSame([409, 'orderMoved'], [$reverted['status'], self::decode($reverted['body'])['code']]);
        self::assertSame(['/', '/kontakt/', '/termine/', '/backstube/'], $this->menu('/'));
        self::assertSame([], glob("$this->site/content/.changes/pending/*") ?: [], 'Nothing is left waiting for a decision.');
    }

    public function testAnOrderRendersEveryCachedPageThatShowsItAgain(): void
    {
        // Two folders under Termine, each with a Seite in it: their order decides the order of what is below.
        foreach (['frueh' => 'pg_01JFQ9FRVEH000000000000000', 'spaet' => 'pg_01JFQ9SPAET000000000000000'] as $folder => $id) {
            foreach (["termine/$folder" => [$id, 'termin'], "termine/$folder/info" => [str_replace('0000000', '1111111', $id), 'seite']] as $path => [$page, $template]) {
                mkdir("$this->site/content/$path");
                file_put_contents("$this->site/content/$path/page.json", json_encode(['format' => 2, 'id' => $page, 'template' => $template, 'status' => 'listed', 'fields' => ['title' => "Info $folder"]], JSON_THROW_ON_ERROR));
            }
        }
        self::assertSame(['Info frueh', 'Info spaet'], array_slice($this->listed('/kontakt/'), -2));
        self::assertFileExists("$this->site/cache/kontakt/index.html");

        $answer = $this->order('termine', ['pg_01JFQ9SPAET000000000000000', self::KURS, 'pg_01JFQ9FRVEH000000000000000']);

        self::assertSame(200, $answer['status'], $answer['body']);
        self::assertFileDoesNotExist("$this->site/cache/kontakt/index.html", 'Apache would go on serving the old order.');
        self::assertSame(['Info spaet', 'Info frueh'], array_slice($this->listed('/kontakt/'), -2));
    }

    public function testAPreviewShowsAnOrderThatIsNotLiveYet(): void
    {
        $set = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y01';
        @mkdir("$this->site/content/.changes/pending");
        file_put_contents("$this->site/content/.changes/pending/$set.json", json_encode(['id' => $set, 'status' => 'editing', 'rev' => 1, 'format' => 2, 'author' => 'user:' . $this->owner['account'], 'createdAt' => gmdate('Y-m-d\TH:i:s\Z'), 'changes' => [['page' => self::TERMINE, 'field' => '$sort', 'before' => null, 'after' => 1]]], JSON_THROW_ON_ERROR));
        $link = self::decode($this->api('POST', 'pages/' . self::TERMINE . '/preview-links')['body'])['link'];
        self::assertIsArray($link);
        $landing = $this->get((string) parse_url(self::str($link['url']), PHP_URL_PATH));
        $cookie = explode(';', $landing['headers']['set-cookie'])[0];

        self::assertSame(['/', '/termine/', '/backstube/', '/kontakt/'], $this->menu('/', ['Cookie' => $cookie]));
        self::assertSame(['/', '/backstube/', '/kontakt/', '/termine/'], $this->menu('/'));
    }

    public function testANewPageStandsInThePanelsListWhereItWillGoLive(): void
    {
        $this->order(null, [self::TERMINE, self::KONTAKT, self::BACKSTUBE]);

        $this->api('POST', 'pages', ['template' => 'seite', 'path' => 'termine/anfahrt', 'fields' => ['title' => 'Anfahrt']]);
        $this->api('POST', 'pages', ['template' => 'seite', 'path' => 'aktuelles', 'fields' => ['title' => 'Aktuelles']]);

        self::assertSame(['home', 'termine', 'termine/anfahrt', 'termine/brotbackkurs', 'kontakt', 'backstube', 'aktuelles'], $this->panelPaths());
    }

    public function testARollbackToAReleaseWithoutTheOrderDropsItAndTheStepUpChangesNothingElse(): void
    {
        file_put_contents("$this->site/storage/deploy.json", json_encode(['secret' => self::DEPLOY_SECRET], JSON_THROW_ON_ERROR));
        $before = $this->read('content/kontakt/page.json');
        $this->order(null, [self::TERMINE, self::KONTAKT, self::BACKSTUBE]);

        $down = $this->migrateTo(1);

        self::assertSame(200, $down['status'], $down['body']);
        self::assertSame(str_replace('"format": 2', '"format": 1', $before), $this->read('content/kontakt/page.json'), 'As the older release wrote it.');
        self::assertSame(200, $this->migrateTo(2)['status']);
        self::assertSame($before, $this->read('content/kontakt/page.json'));
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function migrateTo(int $format): array
    {
        $now = time();

        return $this->request('POST', '/_leporello/deploy/migrate', ['X-Leporello-Deploy' => "$now." . hash_hmac('sha256', self::RELEASE . "\n$now", self::DEPLOY_SECRET)], (string) json_encode(['to' => $format]));
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function api(string $method, string $path, mixed $body = null): array
    {
        return $this->request($method, "/panel/api/$path", ['Cookie' => $this->session['cookie'], 'X-Leporello-Csrf' => $this->session['csrf'], 'Content-Type' => 'application/json'], $body === null ? '' : (string) json_encode($body));
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function order(mixed $under, mixed $pages): array
    {
        return $this->api('POST', 'pages/order', ['under' => $under, 'pages' => $pages]);
    }

    /** @return list<mixed> the path of each Page in the panel's list */
    private function panelPaths(): array
    {
        return array_column(self::list(self::decode($this->api('GET', 'pages')['body'])['pages']), 'path');
    }

    /** @return list<string> the path of each URL in the sitemap */
    private function sitemap(): array
    {
        preg_match_all('~<loc>https://[^/]+([^<]*)</loc>~', $this->get('/sitemap.xml')['body'], $found);

        return $found[1];
    }

    /**
     * @param array<string, string> $headers
     * @return list<string> where each entry of the menu on $path leads
     */
    private function menu(string $path, array $headers = []): array
    {
        preg_match('~<nav>.*?</nav>~s', $this->get($path, $headers)['body'], $nav);
        preg_match_all('~href="([^"]*)"~', $nav[0] ?? '', $found);

        return $found[1];
    }

    /** @return list<string> the titles `$pages->of()` lists on $path */
    private function listed(string $path): array
    {
        $response = $this->get($path);
        self::assertSame(200, $response['status'], $this->serverLog());
        preg_match_all('~<li>([^<]*)</li>~', $response['body'], $found);

        return $found[1];
    }

    /** @return list<mixed> */
    private static function list(mixed $value): array
    {
        self::assertIsArray($value);

        return array_values($value);
    }
}
