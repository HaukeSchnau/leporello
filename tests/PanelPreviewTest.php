<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Seam 2: the panel's page preview. `GET pages/<id>/preview` renders the Page through the Site's own
 * Renderer with the editor's editing Change set applied in memory, as Publish would apply it, and
 * tags each Section with its path so the panel can select it.
 */
final class PanelPreviewTest extends TestCase
{
    use FirstAdmin;
    use Webspace {
        setUp as private setUpWebspace;
    }

    private const string EMAIL = 'anna@backstube-moewe.test';
    private const string PASSWORD = 'Sauerteig seit 1987';
    private const string BACKSTUBE = 'pg_01JFQ9ABSCHN1TTE0000000000';
    private const string HERO = 'se_01JFQA0HER0000000000000000';
    private const string ZEITEN = 'se_01JFQA0ZTS0000000000000000';
    private const string TEXT = 'se_01JFQA0TXT0000000000000000';
    private const string NEW = 'se_01JFQZNEW00000000000000000';

    /** @var array{cookie: string, csrf: string} */
    private array $anna;

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->createFirstAdmin(self::EMAIL, self::PASSWORD);
        $this->anna = $this->logIn();
    }

    public function testThePreviewRendersTheEditingSetAppliedAndLeavesTheLivePageAlone(): void
    {
        $new = ['id' => self::NEW, 'type' => 'oeffnungszeiten', 'variant' => 'tabelle', 'tone' => 'hell', 'fields' => ['titel' => 'Feiertage', 'zeiten' => null]];
        $saved = $this->api('PUT', 'pages/' . self::BACKSTUBE . '/change-set', ['rev' => 0, 'changes' => [
            ['field' => 'inhalt/' . self::TEXT, 'after' => null],
            ['field' => 'inhalt/' . self::NEW, 'after' => $new],
            ['field' => 'inhalt/' . self::ZEITEN . '/titel', 'after' => 'Sonntags zu'],
            ['field' => 'inhalt/$order', 'after' => [self::NEW, self::HERO, self::ZEITEN]],
        ]]);
        self::assertSame(200, $saved['status'], $saved['body']);

        $preview = $this->api('GET', 'pages/' . self::BACKSTUBE . '/preview');

        self::assertSame(200, $preview['status'], $preview['body']);
        self::assertStringStartsWith('text/html', $preview['headers']['content-type']);
        self::assertSame('no-store', $preview['headers']['cache-control']);
        self::assertSame('noindex', $preview['headers']['x-robots-tag']);
        self::assertStringContainsString("script-src 'none'", $preview['headers']['content-security-policy']);
        self::assertStringContainsString("frame-ancestors 'self'", $preview['headers']['content-security-policy']);
        self::assertSame(['inhalt/' . self::NEW, 'inhalt/' . self::HERO, 'inhalt/' . self::ZEITEN], self::sections($preview['body']), 'The Sections in the order the set gives them, the removed one gone.');
        self::assertStringContainsString('Sonntags zu', $preview['body']);
        self::assertStringContainsString('Feiertage', $preview['body']);
        self::assertStringContainsString('<section class="oeffnungszeiten" data-variant="tabelle" data-tone="hell" data-section="inhalt/' . self::NEW . '">', $preview['body']);

        $live = $this->get('/backstube/');
        self::assertSame(200, $live['status']);
        self::assertSame([], self::sections($live['body']), 'Visitors never get the panel\'s Section tags.');
        self::assertStringNotContainsString('Sonntags zu', $live['body']);
        self::assertStringContainsString('Unser Brot', $live['body']);
    }

    public function testWithoutAnEditingSetThePreviewIsTheLivePage(): void
    {
        $preview = $this->api('GET', 'pages/' . self::BACKSTUBE . '/preview');

        self::assertSame(200, $preview['status'], $preview['body']);
        self::assertSame(['inhalt/' . self::HERO, 'inhalt/' . self::ZEITEN, 'inhalt/' . self::TEXT], self::sections($preview['body']));
    }

    public function testANewPagePreviewsFromTheSetThatCreatesIt(): void
    {
        $created = $this->api('POST', 'pages', ['template' => 'abschnitte', 'path' => 'neu', 'fields' => ['title' => 'Ganz neu']]);
        self::assertSame(201, $created['status'], $created['body']);
        $id = self::decode($created['body'])['id'];
        self::assertIsString($id);

        $preview = $this->api('GET', "pages/$id/preview");

        self::assertSame(200, $preview['status'], $preview['body']);
        self::assertStringContainsString('Ganz neu', $preview['body']);
    }

    public function testThePreviewNeedsASession(): void
    {
        self::assertSame(401, $this->request('GET', '/panel/api/pages/' . self::BACKSTUBE . '/preview')['status']);
        self::assertSame(404, $this->api('GET', 'pages/pg_01JFQ9N0THERE0000000000000/preview')['status']);
    }

    /** @return list<string> the Section paths the HTML tags, in document order */
    private static function sections(string $html): array
    {
        preg_match_all('/data-section="([^"]*)"/', $html, $matches);

        return $matches[1];
    }

    /** @return array{cookie: string, csrf: string} */
    private function logIn(): array
    {
        $login = $this->request('POST', '/panel/api/login', ['Content-Type' => 'application/json'], (string) json_encode(['email' => self::EMAIL, 'password' => self::PASSWORD]));
        self::assertSame(200, $login['status'], $login['body']);
        if (preg_match('/\Aleporello_session=([^;]*)/', $login['headers']['set-cookie'], $match) !== 1) {
            self::fail('The login sets no session cookie.');
        }
        $csrf = self::decode($login['body'])['csrf'];
        self::assertIsString($csrf);

        return ['cookie' => 'leporello_session=' . $match[1], 'csrf' => $csrf];
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function api(string $method, string $path, mixed $body = null): array
    {
        $headers = ['Cookie' => $this->anna['cookie'], ...($method === 'GET' ? [] : ['X-Leporello-Csrf' => $this->anna['csrf'], 'Content-Type' => 'application/json'])];

        return $this->request($method, "/panel/api/$path", $headers, $body === null ? '' : (string) json_encode($body, JSON_UNESCAPED_UNICODE));
    }
}
