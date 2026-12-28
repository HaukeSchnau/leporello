<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Seam 2: the starter Site on a webspace. Its Pages and the Kit preview render, and nothing they
 * show makes a visitor's browser ask another host for anything.
 */
final class StarterWebspaceTest extends TestCase
{
    use Webspace;
    use SecondFactorLogin;
    use FirstAdmin;

    private const string EMAIL = 'anna@backstube-moewe.test';
    private const string PASSWORD = 'Sauerteig seit 1987';

    protected static function siteFixture(): string
    {
        return dirname(__DIR__) . '/starter';
    }

    public function testTheKitPreviewNeedsALoginAndIsKeptOutOfSearchEngines(): void
    {
        $kit = $this->get('/panel/kit/');

        self::assertSame(401, $kit['status']);
        self::assertSame('noindex', $kit['headers']['x-robots-tag'] ?? null);
        self::assertSame('private, no-store', $kit['headers']['cache-control'] ?? null);
        self::assertStringContainsString('<a href="/panel/">', $kit['body']);
        self::assertStringNotContainsString('<section', $kit['body']);
    }

    /** Every sample shows at its own `$now`, so its dated entries still show long after their dates passed. */
    public function testTheKitPreviewShowsEverySectionTypeInEveryVariantAndToneFromItsSampleContent(): void
    {
        $this->restartServer(['LEPORELLO_TEST_NOW' => '2035-06-01T10:00:00Z']);
        $kit = $this->get('/panel/kit/', ['Cookie' => $this->logIn()]);

        self::assertSame(200, $kit['status'], $kit['body']);
        preg_match_all('/ id="([^"]+)"/', $kit['body'], $ids);
        self::assertSame([], array_keys(array_filter(array_count_values($ids[1]), static fn (int $times): bool => $times > 1)), 'Each Section shows the same sample, but no ID twice.');
        self::assertSame('noindex', $kit['headers']['x-robots-tag'] ?? null);
        self::assertSame('private, no-store', $kit['headers']['cache-control'] ?? null);
        self::assertStringContainsString('<meta name="robots" content="noindex">', $kit['body']);
        self::assertStringContainsString($this->read('releases/test/build/stylesheet.html'), $kit['body']);

        $sections = $this->sections($kit['body']);
        $expected = [];
        foreach ([
            'hero' => ['geteilt', 'gross', 'schlicht'], 'oeffnungszeiten' => ['tabelle', 'kompakt'], 'aktuelles' => ['karten', 'liste'], 'termine' => ['liste', 'karten'],
            'karte' => ['liste', 'kacheln'], 'kontakt' => ['spalten', 'schlicht'], 'zitat' => ['gross', 'seitlich'], 'bildreihe' => ['drei', 'gross'],
            'text' => ['normal', 'zentriert'], 'bild' => ['breit', 'schmal'], 'faq' => ['liste', 'spalten'],
        ] as $type => $variants) {
            foreach ($variants as $variant) {
                array_push($expected, "$type $variant hell", "$type $variant dunkel");
            }
        }
        self::assertSame($expected, array_keys($sections));

        $sample = fn (string $type): array => self::decode($this->read("releases/test/site/sections/$type.sample.json"));
        $first = static fn (array $sample, string $list, string $field): string => is_array($sample[$list]) && is_array($sample[$list][0]) && is_array($sample[$list][0]['fields']) && is_string($sample[$list][0]['fields'][$field])
            ? $sample[$list][0]['fields'][$field] : self::fail("The sample has no $list with a $field.");
        $text = static fn (array $sample, string $field): string => is_string($sample[$field]) ? $sample[$field] : self::fail("The sample has no $field.");
        $fragen = $sample('faq')['fragen'];
        $bilder = $sample('bildreihe')['bilder'];
        self::assertIsArray($fragen);
        self::assertIsArray($bilder);
        $shows = [
            'hero' => [htmlspecialchars($text($sample('hero'), 'titel'))],
            'oeffnungszeiten' => [htmlspecialchars($first($sample('oeffnungszeiten'), 'zeiten', 'tage')), '>24.–26. Dezember 2026</span>'],
            'aktuelles' => ['<a href="#">Neu: Möwenkruste</a>', '>16. November 2026</time>'],
            'termine' => ['<a href="#">Brotbackkurs für Einsteiger</a>', '>20. Februar 2027, 10:00 Uhr</time>', 'ausgebucht'],
            'karte' => [htmlspecialchars($first($sample('karte'), 'sorten', 'name')), '4,80 €'],
            'kontakt' => [htmlspecialchars($text($sample('kontakt'), 'adresse'))],
            'zitat' => [htmlspecialchars($text($sample('zitat'), 'text'))],
            'bildreihe' => ['<picture '],
            'text' => [htmlspecialchars($text($sample('text'), 'titel'))],
            'bild' => ['<picture '],
            'faq' => ['<details class="faq-frage">'],
        ];
        foreach ($sections as $key => $html) {
            $type = explode(' ', $key)[0];
            foreach ($shows[$type] as $shown) {
                self::assertStringContainsString($shown, $html, $key);
            }
        }
        self::assertSame(count($fragen), substr_count($sections['faq liste hell'], '<details class="faq-frage">'));
        self::assertSame(count($bilder), substr_count($sections['bildreihe drei hell'], '<picture '));
        self::assertStringContainsString('<p class="kit-label">Termine · Liste · Hell · Stand 21. Dezember 2026, 10:00 Uhr</p>', $kit['body']);
        self::assertStringContainsString('<picture ', $sections['hero geteilt hell'], 'The hero shows its photo beside the text.');
        self::assertStringNotContainsString('<picture ', $sections['hero schlicht hell'], 'Nur Text shows no photo.');
    }

