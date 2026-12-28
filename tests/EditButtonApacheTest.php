<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Seam 2 on Apache: "Seite bearbeiten" on a public Page, for a browser that is logged in to the panel and for no one else. */
#[Group('apache')]
final class EditButtonApacheTest extends TestCase
{
    use SecondFactorLogin;
    use FirstAdmin;
    use PanelClient;
    use SchoolNews;
    use SearchPages;
    use ApacheWebspace {
        setUp as private setUpWebspace;
        startServer as private startApache;
    }

    private const string KURS_URL = '/termine/brotbackkurs/';
    private const string AWAY = '/_leporello/bearbeiten/weg';

    private function startServer(): void
    {
        $this->addSchoolNews($this->release());
        $this->startApache();
    }

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->createFirstAdmin(self::EMAIL, self::PASSWORD);
        $this->anna = $this->logIn();
    }

    public function testOnlyALoggedInBrowserGetsTheButtonAndTheCacheNeverHoldsIt(): void
    {
        $mark = $this->mark();
        $edited = $this->get(self::KURS_URL, ['Cookie' => $mark]);

        self::assertSame(200, $edited['status']);
        self::assertSame(self::KURS, self::opens($edited['body']));
        self::assertSame('private, no-store', $edited['headers']['cache-control']);
        self::assertSame('index.php', $this->lastServed());
        self::assertFileDoesNotExist("$this->site/cache/termine/brotbackkurs/index.html");

        $rendered = $this->get(self::KURS_URL)['body'];
        $cached = $this->get(self::KURS_URL)['body'];
        self::assertSame('cache/termine/brotbackkurs/index.html', $this->lastServed());
        self::assertSame([null, $rendered], [self::opens($cached), $cached]);
        self::assertStringNotContainsString('bearbeiten', $cached);

        // The cache is warm now, and the editor still gets past it.
        self::assertSame(self::KURS, self::opens($this->get(self::KURS_URL, ['Cookie' => $mark])['body']));
        self::assertStringNotContainsString('bearbeiten', (string) file_get_contents("$this->site/cache/termine/brotbackkurs/index.html"));
    }

    public function testTheButtonOpensThePageAtTheAddressAndNothingElseHasOne(): void
    {
        $mark = $this->mark();
        $news = json_decode((string) file_get_contents("$this->site/content/aktuelles/page.json"), true);
        self::assertIsArray($news);

        foreach (['/aktuelles/', '/aktuelles/seite-2/', '/aktuelles/oberstufe/'] as $path) {
            self::assertSame($news['id'], self::opens($this->get($path, ['Cookie' => $mark])['body']), $path);
        }
        self::assertSame(self::KURS, self::opens($this->get(self::KURS_URL . '?von=mail', ['Cookie' => $mark])['body']));
        foreach (['/gibt-es-nicht/' => 404, '/termine/brotbackkurs' => 301, '/sitemap.xml' => 200, '/aktuelles.xml' => 200] as $path => $status) {
            $answer = $this->get($path, ['Cookie' => $mark]);
            self::assertSame([$status, false], [$answer['status'], str_contains($answer['body'], 'leporello-edit')], $path);
        }
    }

    public function testTheButtonEndsWithTheSession(): void
    {
        $mark = $this->mark();
        self::assertSame(204, $this->api('POST', 'logout')['status']);

        $after = $this->get(self::KURS_URL, ['Cookie' => $mark]);

        self::assertNull(self::opens($after['body']));
        self::assertStringContainsString('leporello_edit=; Path=/; Max-Age=0', $after['headers']['set-cookie']);
        self::assertNull(self::opens($this->get(self::KURS_URL, ['Cookie' => 'leporello_edit=1'])['body']));
        self::assertNull(self::opens($this->get(self::KURS_URL, ['Cookie' => 'leporello_edit=..%2Faccounts%2Fx'])['body']));
    }

    public function testTheMarkOpensNothing(): void
    {
        $mark = explode('=', $this->mark())[1];

        self::assertSame(401, $this->get('/panel/api/pages', ['Cookie' => "leporello_session=$mark"])['status']);
        self::assertSame(401, $this->get('/panel/api/pages', ['Cookie' => "leporello_edit=$mark"])['status']);
        self::assertStringNotContainsString($mark, $this->get(self::KURS_URL, ['Cookie' => "leporello_edit=$mark"])['body']);
    }

    public function testTheButtonCanBePutAwayForTheDay(): void
    {
        $mark = $this->mark();
        $form = ['Cookie' => $mark, 'Content-Type' => 'application/x-www-form-urlencoded'];

        $away = $this->request('POST', self::AWAY, $form, 'zurueck=' . urlencode(self::KURS_URL));

        self::assertSame([303, self::KURS_URL], [$away['status'], $away['headers']['location']]);
        $put = explode(';', $away['headers']['set-cookie'])[0];
        self::assertStringStartsWith("$mark.", $put);
        self::assertNull(self::opens($this->get(self::KURS_URL, ['Cookie' => $put])['body']));
        // The panel leaves it away, and it is back once the day it names is over.
        self::assertArrayNotHasKey('set-cookie', $this->get('/panel/api/session', ['Cookie' => "{$this->anna['cookie']}; $put"])['headers']);
        self::assertSame(self::KURS, self::opens($this->get(self::KURS_URL, ['Cookie' => "$mark." . (time() - 1)])['body']));

        foreach (['https://example.org/', '//example.org/', '/\\example.org/', "/a\r\nX: y"] as $elsewhere) {
            self::assertSame('/', $this->request('POST', self::AWAY, $form, 'zurueck=' . urlencode($elsewhere))['headers']['location'], $elsewhere);
        }
    }

    /** The cookie the panel gives a browser whose login has none, as one from before an update. */
    private function mark(): string
    {
        $session = $this->get('/panel/api/session', ['Cookie' => $this->anna['cookie']]);
        self::assertSame(200, $session['status'], $session['body']);
        self::assertMatchesRegularExpression('/\Aleporello_edit=[0-9a-f]{64}; Path=\/; Max-Age=\d+; Secure; HttpOnly; SameSite=Lax\z/', $session['headers']['set-cookie']);

        return explode(';', $session['headers']['set-cookie'])[0];
    }

    /** The Page the button in $html opens, or null without a button. */
    private static function opens(string $html): ?string
    {
        return preg_match('~<leporello-edit .*?href="/panel/#/seiten/(pg_\w+)".*?</leporello-edit>~s', $html, $match) === 1 ? $match[1] : null;
    }
}
