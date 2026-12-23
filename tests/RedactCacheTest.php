<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Seam 2 on Apache: `redact` drops the HTML cache, which Apache serves without asking PHP. It follows
 * the Change log, so after a hand edit it can still show the value from before.
 */
#[Group('apache')]
final class RedactCacheTest extends TestCase
{
    use ApacheWebspace;
    use LogHistory;

    private const string HOME = 'pg_01JFQ9H0ME0000000000000000';

    public function testRedactDropsACachedPageThatStillShowsTheOldValueAndTheNextVisitCachesItAgain(): void
    {
        $this->publishChanges('cs_01JFQ8000000000000000000C1', [['page' => self::HOME, 'field' => 'title', 'before' => 'Backstube Möwe – Brot & Kuchen', 'after' => 'Backstube von Anna Müller']]);
        $this->get('/');
        self::assertStringContainsString('Anna Müller', $this->get('/')['body']);
        self::assertSame('cache/index.html', $this->lastServed());
        // By hand, so no log entry tells the cache.
        file_put_contents("$this->site/content/home/page.json", str_replace('Backstube von Anna Müller', 'Backstube Möwe', $this->read('content/home/page.json')));

        [$exitCode, $stdout] = $this->leporello(['redact', self::HOME, 'title', 'Löschantrag']);
        self::assertSame(0, $exitCode, $stdout);

        foreach (['index.php', 'cache/index.html'] as $served) {
            $response = $this->get('/');
            self::assertSame($served, $this->lastServed());
            self::assertStringContainsString('<h1 data-field="title">Backstube Möwe</h1>', $response['body']);
            self::assertStringNotContainsString('Anna Müller', $response['body']);
        }
    }
}
