<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Seam 2: the Site serves the prebuilt panel under `/panel/`. The panel-browser check serves the
 * real bundle; these requests need none, so they hold whether or not `panel/dist/` was built.
 */
final class PanelBundleTest extends TestCase
{
    use Webspace;

    public function testThePanelWithoutItsSlashRedirectsToIt(): void
    {
        $response = $this->get('/panel');

        self::assertSame(301, $response['status']);
        self::assertSame('/panel/', $response['headers']['location']);
    }

    public function testTheTabSaysWhatTheSiteIsCalledBeforeAnyoneLogsIn(): void
    {
        if (!is_file(dirname(__DIR__) . '/panel/dist/index.html')) {
            self::markTestSkipped('The panel is not built here. The panel-browser check covers it.');
        }
        self::assertStringContainsString('<title>Backstube Möwe</title>', $this->get('/panel/')['body']);

        $home = "$this->site/content/home/page.json";
        file_put_contents($home, str_replace('Backstube Möwe – Brot & Kuchen', 'Möwe <& Co>', (string) file_get_contents($home)));
        self::assertStringContainsString('<title>Möwe &lt;&amp; Co&gt;</title>', $this->get('/panel/')['body']);

        file_put_contents($home, 'broken');
        self::assertStringContainsString('<title>backstube-moewe.test</title>', $this->get('/panel/')['body'], 'The panel opens all the same.');
    }

    /** @return iterable<string, array{string}> */
    public static function pathsOutsideTheBundle(): iterable
    {
        yield 'an encoded slash' => ['/panel/assets/..%2Fbootstrap.php'];
        yield 'a parent folder' => ['/panel/assets/../bootstrap.php'];
        yield 'a file type the bundle never holds' => ['/panel/assets/index.php'];
        yield 'a nested folder' => ['/panel/assets/a/b.js'];
        yield 'a path beside the assets' => ['/panel/index.html'];
    }

    #[DataProvider('pathsOutsideTheBundle')]
    public function testAPathOutsideTheBundleIsNotFound(string $path): void
    {
        $response = $this->get($path);

        self::assertSame(404, $response['status']);
        self::assertStringNotContainsString('<?php', $response['body']);
    }

    public function testTheApiStaysTheApi(): void
    {
        $response = $this->get('/panel/api/session');

        self::assertSame(401, $response['status']);
        self::assertSame('application/json; charset=utf-8', $response['headers']['content-type']);
    }
}
