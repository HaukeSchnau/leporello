<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Seam 2 on Apache with a faked clock: a submission's end is a wake-up, so a visit that the HTML
 * cache would have answered deletes it, and `.htaccess` keeps everything in `storage/forms/` from visitors.
 */
#[Group('apache')]
final class SubmissionsApacheTest extends TestCase
{
    use FormVisitor;
    use FakeClock;
    use ApacheWebspace {
        startServer as private startApache;
        tearDown as private tearDownApache;
    }

    private const string KONTAKT = 'se_01MACDHR2T47RA0VJ0VT8G076K';

    /** A Page of the starter without a form or a date, so nothing but the submission wakes the Site. */
    private const string CACHED = '/termine/brotbackkurs/';

    protected static function siteFixture(): string
    {
        return dirname(__DIR__) . '/starter';
    }

    private function startServer(): void
    {
        $this->serverEnvironment = $this->fakeClock('UTC');
        $this->startApache();
    }

    protected function tearDown(): void
    {
        $this->removeClock();
        $this->tearDownApache();
    }

    public function testAVisitToACachedPageDeletesASubmissionOnceItsPeriodEnds(): void
    {
        // Cached before the message arrives, so only the message itself can set the wake-up.
        $this->get(self::CACHED);
        $this->receive('2027-12-20T08:00:00Z');
        $this->get(self::CACHED);
        self::assertSame('cache' . self::CACHED . 'index.html', $this->lastServed());

        // The footer's year is a wake-up of its own.
        $this->clockAt('2028-01-02T12:00:00Z');
        $this->get(self::CACHED);

        $this->clockAt('2028-01-19T07:59:59Z');
        $this->get(self::CACHED);
        self::assertSame('cache' . self::CACHED . 'index.html', $this->lastServed(), 'Until then the cache answers.');
        self::assertCount(1, $this->submissions('kontakt'));

        $this->clockAt('2028-01-19T08:00:00Z');
        $this->get(self::CACHED);
        self::assertSame('index.php', $this->lastServed());
        self::assertSame([], $this->submissions('kontakt'));

        $this->get(self::CACHED);
        self::assertSame('cache' . self::CACHED . 'index.html', $this->lastServed(), 'With nothing left to delete, the cache answers again.');
    }

    public function testACronTickDeletesASubmissionWithoutAnyVisit(): void
    {
        $this->receive('2027-12-20T08:00:00Z');

        $this->clockAt('2028-01-19T07:59:59Z');
        self::assertSame(200, $this->get('/_leporello/tick')['status']);
        self::assertCount(1, $this->submissions('kontakt'));

        $this->clockAt('2028-01-19T08:00:10Z');
        self::assertSame(200, $this->get('/_leporello/tick')['status']);
        self::assertSame([], $this->submissions('kontakt'));
    }

    public function testStoredSubmissionsAreDeniedOverHttp(): void
    {
        $this->receive('2027-12-20T08:00:00Z');
        file_put_contents("$this->site/storage/forms/kontakt/.retention.json", '{"days": 14}');
        $id = $this->submissions('kontakt')[0]['id'];
        self::assertIsString($id);

        foreach ([
            "/storage/forms/kontakt/$id.json",
            "/STORAGE/FORMS/KONTAKT/$id.JSON",
            "/Storage/forms/kontakt/$id.json",
            "/%73torage/forms/kontakt/$id.json",
            "/cache/../storage/forms/kontakt/$id.json",
            "/index.php/../storage/forms/kontakt/$id.json",
            '/storage/forms/kontakt/',
            '/storage/forms/kontakt',
            '/storage/forms/kontakt/.retention.json',
            '/storage/forms/.key',
            '/storage/forms/.limits.json',
        ] as $path) {
            $denied = $this->get($path);
            self::assertContains($denied['status'], [403, 404], $path);
            self::assertStringNotContainsString('Ben Krause', $denied['body'], $path);
            self::assertStringNotContainsString($id, $denied['body'], $path);
        }
    }

    /** A visitor's message that arrives at $instant. */
    private function receive(string $instant): void
    {
        $this->clockAt(gmdate('Y-m-d\TH:i:s\Z', strtotime($instant) - 20));
        $form = $this->showForm('/', self::KONTAKT);
        $this->clockAt($instant);
        $sent = $this->sendForm('/', $form + ['name' => 'Ben Krause', 'email' => 'ben@example.org', 'nachricht' => 'Gibt es Dinkelbrot?']);
        self::assertSame(200, $sent['status'], $sent['body'] . $this->serverLog());
        self::assertCount(1, $this->submissions('kontakt'));
    }
}