    public function testEveryPageHasASearchBoxForItsLanguageAndLoadsTheSearchClientServedAsJavaScriptForAYear(): void
    {
        foreach (['/', '/termine/', '/termine/brotbackkurs/'] as $path) {
            $page = $this->get($path);
            self::assertSame(200, $page['status'], $path);
            self::assertStringContainsString('<form class="suche" role="search" data-search="/search/de/" hidden', $page['body'], $path);
            if (preg_match('~<script type="module" src="(/assets/search\.[0-9a-f]{16}\.js)"></script>~', $page['body'], $script) !== 1) {
                self::fail("$path loads no search client.");
            }

            $client = $this->get($script[1]);

            self::assertSame(200, $client['status']);
            self::assertSame('text/javascript; charset=utf-8', $client['headers']['content-type']);
            self::assertSame('public, max-age=31536000, immutable', $client['headers']['cache-control']);
            self::assertSame((string) file_get_contents(dirname(__DIR__) . '/js/search.min.js'), $client['body'], 'The Site serves the client the package ships.');
        }
    }

    public function testTheHomeAndATerminPageRenderAndNothingOnThemLoadsFromAnotherHost(): void
    {
        $home = $this->get('/');
        $termin = $this->get('/termine/brotbackkurs/');
        $kit = $this->get('/panel/kit/', ['Cookie' => $this->logIn()]);

        self::assertSame(200, $home['status'], $home['body']);
        self::assertSame(200, $termin['status'], $termin['body']);
        self::assertSame(200, $kit['status'], $kit['body']);
        self::assertStringContainsString(' class="hero" data-variant="', $home['body']);
        self::assertStringContainsString('<h1 data-field="title">Brotbackkurs für Einsteiger</h1>', $termin['body']);
        self::assertMatchesRegularExpression('~<nav><a href="/">[^<]+</a><a href="/aktuelles/">Aktuelles</a><a href="/termine/">Termine</a></nav>~', $home['body'], 'The menu lists the top-level Pages.');
        self::assertSame(200, $this->get('/termine/')['status']);

        $loaded = [];
        foreach (['/' => $home['body'], '/termine/brotbackkurs/' => $termin['body'], '/panel/kit/' => $kit['body']] as $path => $html) {
            foreach (self::htmlUrls($html) as $url) {
                $loaded[] = [$path, $url];
            }
        }
        $stylesheets = array_filter($loaded, static fn (array $use): bool => str_ends_with($use[1], '.css'));
        self::assertNotSame([], $stylesheets);
        foreach (array_unique(array_column($stylesheets, 1)) as $url) {
            $css = $this->get($url);
            self::assertSame(200, $css['status'], $url);
            preg_match_all('~url\(\s*["\']?([^"\')]+)~', $css['body'], $found);
            self::assertNotSame([], $found[1], 'The theme loads its fonts.');
            foreach ($found[1] as $asset) {
                $loaded[] = [$url, self::resolve($url, $asset)];
            }
        }

        foreach ($loaded as [$from, $url]) {
            if (preg_match('~\A(?:tel:|mailto:|#)~', $url) === 1) {
                // Calls and mails open an app, and a fragment stays on the page; the browser loads nothing.
                continue;
            }
            if (preg_match('~\A(?:[a-z][a-z0-9+.-]*:)?//([^/:?#]+)~i', $url, $host) === 1) {
                self::assertSame(self::HOST, strtolower($host[1]), "$from names $url, which is on another host");
                continue;
            }
            self::assertStringStartsWith('/', $url, "$from names $url");
            if (str_starts_with($url, '/media/')) {
                // PHP's test server does not serve the media folder; Apache does, from these files. A document's address has its title behind the file's name.
                self::assertFileExists($this->site . preg_replace('~/([0-9a-f]{16})/[^/]+\.pdf\z~', '/$1.pdf', (string) parse_url($url, PHP_URL_PATH)), "$from names $url");
            } else {
                self::assertSame(200, $this->get($url)['status'], "$from names $url");
            }
        }
    }

