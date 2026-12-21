<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Seam 2: the Site serves the CSS bundle and the fonts it names, as `leporello build` wrote them into the release. */
final class SiteAssetsTest extends TestCase
{
    use Webspace;

    public function testTheBundleTheLayoutLinksIsServedAsCssForAYear(): void
    {
        if (preg_match('~href="(/assets/site\.[0-9a-f]{16}\.css)"~', $this->read('releases/test/build/stylesheet.html'), $link) !== 1) {
            self::fail('build/stylesheet.html links no bundle.');
        }

        $response = $this->get($link[1]);

        self::assertSame(200, $response['status']);
        self::assertSame('text/css; charset=utf-8', $response['headers']['content-type']);
        self::assertSame('public, max-age=31536000, immutable', $response['headers']['cache-control']);
        self::assertSame('nosniff', $response['headers']['x-content-type-options']);
        self::assertSame($this->read('releases/test/build' . $link[1]), $response['body']);
        self::assertStringContainsString('[data-tone="hell"]', $response['body']);
    }

    public function testEveryPageLinksTheBundleThroughTheLayout(): void
    {
        $link = trim($this->read('releases/test/build/stylesheet.html'));

        foreach (['/', '/backstube/'] as $path) {
            $response = $this->get($path);
            self::assertSame(200, $response['status'], $path);
            self::assertStringContainsString($link, $response['body'], $path);
        }
    }

    public function testTheFontTheBundleNamesIsServed(): void
    {
        $fonts = glob("$this->site/releases/test/build/assets/moewe-sans.*.woff2") ?: [];
        self::assertCount(1, $fonts);

        $response = $this->get('/assets/' . basename($fonts[0]));

        self::assertSame(200, $response['status']);
        self::assertSame('font/woff2', $response['headers']['content-type']);
        self::assertSame($this->read('releases/test/assets/fonts/moewe-sans.woff2'), $response['body']);
    }

    /** @return iterable<string, array{string}> */
    public static function pathsOutsideTheAssets(): iterable
    {
        yield 'a bundle no build wrote' => ['/assets/site.0123456789abcdef.css'];
        yield 'a name without a hash' => ['/assets/site.css'];
        yield 'a parent folder' => ['/assets/../schema.json'];
        yield 'an encoded slash' => ['/assets/..%2Fclasses.php'];
        yield 'another file of the build' => ['/assets/tokens.css'];
        yield 'a file type the build never writes' => ['/assets/classes.0123456789abcdef.php'];
    }

    #[DataProvider('pathsOutsideTheAssets')]
    public function testAPathOutsideTheAssetsIsNotFound(string $path): void
    {
        $response = $this->get($path);

        self::assertSame(404, $response['status']);
        self::assertStringNotContainsString('<?php', $response['body']);
    }
}
