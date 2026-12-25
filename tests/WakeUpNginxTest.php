<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Seam 2 on nginx, with a faked clock. nginx never reads `.htaccess`, so the wake-up rule cannot
 * stop the cache. The due check that every PHP request runs is the only trigger.
 */
#[Group('nginx')]
final class WakeUpNginxTest extends TestCase
{
    use SecondFactorLogin;
    use WakeUpHarness;
    use NginxWebspace {
        startServer as private startNginx;
        tearDown as private tearDownNginx;
    }

    private const string NEW_TITLE = 'Weihnachten: 8–12 Uhr';

    public function testADueChangeSetAppliesOnTheFirstPhpRequestAfterItsDeadlineAndNothingEarlier(): void
    {
        $this->schedule(self::CHRISTMAS, '2027-12-20T00:00:00Z', self::HOME_TITLE, self::NEW_TITLE);
        $this->clockAt('2027-12-19T23:59:00Z');
        $this->leporello(['due'], $this->serverEnvironment);
        self::assertStringContainsString("RewriteCond %{TIME} <20271220000000\n", $this->read('.htaccess'), 'Written, and ignored by nginx.');
        $this->get('/');
        self::assertSame('index.php', $this->lastServed(), 'The first visit renders the home Page into the cache.');

        $this->clockAt('2027-12-20T00:00:05Z');
        for ($visit = 0; $visit < 3; $visit++) {
            $cached = $this->get('/');

            self::assertSame('cache/index.html', $this->lastServed(), 'nginx serves the cache past the deadline.');
            self::assertStringContainsString($this->title(self::HOME_TITLE), $cached['body']);
        }
        self::assertSame([], $this->logged());

        $miss = $this->get('/kontakt');

        self::assertSame('index.php', $this->lastServed());
        self::assertSame(301, $miss['status']);
        self::assertSame([1], $this->logged());
        self::assertSame('2027-12-20T00:00:05Z', self::decode($this->read('content/.changes/log/0000/00000001.json'))['appliedAt']);

        $after = $this->get('/');

        self::assertSame('index.php', $this->lastServed(), 'The Publish took the old home Page out of the cache.');
        self::assertStringContainsString($this->title(self::NEW_TITLE), $after['body']);
        self::assertSame($after['body'], $this->get('/')['body']);
        self::assertSame('cache/index.html', $this->lastServed());
    }

    /** Runs nginx, PHP-FPM and its workers on the faked clock. */
    private function startServer(): void
    {
        $this->serverEnvironment = $this->fakeClock('UTC');
        $this->startNginx();
    }

    protected function tearDown(): void
    {
        $this->removeClock();
        $this->tearDownNginx();
    }

    private function title(string $title): string
    {
        return '<h1 data-field="title">' . htmlspecialchars($title) . '</h1>';
    }
}
