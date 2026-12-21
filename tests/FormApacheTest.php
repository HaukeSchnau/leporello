<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Seam 2 on Apache: `.htaccess` serves the cache only for Pages without a form, because only those have a cache file. */
#[Group('apache')]
final class FormApacheTest extends TestCase
{
    use FormVisitor;
    use FormCacheHarness;
    use ApacheWebspace;

    protected static function siteFixture(): string
    {
        return dirname(__DIR__) . '/starter';
    }

    public function testAPageWithAFormIsNeverServedFromTheCacheNorWrittenToIt(): void
    {
        $this->assertAPageWithAFormAlwaysReachesPhp();
    }
}
