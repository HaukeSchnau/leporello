<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Seam 2 on Apache: `redact` rewrites only values that are no longer live, so the HTML cache, which
 * holds the live Site, stays as it is and keeps being served without PHP.
 */
#[Group('apache')]
final class RedactCacheTest extends TestCase
{
    use ApacheWebspace;
    use LogHistory;

    private const string HOME = 'pg_01JFQ9H0ME0000000000000000';

    public function testAfterRedactTheCachedPageIsStillServedWithoutIndexPhp(): void
    {
        $this->publishChanges('cs_01JFQ8000000000000000000C1', [['page' => self::HOME, 'field' => 'title', 'before' => 'Backstube Möwe – Brot & Kuchen', 'after' => 'Backstube von Anna Müller']]);
        $this->publishChanges('cs_01JFQ8000000000000000000C2', [['page' => self::HOME, 'field' => 'title', 'before' => 'Backstube von Anna Müller', 'after' => 'Backstube Möwe']]);
        $this->get('/');
        $cached = $this->get('/');
        self::assertSame('cache/index.html', $this->lastServed());

        [$exitCode, $stdout] = $this->leporello(['redact', self::HOME, 'title', 'Löschantrag']);
        self::assertSame(0, $exitCode, $stdout);
        $response = $this->get('/');

        self::assertSame('cache/index.html', $this->lastServed());
        self::assertSame($cached['body'], $response['body']);
        self::assertStringContainsString('<h1 data-field="title">Backstube Möwe</h1>', $response['body']);
    }
}
