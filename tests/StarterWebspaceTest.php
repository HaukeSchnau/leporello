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

    public function testTheKitPreviewShowsEverySectionTypeInEveryVariantAndToneFromItsSampleContent(): void
    {
        $kit = $this->get('/panel/kit/', ['Cookie' => $this->logIn()]);

        self::assertSame(200, $kit['status'], $kit['body']);
        self::assertSame('noindex', $kit['headers']['x-robots-tag'] ?? null);
        self::assertSame('private, no-store', $kit['headers']['cache-control'] ?? null);
        self::assertStringContainsString('<meta name="robots" content="noindex">', $kit['body']);
        self::assertStringContainsString($this->read('releases/test/build/stylesheet.html'), $kit['body']);

        $sections = $this->sections($kit['body']);
        self::assertSame([
            'hero geteilt hell', 'hero geteilt dunkel', 'hero gross hell', 'hero gross dunkel', 'hero schlicht hell', 'hero schlicht dunkel',
            'text normal hell', 'text normal dunkel', 'text zentriert hell', 'text zentriert dunkel',
            'bild breit hell', 'bild breit dunkel', 'bild schmal hell', 'bild schmal dunkel',
            'faq liste hell', 'faq liste dunkel', 'faq spalten hell', 'faq spalten dunkel',
        ], array_keys($sections));

        $hero = self::decode($this->read('releases/test/site/sections/hero.sample.json'))['titel'];
        $text = self::decode($this->read('releases/test/site/sections/text.sample.json'))['titel'];
        $fragen = self::decode($this->read('releases/test/site/sections/faq.sample.json'))['fragen'];
        self::assertIsString($hero);
        self::assertIsString($text);
        self::assertIsArray($fragen);
        foreach ($sections as $key => $html) {
            match (explode(' ', $key)[0]) {
                'hero' => self::assertStringContainsString(htmlspecialchars($hero), $html, $key),
                'text' => self::assertStringContainsString(htmlspecialchars($text), $html, $key),
                'bild' => self::assertStringContainsString('<picture>', $html, $key),
                default => self::assertSame(count($fragen), substr_count($html, '<details class="faq-frage">'), $key),
            };
        }
        self::assertStringContainsString('<picture>', $sections['hero geteilt hell'], 'The hero shows its photo beside the text.');
        self::assertStringNotContainsString('<picture>', $sections['hero schlicht hell'], 'Nur Text shows no photo.');
    }

    public function testTheHomeAndATerminPageRenderAndNothingOnThemLoadsFromAnotherHost(): void
    {
        $home = $this->get('/');
        $termin = $this->get('/termine/brotbackkurs/');
        $kit = $this->get('/panel/kit/', ['Cookie' => $this->logIn()]);

        self::assertSame(200, $home['status'], $home['body']);
        self::assertSame(200, $termin['status'], $termin['body']);
        self::assertSame(200, $kit['status'], $kit['body']);
        self::assertStringContainsString('<section class="hero" data-variant="', $home['body']);
        self::assertStringContainsString('<h1 data-field="title">Brotbackkurs für Einsteiger</h1>', $termin['body']);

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
            if (preg_match('~\A(?:tel|mailto):~', $url) === 1) {
                // Calls and mails open an app; the browser loads nothing.
                continue;
            }
            if (preg_match('~\A(?:[a-z][a-z0-9+.-]*:)?//([^/:?#]+)~i', $url, $host) === 1) {
                self::assertSame(self::HOST, strtolower($host[1]), "$from names $url, which is on another host");
                continue;
            }
            self::assertStringStartsWith('/', $url, "$from names $url");
            if (str_starts_with($url, '/media/')) {
                // PHP's test server does not serve the media folder; Apache does, from these files.
                self::assertFileExists($this->site . parse_url($url, PHP_URL_PATH), "$from names $url");
            } else {
                self::assertSame(200, $this->get($url)['status'], "$from names $url");
            }
        }
    }

    /** @return string the Cookie header of a fresh session of the first admin */
    private function logIn(): string
    {
        if (!is_dir("$this->site/storage/accounts")) {
            $this->createFirstAdmin(self::EMAIL, self::PASSWORD);
        }
        $login = $this->request('POST', '/panel/api/login', ['Content-Type' => 'application/json'], (string) json_encode(['email' => self::EMAIL, 'password' => self::PASSWORD]));
        self::assertSame(200, $login['status'], $login['body']);
        if (preg_match('/\Aleporello_session=[^;]*/', $login['headers']['set-cookie'], $cookie) !== 1) {
            self::fail('The login sets no session cookie.');
        }

        return $cookie[0];
    }

    /** @return array<string, string> each Section's inner HTML by its type, Variant and Tone */
    private function sections(string $html): array
    {
        preg_match_all('~<section class="([a-z0-9-]+)" data-variant="([a-z0-9-]+)" data-tone="([a-z0-9-]+)">(.*?)</section>~s', $html, $found, PREG_SET_ORDER);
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
