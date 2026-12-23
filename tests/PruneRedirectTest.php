<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Seam 2: redirects come from the Change log, so pruning must not take them away. A Page that moved
 * in history that is pruned keeps its old URL's redirect, also once a later Publish makes the Site work
 * its redirects out again from what is left of the log.
 */
final class PruneRedirectTest extends TestCase
{
    use Webspace;
    use RedirectChanges;
    use LogHistory;

    public function testAnOldUrlStillRedirectsAfterItsHistoryIsPruned(): void
    {
        $this->plantHistory(1998);
        $this->publish(self::move(self::TERMINE, 'termine', 'kurse'));                                // seq 1999
        $this->publish([[self::KONTAKT_PAGE, 'title', null, 'Kontakt', 'Anfahrt']]);                   // seq 2000
        self::assertRedirect(301, '/kurse/brotbackkurs/', $this->get('/termine/brotbackkurs/'));

        [$exitCode, $stdout] = $this->leporello(['prune', '2000']);
        self::assertSame(0, $exitCode, $stdout);
        self::assertSame(['0000', '0001'], self::decode($stdout)['pruned']);
        $this->publish([[self::KONTAKT_PAGE, 'title', null, 'Anfahrt', 'Kontakt']]);                   // seq 2001

        self::assertRedirect(301, '/kurse/', $this->get('/termine/'));
        self::assertRedirect(301, '/kurse/brotbackkurs/', $this->get('/termine/brotbackkurs/'));
        self::assertSame(200, $this->get('/kurse/brotbackkurs/')['status']);
    }

    /** @param array{status: int, headers: array<string, string>, body: string} $response */
    private static function assertRedirect(int $status, string $location, array $response): void
    {
        self::assertSame([$status, $location], [$response['status'], $response['headers']['location'] ?? null]);
    }
}
