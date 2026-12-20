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
