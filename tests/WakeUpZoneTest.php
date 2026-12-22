<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Seam 2 on Apache in Europe/Berlin, with a faked clock, and seam 1 on the same webspace. PHP runs
 * in UTC, so only the zone PHP learns from Apache's `%{TIME}` can put the deadline on Apache's
 * wall clock. The deadlines are the schedule spike's: 22:00 Berlin on a winter evening, and five
 * seconds after each daylight-saving change in 2027.
 */
#[Group('apache')]
final class WakeUpZoneTest extends TestCase
{
    use SecondFactorLogin;
    use FirstAdmin;
    use SiteConfig;
    use WakeUpHarness;
    use ApacheWebspace {
        startServer as private startApache;
        tearDown as private tearDownApache;
    }

    private const string NEW_TITLE = 'Weihnachten: 8–12 Uhr';

    public function testACliRunWritesTheWakeUpOnBerlinsWallClockAndItGoesLiveOnThatSecond(): void
    {
        $this->schedule(self::CHRISTMAS, '2027-12-20T21:00:00Z', self::HOME_TITLE, self::NEW_TITLE);
        $this->clockAt('2027-12-20T20:59:00Z');
        [$exitCode, $stdout] = $this->leporello(['due'], $this->serverEnvironment);

        self::assertSame(0, $exitCode, $stdout);
        self::assertSame(['applied' => [], 'nextWakeUp' => '2027-12-20T21:00:00Z'], self::decode($stdout), 'due reports UTC.');
        self::assertStringContainsString(
            "# wake-up at 2027-12-20 21:00:00 UTC, written in zone Europe/Berlin\nRewriteCond %{TIME} <20271220220000\n",
            $this->read('.htaccess'),
        );

        $this->assertTheSwitch(
            cached: ['2027-12-20T20:59:58Z', '2027-12-20T20:59:59Z'],
            live: '2027-12-20T21:00:00Z',
        );
    }

    public function testNoRequestHeaderTellsPhpAnotherApacheClock(): void
    {
        $learned = $this->read('cache/.zone');
        self::assertSame('Europe/Berlin', self::decode($learned)['zone']);

        // Apache's wall clock says 13:00 in Berlin. 12:00 would teach PHP that Apache runs in UTC.
        foreach (['Leporello-Time', 'leporello-time', 'leporello_time', 'HTTP_leporello_time', 'Redirect-HTTP-leporello-time', 'LEP_TIME', 'Lep-Time'] as $name) {
            self::assertSame(200, $this->get('/?forged', [$name => '20271219120000'])['status']);
            self::assertSame($learned, $this->read('cache/.zone'), $name);
        }

        // Nor where PHP has learned nothing yet.
        unlink("$this->site/cache/.zone");
        $this->get('/?forged', ['Leporello-Time' => '20271219010000']);
        self::assertStringNotContainsString('unmatchedOffset":-', (string) @file_get_contents("$this->site/cache/.zone"));
        $this->get('/?visit');
        self::assertSame($learned, $this->read('cache/.zone'));
    }

    public function testInSpringTheDeadlineAfterTheClocksJumpGoesLiveOnTime(): void
    {
        // 2027-03-28 02:00 CET jumps to 03:00 CEST. The deadline is 03:00:05 CEST.
        $this->schedule(self::CHRISTMAS, '2027-03-28T01:00:05Z', self::HOME_TITLE, self::NEW_TITLE);
        $this->clockAt('2027-03-28T00:59:00Z');
        $this->leporello(['due'], $this->serverEnvironment);

        self::assertStringContainsString("RewriteCond %{TIME} <20270328030005\n", $this->read('.htaccess'));
        $this->assertTheSwitch(
            cached: ['2027-03-28T00:59:59Z', '2027-03-28T01:00:00Z', '2027-03-28T01:00:04Z'],
            live: '2027-03-28T01:00:05Z',
        );
    }

