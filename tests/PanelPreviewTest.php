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
    use EditingTab;
    use Editors;
    use FirstAdmin;
    use SecondFactorLogin;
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

    /** What the renderer marks a value with while it renders, in UTF-8: U+FDD0 to U+FDEF, which no text uses. */
    private const string NONCHARACTERS = '/\xEF\xB7[\x90-\xAF]/';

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
        self::assertStringContainsString('<section id="' . self::NEW . '" class="oeffnungszeiten" data-variant="tabelle" data-tone="hell" data-section="inhalt/' . self::NEW . '">', $preview['body']);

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

    public function testAPreviewThatFailsSaysThatThePageIsSavedAndWhoCanFixIt(): void
    {
        $template = $this->release() . '/site/templates/abschnitte.php';
        self::assertFileExists($template);
        file_put_contents($template, "<?php\nthrow new \\RuntimeException('Kaputt in ' . __FILE__);\n");
        $this->createEditor($this->anna, 'ben@backstube-moewe.test', 'Roggenmisch seit 1987');
        $ben = $this->logIn('ben@backstube-moewe.test', 'Roggenmisch seit 1987')['cookie'];

        foreach (['an admin' => $this->anna['cookie'], 'an editor' => $ben] as $who => $cookie) {
            $preview = $this->request('GET', '/panel/api/pages/' . self::BACKSTUBE . '/preview', ['Cookie' => $cookie]);

            self::assertSame(422, $preview['status'], $preview['body']);
            self::assertStringContainsString('Die Seite ist gespeichert', $preview['body'], $who);
            self::assertStringContainsString('wer eure Website betreut', $preview['body'], $who);
            self::assertSame($who === 'an admin', str_contains($preview['body'], 'site/templates/abschnitte.php:2'), "$who: {$preview['body']}");
            self::assertStringNotContainsString($this->site, $preview['body'], 'No path of the host reaches the page.');
            self::assertStringNotContainsString('Kaputt', $preview['body']);
        }
        self::assertStringContainsString("Kaputt in $template", $this->serverLog());
    }

    public function testAnAdminReadsWhichSectionKeepsThePreviewFromShowing(): void
    {
        file_put_contents($this->release() . '/site/sections/hero.php', "<?php\n\nthrow new \\RuntimeException('Kaputt.');\n");

        $preview = $this->api('GET', 'pages/' . self::BACKSTUBE . '/preview');

        self::assertSame(422, $preview['status']);
        self::assertStringContainsString('site/sections/hero.php:3', $preview['body']);
    }

    public function testThePreviewsStylesMeasureTheScreenThePanelNamesNotTheFrame(): void
    {
        file_put_contents($this->release() . '/site/templates/abschnitte.php', '<style>p { margin-top: 5vh }</style><div style="min-height: calc(100svh - 4rem)">100vh hoch</div>');
        $bundle = (glob($this->release() . '/build/assets/site.*.css') ?: [''])[0];
        $picture = "\n.b { background: url(data:image/png;base64," . str_repeat('/9j/4AAQSkZJRgABAQ', 20_000) . ") }\n";
        file_put_contents($bundle, <<<'CSS'
            .w-100vh { background: url(bild-100vh.png); height: 100vh; margin-top: -2.5dvh; width: 50vw } /* 1vh */
            @media (min-width: 10px) and (min-height: 50vh) { .a::before { content: "100vh"; height: 10vmax; margin: -10vmin } }
            /* a; b */ html, body { height: 100% } html p { height: 100% }
            @layer base { html { height: 100%; & p { height: 100% } } } .h-\[100vh\], [data-h=50vh] { height: 1vh }
            .c { background: url("data:image/svg+xml,<g transform='rotate(45)'/>") } .d { height: 2vh }
            CSS . $picture);

        $preview = $this->api('GET', 'pages/' . self::BACKSTUBE . '/preview')['body'];

        self::assertStringContainsString('<style>p { margin-top: calc(var(--leporello-vh, 1vh) * 5) }</style>', $preview);
        self::assertStringContainsString('<div style="min-height: calc(calc(var(--leporello-vh, 1vh) * 100) - 4rem)">100vh hoch</div>', $preview);
        if (preg_match('~href="(/assets/site\.[0-9a-f]{16}\.css)(\?vorschau=[0-9a-f]{8})"~', $preview, $link) !== 1) {
            self::fail("The preview links no bundle of its own: $preview");
        }
        $css = $this->get("$link[1]$link[2]");
        self::assertSame(200, $css['status']);
        self::assertSame('public, max-age=31536000, immutable', $css['headers']['cache-control'], 'The address names the bundle and what turns it into this.');
        $older = $this->get("$link[1]?vorschau");
        self::assertSame([200, 'no-cache'], [$older['status'], $older['headers']['cache-control']], 'An address without that may say something else after an update.');
        self::assertSame(<<<'CSS'
            .w-100vh { background: url(bild-100vh.png); height: calc(var(--leporello-vh, 1vh) * 100); margin-top: calc(var(--leporello-vh, 1vh) * -2.5); width: 50vw } /* 1vh */
            @media (min-width: 10px) and (min-height: 50vh) { .a::before { content: "100vh"; height: calc(max(1vw, var(--leporello-vh, 1vh)) * 10); margin: calc(min(1vw, var(--leporello-vh, 1vh)) * -10) } }
            /* a; b */ html, body { height: calc(var(--leporello-vh, 1vh) * 100) } html p { height: 100% }
            @layer base { html { height: calc(var(--leporello-vh, 1vh) * 100); & p { height: 100% } } } .h-\[100vh\], [data-h=50vh] { height: calc(var(--leporello-vh, 1vh) * 1) }
            .c { background: url("data:image/svg+xml,<g transform='rotate(45)'/>") } .d { height: calc(var(--leporello-vh, 1vh) * 2) }
            CSS . $picture, $css['body']);
        self::assertSame(file_get_contents($bundle), $this->get($link[1])['body'], 'Visitors get the bundle as it was built.');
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

    public function testANewPageHasItsPlaceAmongTheOthersInItsOwnPreviewAlone(): void
    {
        file_put_contents($this->release() . '/site/templates/seite.php', <<<'PHP'
            <?php $names = static fn (array $pages): string => implode(', ', array_map(static fn ($page): string => (string) $page->title(), $pages)) ?>
            <nav><?= $names($page->ancestors()) ?> › <?= $page->title ?></nav>
            <p><?= $names($page->siblings()) ?></p>
            <a href="<?= $page->url() ?>">hier</a>
            PHP);
        $id = self::decode($this->api('POST', 'pages', ['template' => 'seite', 'path' => 'kontakt/anfahrt', 'fields' => ['title' => 'Anfahrt']])['body'])['id'];
        self::assertIsString($id);
        self::decode($this->api('POST', 'pages', ['template' => 'seite', 'path' => 'kontakt/parken', 'fields' => ['title' => 'Parken']])['body']);

        $preview = $this->api('GET', "pages/$id/preview");

        self::assertSame(200, $preview['status'], $preview['body']);
        self::assertStringContainsString('<nav>Kontakt ›', $preview['body']);
        self::assertStringContainsString('href="/kontakt/anfahrt/"', $preview['body']);
        self::assertStringNotContainsString('Parken', $preview['body'], 'Another draft is not part of this one.');
        self::assertStringNotContainsString('Anfahrt', $this->api('GET', 'pages/pg_01JFQ9K0NTAKT0000000000000/preview')['body']);
        self::assertSame(404, $this->get('/kontakt/anfahrt/')['status']);
    }

    public function testThePreviewTagsTheElementThatShowsATextWithItsField(): void
    {
        $html = $this->api('GET', 'pages/' . self::BACKSTUBE . '/preview')['body'];

        // The Section template's own data-field stays as it is; the renderer adds its tag beside it.
        self::assertSame(['Über die Backstube'], self::tagged($html, 'title'), 'The <title> and the menu carry no tag, since nobody edits there.');
        self::assertSame(['Brot vom Hafen'], self::tagged($html, 'inhalt/' . self::HERO . '/titel'));
        self::assertSame(['Mo–Fr'], self::tagged($html, 'inhalt/' . self::ZEITEN . '/zeiten/it_01JFQA0Z1T0000000000000000/tage'));
        self::assertSame(['Montags backen wir nur Brot.'], self::tagged($html, 'inhalt/' . self::TEXT . '/text/em_01JFQA0H1NWE1S000000000000/text'));
        // An empty time prints the template's own word, which belongs to no Field.
        self::assertSame([], self::tagged($html, 'inhalt/' . self::ZEITEN . '/zeiten/it_01JFQA0Z2T0000000000000000/zeit'));
        self::assertStringContainsString('<dd>geschlossen</dd>', $html);
        // Rich text is tagged on the element that holds nothing else, and names where each Embed starts and ends.
        self::assertMatchesRegularExpression('~<div [^>]*data-leporello-field="inhalt/' . self::TEXT . '/text"><h2 id="unser-brot">Unser Brot</h2><!--leporello:em_01JFQA0H1NWE1S000000000000--><aside~', $html);
        self::assertStringContainsString('</aside>' . "\n" . '<!--/leporello:em_01JFQA0H1NWE1S000000000000-->', $html);
        // An image carries its tag itself, so no element comes between it and the template's CSS.
        self::assertMatchesRegularExpression('~</h2>\s*<picture [^>]*><img data-leporello-field="inhalt/' . self::HERO . '/bild" ~', $html);
        self::assertDoesNotMatchRegularExpression(self::NONCHARACTERS, $html);
    }

    public function testATextBesideOtherMarkupIsTaggedAloneAndAnAlteredOneNotAtAll(): void
    {
        file_put_contents($this->release() . '/site/templates/seite.php', <<<'PHP'
            <h1 title="<?= $page->title ?>"><?= mb_strtoupper((string) $page->title) ?></h1>
            <p>Du liest <?= $page->title ?>, viel Spaß.</p>
            <p>
              <?= $page->title ?>
            </p>
            <textarea><?= $page->title ?></textarea>
            <!-- <?= $page->title ?> -->
            <p class="kurz"><?= mb_substr((string) $page->title, 0, 5) ?></p>
            <?php if ((string) $page->title === ''): ?><p>leer</p><?php endif ?>
            PHP);

        $html = $this->api('GET', 'pages/pg_01JFQ9K0NTAKT0000000000000/preview')['body'];

        self::assertStringContainsString('<h1 title="Kontakt">KONTAKT</h1>', $html);
        self::assertStringContainsString('<p>Du liest <span data-leporello-field="title">Kontakt</span>, viel Spaß.</p>', $html);
        self::assertMatchesRegularExpression('~<p data-leporello-field="title">\s*Kontakt\s*</p>~', $html);
        self::assertStringContainsString('<textarea>Kontakt</textarea>', $html);
        self::assertStringContainsString('<!-- Kontakt -->', $html);
        self::assertStringContainsString('<p class="kurz">', $html);
        self::assertStringNotContainsString('leer', $html);
        self::assertCount(2, self::tagged($html, 'title'));

        // Broken lines are still the whole text.
        file_put_contents($this->release() . '/site/templates/termin.php', '<p><?= nl2br((string) $page->untertitel) ?></p>');
        self::assertStringContainsString(
            "<p data-leporello-field=\"untertitel\">Sauerteig von Grund auf<br />\nmit Anna aus der Backstube</p>",
            $this->api('GET', 'pages/pg_01JFQ9BR0T0000000000000000/preview')['body'],
        );
        self::assertDoesNotMatchRegularExpression(self::NONCHARACTERS, $html);
    }

    /** The panel leads from a text the template altered, or one of another Page, to where it is kept. */
    public function testThePreviewSaysWhereEachTextATemplateReadIsKept(): void
    {
        file_put_contents($this->release() . '/site/templates/seite.php', <<<'PHP'
            <h1><?= mb_strtoupper($page->title->raw()) ?></h1>
            <?php foreach ($pages->of(\Site\TerminPage::class) as $termin): ?>
            <p class="termin"><?= $termin->title ?>, <?= $termin->start->format('j. F') ?>, <?= $termin->kategorie?->label() ?>, <?= $termin->preis ?></p>
            <?php endforeach ?>
            PHP);
        $contact = 'pg_01JFQ9K0NTAKT0000000000000';
        $class = 'pg_01JFQ9BR0T0000000000000000';

        $html = $this->api('GET', "pages/$contact/preview")['body'];

        if (preg_match('~<script type="application/json" data-leporello-texts>(.*?)</script>~s', $html, $match) !== 1) {
            self::fail("The preview carries no texts: $html");
        }
        $texts = json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($texts);
        self::assertContains(['title', 'Kontakt'], $texts, 'The open Page\'s own, though the template altered it.');
        foreach (['title' => 'Brotbackkurs', 'start' => '14. Februar', 'kategorie' => 'Kurs'] as $field => $text) {
            self::assertContains(["$class/$field", $text], $texts);
        }
        self::assertStringContainsString('<p class="termin">Brotbackkurs, 14. Februar, Kurs, ', $html, 'What another Page says has no tag and no marker.');
        self::assertDoesNotMatchRegularExpression(self::NONCHARACTERS, $html);
        self::assertStringNotContainsString('leporello-texts', $this->get('/kontakt/')['body'], 'No visitor gets them.');
    }

    public function testFieldTagsNeverLeaveThePreview(): void
    {
        $saved = $this->api('PUT', 'pages/' . self::BACKSTUBE . '/change-set', ['rev' => 0, 'changes' => [['field' => 'title', 'after' => 'Neue Backstube']]]);
        self::assertSame(200, $saved['status'], $saved['body']);
        self::assertStringContainsString('data-leporello-field', $this->api('GET', 'pages/' . self::BACKSTUBE . '/preview')['body']);

        $live = $this->get('/backstube/')['body'];
        self::assertStringContainsString('Über die Backstube', $live);
        $cached = file_get_contents("$this->site/cache/backstube/index.html");
        self::assertIsString($cached, 'The visit stored the Page in the HTML cache.');
        $link = self::decode($this->api('POST', 'pages/' . self::BACKSTUBE . '/preview-links')['body']);
        self::assertIsArray($link['link']);
        self::assertIsString($link['link']['url']);
        $landing = $this->request('GET', (string) parse_url($link['link']['url'], PHP_URL_PATH));
        $shared = $this->request('GET', '/backstube/', ['Cookie' => explode(';', $landing['headers']['set-cookie'])[0]])['body'];
        self::assertStringContainsString('Neue Backstube', $shared, 'The preview link shows the draft.');

        foreach (['live' => $live, 'cached' => $cached, 'preview link' => $shared] as $where => $html) {
            self::assertStringNotContainsString('leporello-field', $html, $where);
            self::assertStringNotContainsString('leporello:', $html, $where);
            self::assertDoesNotMatchRegularExpression(self::NONCHARACTERS, $html, $where);
        }
    }

    public function testThePanelLetsAFrameShowNothingButPreviews(): void
    {
        $dist = dirname(__DIR__) . '/panel/dist/index.html';
        if (!is_file($dist)) {
            self::markTestSkipped('The panel is not built here. The panel-browser check covers it.');
        }

        $policy = $this->get('/panel/')['headers']['content-security-policy'];

        $api = self::HOST . strrchr($this->address, ':') . '/panel/api';
        self::assertStringContainsString("frame-src $api/pages/ $api/drafts/ $api/proposals/;", $policy);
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

    /** @return list<string> the text of each element the renderer tags with the Field $path */
    private static function tagged(string $html, string $path): array
    {
        preg_match_all('~<[a-z0-9]+[^>]* data-leporello-field="' . preg_quote($path, '~') . '"[^>]*>([^<]*)<~', $html, $matches);

        return array_map(trim(...), $matches[1]);
    }

    /** @return array{cookie: string, csrf: string} */
    private function logIn(string $email = self::EMAIL, string $password = self::PASSWORD): array
    {
        $login = $this->finishLogin($this->request('POST', '/panel/api/login', ['Content-Type' => 'application/json'], (string) json_encode(['email' => $email, 'password' => $password])), $email);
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

        $body = $this->namingItsSet($this->anna['cookie'], $path, $body);

        return $this->seeing($this->anna['cookie'], $path, $this->request($method, "/panel/api/$path", $headers, $body === null ? '' : (string) json_encode($body, JSON_UNESCAPED_UNICODE)));
    }
}