    public function testVisitorsSubscribeToTheEventsAndPageThroughTheNews(): void
    {
        // The Möwenkruste is the only news that never leaves the list.
        $this->restartServer(['LEPORELLO_TEST_NOW' => '2027-06-01T10:00:00Z']);
        self::assertStringContainsString('href="webcal://backstube-moewe.test/termine.ics"', $this->get('/termine/')['body']);
        $calendar = $this->get('/termine.ics');
        self::assertSame('text/calendar; charset=utf-8', $calendar['headers']['content-type'] ?? null);
        self::assertSame(3, substr_count($calendar['body'], "BEGIN:VEVENT\r\n"));

        self::assertStringNotContainsString('aktuelles-seiten', $this->get('/aktuelles/')['body'], 'So few need no second page.');
        for ($i = 1; $i <= 10; $i++) {
            $page = ['format' => 2, 'id' => sprintf('pg_01JFQ9NEWS%016d', $i), 'template' => 'neuigkeit', 'status' => 'listed', 'fields' => ['title' => "Neues $i", 'datum' => '2026-01-01', 'bis' => null, 'kurztext' => null, 'inhalt' => null]];
            mkdir("$this->site/content/aktuelles/neues-$i");
            file_put_contents("$this->site/content/aktuelles/neues-$i/page.json", json_encode($page, JSON_THROW_ON_ERROR));
        }
        self::assertSame(0, $this->leporello(['adopt'])[0]);
        self::assertStringContainsString('<a href="/aktuelles/seite-2/">2</a>', $this->get('/aktuelles/')['body']);
        self::assertSame(1, substr_count($this->get('/aktuelles/seite-2/')['body'], 'class="aktuelles-eintrag"'));
    }

    public function testTheHeadSaysWhatThePageHasForSearchEnginesAndSharedLinks(): void
    {
        $home = $this->get('/')['body'];
        self::assertStringContainsString("<meta name=\"description\" content=\"Sauerteig, Steinofen und Zeit.\nJeden Morgen ab sieben Uhr.\">", $home, 'The hero\'s text stands in for a Kurztext.');
        self::assertStringContainsString('<link rel="canonical" href="https://backstube-moewe.test/">', $home);
        self::assertMatchesRegularExpression('~<meta property="og:image" content="https://backstube-moewe\.test/media/md_[0-9A-Z]{26}/[0-9a-f]{16}\.jpg">~', $home);

        $termin = $this->get('/termine/brotbackkurs/')['body'];
        self::assertStringContainsString('<meta property="og:title" content="Brotbackkurs für Einsteiger">', $termin);
        self::assertStringContainsString('<meta property="og:url" content="https://backstube-moewe.test/termine/brotbackkurs/">', $termin);
        self::assertStringContainsString('<meta name="description" content="In drei Stunden backst du dein eigenes Sauerteigbrot. Noch vier Plätze frei.">', $termin);

        self::assertStringNotContainsString('description', explode('</head>', $this->get('/termine/')['body'])[0], 'A Page without such a text has no empty description.');
    }

    /** @return string the Cookie header of a fresh session of the first admin */
    private function logIn(): string
    {
        if (!is_dir("$this->site/storage/accounts")) {
            $this->createFirstAdmin(self::EMAIL, self::PASSWORD);
        }
        $login = $this->finishLogin($this->request('POST', '/panel/api/login', ['Content-Type' => 'application/json'], (string) json_encode(['email' => self::EMAIL, 'password' => self::PASSWORD])), self::EMAIL);
        if (preg_match('/\Aleporello_session=[^;]*/', $login['headers']['set-cookie'], $cookie) !== 1) {
            self::fail('The login sets no session cookie.');
        }

        return $cookie[0];
    }

    /** @return array<string, string> each Section's inner HTML by its type, Variant and Tone */
    private function sections(string $html): array
    {
        preg_match_all('~<section id="se_[0-9A-Z]{26}" class="([a-z0-9-]+)" data-variant="([a-z0-9-]+)" data-tone="([a-z0-9-]+)">(.*?)</section>~s', $html, $found, PREG_SET_ORDER);
        $sections = [];
        foreach ($found as [, $type, $variant, $tone, $inner]) {
            $sections["$type $variant $tone"] = $inner;
        }

        return $sections;
    }

    /** @return list<string> every URL an element of $html names for the browser to load or follow */
    private static function htmlUrls(string $html): array
    {
        preg_match_all('~\s(?:src|href|action|poster|data)="([^"]*)"~', $html, $single);
        preg_match_all('~\ssrcset="([^"]*)"~', $html, $sets);
        $urls = $single[1];
        foreach ($sets[1] as $set) {
            foreach (explode(',', $set) as $candidate) {
                $urls[] = (string) strtok(trim($candidate), ' ');
            }
        }

        return array_map(static fn (string $url): string => html_entity_decode($url, ENT_QUOTES | ENT_HTML5), $urls);
    }

    /** $url as the browser resolves it against the stylesheet at $base, a path on this Site. */
    private static function resolve(string $base, string $url): string
    {
        if (preg_match('~\A(?:[a-z][a-z0-9+.-]*:|/)~i', $url) === 1) {
            return $url;
        }

        return dirname($base) . '/' . $url;
    }
}
