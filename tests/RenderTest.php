<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Seam 2: the fixture Site's webspace over HTTP, through the stable `index.php`. */
final class RenderTest extends TestCase
{
    use Webspace;

    private const string PAGE = 'pg_01JFQ9H0ME0000000000000000';
    private const string TITLE = 'Backstube Möwe – Brot & Kuchen';
    private const string SCRIPT = '<script>alert("Möwe")</script>';

    public function testThePagesPathShowsItsTitleWithMarkupAsText(): void
    {
        $page = $this->read('content/home/page.json');
        $json = static fn (string $title): string => json_encode($title, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        file_put_contents("$this->site/content/home/page.json", str_replace($json(self::TITLE), $json(self::SCRIPT), $page));

        $response = $this->get('/');

        self::assertSame(200, $response['status']);
        self::assertSame('text/html; charset=utf-8', $response['headers']['content-type']);
        self::assertStringContainsString('<h1 data-field="title">&lt;script&gt;alert(&quot;Möwe&quot;)&lt;/script&gt;</h1>', $response['body']);
        self::assertStringNotContainsString('<script>', $response['body']);
    }

    public function testTheNextGetAfterAPublishShowsTheNewTitle(): void
    {
        self::assertStringContainsString('<h1 data-field="title">Backstube Möwe – Brot &amp; Kuchen</h1>', $this->get('/')['body']);
        $id = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z';
        @mkdir("$this->site/content/.changes/pending");
        file_put_contents("$this->site/content/.changes/pending/$id.json", json_encode([
            'id' => $id,
            'status' => 'editing',
            'format' => 1,
            'author' => 'user:anna',
            'changes' => [['page' => self::PAGE, 'field' => 'title', 'lang' => 'de', 'before' => self::TITLE, 'after' => 'Frisch aus dem Ofen']],
        ], JSON_THROW_ON_ERROR));

        [$exitCode, $stdout] = $this->leporello(['publish', $id]);

        self::assertSame(0, $exitCode, $stdout);
        self::assertSame(['result' => 'live', 'id' => $id, 'seq' => 1], self::decode($stdout));
        self::assertStringContainsString('<h1 data-field="title">Frisch aus dem Ofen</h1>', $this->get('/')['body']);
    }

    /** @return iterable<string, array{string}> */
    public static function pathsWithoutAPage(): iterable
    {
        yield 'unknown path' => ['/gibt-es-nicht/'];
        yield 'nested unknown path' => ['/home/gibt-es-nicht'];
        yield 'the Change log' => ['/.changes/log/'];
        yield 'a page.json' => ['/home/page.json'];
        yield 'an encoded parent folder' => ['/%2e%2e/content/home/'];
        yield 'a parent folder' => ['/../content/home/'];
        yield 'upper case' => ['/HOME/'];
        yield 'unknown path without a trailing slash' => ['/gibt-es-nicht'];
    }

    #[DataProvider('pathsWithoutAPage')]
    public function testAPathWithoutAPageIsNotFoundAndLeaksNothing(string $path): void
    {
        $response = $this->get($path);

        self::assertSame(404, $response['status']);
        self::assertSame('text/html; charset=utf-8', $response['headers']['content-type']);
        $this->assertLeaksNothing($response);
    }

    /** @return iterable<string, array{string, int}> what loses its access rights, and the rights it is left with */
    public static function unreadable(): iterable
    {
        yield 'its page.json' => ['content/kontakt/page.json', 0];
        yield 'its folder, which can still be listed' => ['content/kontakt', 0600];
        yield 'its folder, which can no longer be listed' => ['content/kontakt', 0];
    }

    #[DataProvider('unreadable')]
    public function testAPageTheHostFailsToReadIsAnErrorAndNeverNotFound(string $path, int $rights): void
    {
        $file = "$this->site/$path";
        $before = fileperms($file) & 0777;
        chmod($file, $rights);
        if (@file_get_contents("$this->site/content/kontakt/page.json") !== false) {
            self::markTestSkipped('This user reads every file.');
        }

        try {
            self::assertSame(500, $this->get('/kontakt/')['status'], 'A search engine drops a Page that answers 404.');
            self::assertSame(500, $this->get('/')['status'], 'The home Page would be cached without the Kontakt in its menu.');
            self::assertStringContainsString("The host cannot read $this->site/content/kontakt", $this->serverLog());
            [$exitCode, $stdout] = $this->leporello(['check']);
            self::assertSame(1, $exitCode);
            self::assertMatchesRegularExpression('~"content": \[\s*\{\s*"file": "content/kontakt(?:/page\.json)?",\s*"message": "cannot be read"~', $stdout);
        } finally {
            chmod($file, $before);
        }
        self::assertSame(200, $this->get('/kontakt/')['status']);
        self::assertStringContainsString('/kontakt/', $this->get('/')['body']);
    }

    public function testADraftIsNotFound(): void
    {
        $page = $this->read('content/home/page.json');
        file_put_contents("$this->site/content/home/page.json", str_replace('"status": "listed"', '"status": "draft"', $page));

        self::assertSame(404, $this->get('/')['status']);
    }

    public function testAThrowingTemplateIsAServerErrorThatLeaksNothing(): void
    {
        file_put_contents(
            $this->release() . '/site/templates/seite.php',
            "<h1><?= \$page->title ?></h1>\n<?php throw new RuntimeException('boom in ' . __FILE__ . ' on PHP ' . PHP_VERSION);\n",
        );

        $response = $this->get('/');

        self::assertSame(500, $response['status']);
        self::assertSame('text/html; charset=utf-8', $response['headers']['content-type']);
        $this->assertLeaksNothing($response);
        self::assertStringNotContainsString('Backstube', $response['body'], 'Output before the throw must not reach the visitor.');
        self::assertStringContainsString('boom in ' . $this->release() . '/site/templates/seite.php', $this->serverLog());
    }

    public function testPhpRefusesAnUnknownHostWithoutHtaccess(): void
    {
        $response = $this->get('/', ['Host' => 'evil.test']);

        self::assertSame(421, $response['status']);
        self::assertStringNotContainsString('Backstube', $response['body']);
        $this->assertLeaksNothing($response);
        self::assertFileDoesNotExist("$this->site/cache/index.html");
    }

    public function testAPagePathWithoutItsTrailingSlashRedirectsToTheCanonicalPath(): void
    {
        $response = $this->get('/termine');
        $withQuery = $this->get('/termine?seite=2');

        self::assertSame(301, $response['status']);
        self::assertSame('/termine/', $response['headers']['location']);
        self::assertSame('/termine/?seite=2', $withQuery['headers']['location']);
        self::assertSame(200, $this->get('/termine/')['status']);
    }

    /** @param array{status: int, headers: array<string, string>, body: string} $response */
    private function assertLeaksNothing(array $response): void
    {
        foreach ([$this->site, sys_get_temp_dir(), dirname(__DIR__), PHP_VERSION, 'boom', 'Stack trace', 'Fatal error', 'Warning', '.php'] as $leak) {
            self::assertStringNotContainsString($leak, $response['body']);
        }
        self::assertArrayNotHasKey('x-powered-by', $response['headers']);
    }
}
