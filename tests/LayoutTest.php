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

    public function testTheGonePageOfADeletedPageIsInTheLanguageOfItsPath(): void
    {
        $kontakt = 'pg_01JFQ9K0NTAKT0000000000000';
        $this->publish('cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z', [
            ['page' => $kontakt, 'field' => '$slug', 'lang' => 'en', 'before' => null, 'after' => ['value' => 'contact', 'source' => substr(hash('sha256', '"kontakt"'), 0, 16)]],
        ]);
        self::assertSame(200, $this->get('/en/contact/')['status']);
        $this->publish('cs_01JFQ8M3XK7T9V2B5N4R6W8Y1A', [
            ['page' => $kontakt, 'field' => '$page', 'before' => json_decode($this->read('content/kontakt/page.json')), 'after' => null],
            ['page' => $kontakt, 'field' => '$path', 'before' => 'kontakt', 'after' => null],
        ]);

        $german = $this->get('/kontakt/');
        $english = $this->get('/en/contact/');

        self::assertSame(410, $german['status']);
        self::assertStringContainsString('<html lang="de">', $german['body']);
        self::assertStringContainsString('<h1>Diese Seite gibt es nicht mehr</h1>', $german['body']);
        self::assertStringContainsString('<a href="/">Zur Startseite</a>', $german['body']);
        self::assertSame(410, $english['status']);
        self::assertStringContainsString('<html lang="en">', $english['body']);
        self::assertStringContainsString('<h1>This page is no longer here</h1>', $english['body']);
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

    public function testARequestOfTheReleaseBeforeThatEndsAfterTheSwitchLeavesTheCacheAndTheRulesToTheNewOne(): void
    {
        self::copyTree($this->release(), "$this->site/releases/next");
        $config = "$this->site/releases/next/site/config.php";
        file_put_contents($config, str_replace("'hosts' => [", "'hosts' => ['neu.backstube-moewe.test', ", (string) file_get_contents($config), $count));
        self::assertSame(1, $count);
        touch("$this->site/pointers/00000002-next");
        $this->get('/');
        $rules = $this->read('.htaccess');
        self::assertStringContainsString('neu', $rules);

        // The new release answered already while a request of the one before still waited for the lock.
        unlink("$this->site/pointers/00000002-next");
        $lock = fopen("$this->site/content/.changes/lock", 'c');
        self::assertIsResource($lock);
        self::assertTrue(flock($lock, LOCK_EX));
        $request = stream_socket_client("tcp://$this->address");
        self::assertIsResource($request);
        fwrite($request, "GET /kontakt/ HTTP/1.0\r\nHost: " . self::HOST . strrchr($this->address, ':') . "\r\n\r\n");
        sleep(1);
        touch("$this->site/pointers/00000002-next");
        flock($lock, LOCK_UN);
        $answer = (string) stream_get_contents($request);

        self::assertStringContainsString('X-Leporello-Release: ' . self::RELEASE, $answer);
        self::assertStringContainsString('>Kontakt</h1>', $answer);
        self::assertFileDoesNotExist("$this->site/cache/kontakt/index.html");
        self::assertSame("next\n", $this->read('cache/.release'));
        self::assertSame($rules, $this->read('.htaccess'));
        $kontakt = $this->get('/kontakt/');
        self::assertSame(['next', 'nosniff'], [$kontakt['headers']['x-leporello-release'] ?? null, $kontakt['headers']['x-content-type-options'] ?? null]);
        self::assertFileExists("$this->site/cache/kontakt/index.html");
    }

    /** @param list<array<string, mixed>> $changes */
    private function publish(string $id, array $changes): void
    {
        @mkdir("$this->site/content/.changes/pending");
        file_put_contents("$this->site/content/.changes/pending/$id.json", json_encode(
            ['id' => $id, 'status' => 'editing', 'format' => 2, 'author' => 'user:anna', 'changes' => $changes],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        ));
        [$exitCode, $stdout] = $this->leporello(['publish', $id]);
        self::assertSame(0, $exitCode, $stdout);
    }
}