    public function testInAutumnTheDeadlineInTheRepeatedHourIsEarlyAtWorstAndNeverLate(): void
    {
        // 2027-10-31 03:00 CEST falls back to 02:00 CET. The deadline is 02:00:05 CET, which Apache's
        // wall clock also showed an hour earlier, in CEST.
        $this->schedule(self::CHRISTMAS, '2027-10-31T01:00:05Z', self::HOME_TITLE, self::NEW_TITLE);
        $this->clockAt('2027-10-31T00:59:00Z');
        $this->leporello(['due'], $this->serverEnvironment);
        self::assertStringContainsString("RewriteCond %{TIME} <20271031020005\n", $this->read('.htaccess'));

        // 02:59 CEST is past 02:00:05 on the wall clock, so visitors reach PHP, which finds nothing due.
        $early = $this->get('/');

        self::assertSame('index.php', $this->lastServed());
        self::assertStringContainsString($this->title(self::HOME_TITLE), $early['body']);
        self::assertSame([], $this->logged());

        $this->assertTheSwitch(
            cached: ['2027-10-31T01:00:00Z', '2027-10-31T01:00:04Z'],
            live: '2027-10-31T01:00:05Z',
        );
    }

    public function testThePanelWarnsWhenNeitherTheSitesZoneNorUtcMatchesApache(): void
    {
        $this->clockAt('2027-12-20T12:00:00Z');
        $this->createFirstAdmin('anna@backstube-moewe.test', 'Sauerteig seit 1987');
        $anna = $this->logIn('anna@backstube-moewe.test', 'Sauerteig seit 1987');
        $warnings = $this->request('GET', '/panel/api/warnings', $anna);
        self::assertSame(200, $warnings['status'], $warnings['body']);
        self::assertSame(['warnings' => []], self::decode($warnings['body']), 'Apache runs in the Site\'s zone.');

        $this->siteZone('America/New_York');
        $this->get('/?learn');
        $warnings = $this->request('GET', '/panel/api/warnings', $anna);

        self::assertSame([
            'warnings' => [[
                'code' => 'apacheZone',
                'message' => 'Der Webserver läuft auf UTC+01:00. Das passt weder zur Zeitzone der Website (America/New_York) noch zu UTC, deshalb können geplante Änderungen zu früh oder zu spät live gehen.',
                'offset' => '+01:00',
                'siteZone' => 'America/New_York',
            ]],
        ], self::decode($warnings['body']));
        self::assertSame(401, $this->get('/panel/api/warnings')['status']);

        $this->schedule(self::CHRISTMAS, '2027-12-20T21:00:00Z', self::HOME_TITLE, self::NEW_TITLE);
        $this->leporello(['due'], $this->serverEnvironment);
        self::assertStringContainsString("RewriteCond %{TIME} <20271220220000\n", $this->read('.htaccess'), 'The zone that last matched stays.');
    }

    /** Runs Apache, PHP-FPM and its workers on the faked clock, in Europe/Berlin. */
    private function startServer(): void
    {
        $this->serverEnvironment = $this->fakeClock('Europe/Berlin');
        $this->startApache();
        // The Deploy's request ran before `.htaccess` existed, so the first visit through it teaches PHP Apache's zone.
        $this->get('/?visit');
    }

    protected function tearDown(): void
    {
        $this->removeClock();
        $this->tearDownApache();
    }

    /**
     * Visits the home Page once to cache it, then at each $cached instant expects the old page from
     * the cache, and at $live the new one from PHP, which applies it on that second.
     *
     * @param list<string> $cached
     */
    private function assertTheSwitch(array $cached, string $live): void
    {
        $this->get('/');
        foreach ($cached as $instant) {
            $this->clockAt($instant);
            $before = $this->get('/');

            self::assertSame('cache/index.html', $this->lastServed(), $instant);
            self::assertStringContainsString($this->title(self::HOME_TITLE), $before['body'], $instant);
        }

        $this->clockAt($live);
        $at = $this->get('/');

        self::assertSame('index.php', $this->lastServed(), $live);
        self::assertStringContainsString($this->title(self::NEW_TITLE), $at['body']);
        self::assertSame([1], $this->logged());
        self::assertSame($live, self::decode($this->read('content/.changes/log/0000/00000001.json'))['appliedAt']);
    }

    private function title(string $title): string
    {
        return '<h1 data-field="title">' . htmlspecialchars($title) . '</h1>';
    }

    private function siteZone(string $zone): void
    {
        $this->configure(['zone' => $zone]);
    }
}
