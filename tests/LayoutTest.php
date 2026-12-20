<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/** Seam 2: `site/layout.php` around every Page, the 404 page in the path's language, and a new release over HTTP. */
final class LayoutTest extends TestCase
{
    use Webspace;

    public function testTheLayoutWrapsEveryPageWithItsTitleLanguageAndMenu(): void
    {
        foreach (['/' => 'Backstube Möwe – Brot &amp; Kuchen', '/termine/brotbackkurs/' => 'Brotbackkurs', '/backstube/' => 'Über die Backstube'] as $path => $title) {
            $body = $this->get($path)['body'];

            self::assertStringStartsWith("<!doctype html>\n<html lang=\"de\">\n<meta charset=\"utf-8\">\n<title>$title</title>\n", $body, $path);
            self::assertStringContainsString("<main>\n<h1 data-field=\"title\">$title</h1>", $body, $path);
            self::assertStringContainsString('<nav><a href="/">Backstube Möwe – Brot &amp; Kuchen</a><a href="/backstube/">Über die Backstube</a>', $body, $path);
            self::assertStringEndsWith("</main>\n<footer>Backstube Möwe</footer>\n</html>\n", $body, $path);
        }
    }

    public function testANotFoundPageIsInTheLanguageOfItsPath(): void
    {
        $german = $this->get('/gibt-es-nicht/');
        $english = $this->get('/en/does-not-exist/');

        self::assertSame(404, $german['status']);
        self::assertStringContainsString('<html lang="de">', $german['body']);
        self::assertStringContainsString('<h1>Seite nicht gefunden</h1>', $german['body']);
        self::assertStringContainsString('<a href="/">Zur Startseite</a>', $german['body']);
        self::assertSame(404, $english['status']);
        self::assertStringContainsString('<html lang="en">', $english['body']);
        self::assertStringContainsString('<h1>Page not found</h1>', $english['body']);
        self::assertStringContainsString('<a href="/en/">To the home page</a>', $english['body']);
    }

    public function testANewReleaseClearsPagesCachedWithTheOldLayout(): void
    {
        $this->get('/');
        $this->get('/kontakt/');
        self::assertStringContainsString('<footer>Backstube Möwe</footer>', $this->read('cache/kontakt/index.html'));

        // A Deploy: the new release beside the old one, then a higher pointer.
        self::copyTree($this->release(), "$this->site/releases/next");
        $layout = "$this->site/releases/next/site/layout.php";
        file_put_contents($layout, str_replace('<footer>Backstube Möwe</footer>', '<footer>Backstube Möwe, seit 1921</footer>', (string) file_get_contents($layout)));
        touch("$this->site/pointers/00000002-next");

        self::assertStringContainsString('<footer>Backstube Möwe, seit 1921</footer>', $this->get('/')['body']);
        self::assertFileDoesNotExist("$this->site/cache/kontakt/index.html", 'Apache would serve the old layout from it.');
        self::assertStringContainsString('<footer>Backstube Möwe, seit 1921</footer>', $this->get('/kontakt/')['body']);
    }
}
