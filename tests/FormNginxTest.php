<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Seam 2 on nginx, which ignores `.htaccess`: its `try_files` finds no cache file for a Page with a form. */
#[Group('nginx')]
final class FormNginxTest extends TestCase
{
    use FormVisitor;
    use FormCacheHarness;
    use NginxWebspace;

    protected static function siteFixture(): string
    {
        return dirname(__DIR__) . '/starter';
    }

    public function testAPageWithAFormIsNeverServedFromTheCacheNorWrittenToIt(): void
    {
        $this->assertAPageWithAFormAlwaysReachesPhp();
    }
}
