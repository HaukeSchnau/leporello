<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/** Seam 1: `leporello check` names every address in `site/redirects.php` that leads nowhere. */
final class OldAddressCheckTest extends TestCase
{
    use FixtureSite;
    use OldAddresses;

    private const string KONTAKT = 'pg_01JFQ9K0NTAKT0000000000000';

    public function testCheckNamesEachProblemByItsAddress(): void
    {
        $this->redirectOldAddresses([
            '/gut' => self::KONTAKT,
            '/gut/' => self::KONTAKT,
            '/?p=1' => self::KONTAKT,
            '/liste?a=1&b=2' => self::KONTAKT,
            '/liste/?b=2&a=1' => '/backstube/',
            '/liste?a=1' => self::KONTAKT,
            'alt' => self::KONTAKT,
            '/a/../b' => self::KONTAKT,
            '/panel/alt' => self::KONTAKT,
            '/liste?p[]=1' => self::KONTAKT,
            '/ziel' => 'kontakt',
            '/skript' => 'javascript:alert(1)',
            '/kontakt' => '/backstube/',
            '/niemand' => 'pg_01JFQ9N0B0DY00000000000000',
            '/a' => '/b',
            '/b' => '/a',
            '/alt' => '/alt/',
            '/kurz' => '/?p=1',
            '/leer' => '/gibt-es-nicht/?x=1',
            '/start' => '/',
            '/tag' => '/termine/?tag=brot#liste',
            '/karte' => '/sitemap.xml',
            '/datei.pdf' => 'md_01JFQ9N0B0DY00000000000000',
            '/?p=1003' => 'pg_01JFQ9H0ME0000000000000000?p=1003#oben',
            '/?p=1004' => 'pg_01JFQ9H0ME0000000000000000?p=1',
            '/?p=1005' => 'pg_01JFQ9H0ME0000000000000000?von=alt',
            '/kreis' => 'https://backstube-moewe.test/kreis',
            '/ring' => 'http://BACKSTUBE-MOEWE.test/ring',
            '/nul' => "https://example.test/a\x00b",
            '/sitemap.xml' => self::KONTAKT,
            '/sitemap.xml?x=1' => self::KONTAKT,
        ]);

        [$exitCode, $stdout] = $this->leporello(['check']);

        self::assertSame(1, $exitCode);
        $target = 'must lead to a Page ID, a media ID, a path that starts with a slash or an https URL';
        $address = 'must be an address from its first slash on, without host, space or #, such as /ueber-uns or /?p=1003';
        self::assertSame([
            ['path' => '/gut/', 'message' => 'is there twice: a slash at the end and the order of the parameters make no difference'],
            ['path' => '/liste/?b=2&a=1', 'message' => 'is there twice: a slash at the end and the order of the parameters make no difference'],
            ['path' => 'alt', 'message' => $address],
            ['path' => '/a/../b', 'message' => 'has an empty segment, a . or .. segment or a control character'],
            ['path' => '/panel/alt', 'message' => 'is an address Leporello answers itself'],
            ['path' => '/liste?p[]=1', 'message' => 'has a query that is not made of plain name=value pairs'],
            ['path' => '/ziel', 'message' => $target],
            ['path' => '/skript', 'message' => $target],
            ['path' => '/nul', 'message' => $target],
            ['path' => '/sitemap.xml', 'message' => 'is an address Leporello answers itself'],
            ['path' => '/sitemap.xml?x=1', 'message' => 'is an address Leporello answers itself'],
            ['path' => '/?p=1003', 'message' => 'leads to /?p=1003#oben, which is an old address itself: name where that one leads'],
            ['path' => '/?p=1004', 'message' => 'leads to /?p=1, which is an old address itself: name where that one leads'],
            ['path' => '/kontakt', 'message' => 'never redirects, because a Page has this URL'],
            ['path' => '/niemand', 'message' => 'leads to pg_01JFQ9N0B0DY00000000000000, which is no Page'],
            ['path' => '/a', 'message' => 'leads to /b, which is an old address itself: name where that one leads'],
            ['path' => '/b', 'message' => 'leads to /a, which is an old address itself: name where that one leads'],
            ['path' => '/alt', 'message' => 'leads to /alt/, which is an old address itself: name where that one leads'],
            ['path' => '/kurz', 'message' => 'leads to /?p=1, which is an old address itself: name where that one leads'],
            ['path' => '/leer', 'message' => 'leads to /gibt-es-nicht/?x=1, where no Page is'],
            ['path' => '/datei.pdf', 'message' => 'leads to md_01JFQ9N0B0DY00000000000000, which the media library does not have'],
            ['path' => '/kreis', 'message' => 'leads to /kreis, which is an old address itself: name where that one leads'],
            ['path' => '/ring', 'message' => 'leads to /ring, which is an old address itself: name where that one leads'],
        ], self::decode($stdout)['redirects']);
    }

    public function testAFileThatReturnsNoArrayIsNamedToo(): void
    {
        file_put_contents("$this->site/site/redirects.php", '<?php return 1;');

        self::assertSame([['path' => '', 'message' => 'site/redirects.php must return an array of old addresses and where they lead']], self::decode($this->leporello(['check'])[1])['redirects']);
    }

    public function testCleanAddressesPassTheCheck(): void
    {
        $this->redirectOldAddresses(['/alt' => self::KONTAKT]);

        [$exitCode, $stdout] = $this->leporello(['check']);

        self::assertSame([0, []], [$exitCode, self::decode($stdout)['redirects']], $stdout);
    }
}
