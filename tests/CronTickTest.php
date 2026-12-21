<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Seam 2 on Apache in UTC, with a faked clock: the cron tick URL takes no secret, runs only the due
 * check, and is rate-limited, so calling it can never make the Site do more than what is due.
 */
#[Group('apache')]
final class CronTickTest extends TestCase
{
    use SecondFactorLogin;
    use WakeUpHarness;
    use ApacheWebspace {
        startServer as private startApache;
        tearDown as private tearDownApache;
    }

    private const string TICK = '/_leporello/tick';
    private const string NEW_TITLE = 'Weihnachten: 8–12 Uhr';

    public function testATickAppliesWhatIsDueBeforeAnyVisitAndARepeatChangesNothing(): void
    {
        $this->scheduleAndCache();

        $this->clockAt('2027-12-20T00:00:30Z');
        $tick = $this->get(self::TICK);

        self::assertSame(200, $tick['status'], $tick['body']);
        self::assertSame('application/json; charset=utf-8', $tick['headers']['content-type']);
        self::assertSame('no-store', $tick['headers']['cache-control']);
        self::assertSame(['published' => 1], self::decode($tick['body']));
        self::assertSame([1], $this->logged());
        self::assertSame('2027-12-20T00:00:30Z', self::decode($this->read('content/.changes/log/0000/00000001.json'))['appliedAt']);
        self::assertStringContainsString($this->title(self::NEW_TITLE), $this->get('/')['body']);
        self::assertSame('cache/index.html', $this->lastServed(), 'The tick re-rendered the cache before anyone visited.');

        $files = $this->files();
        $this->clockAt('2027-12-20T00:01:30Z');
        $repeat = $this->get(self::TICK);

        self::assertSame(200, $repeat['status'], $repeat['body']);
        self::assertSame(['published' => 0], self::decode($repeat['body']));
        self::assertSame($files, $this->files(), 'A repeat tick writes no file.');
    }

    public function testATickWithNothingDueWritesNothingButItsOwnTime(): void
    {
        $this->scheduleAndCache();
        $files = $this->files();

        $this->clockAt('2027-12-19T23:59:30Z');
        $tick = $this->get(self::TICK);

        self::assertSame(200, $tick['status'], $tick['body']);
        self::assertSame(['published' => 0], self::decode($tick['body']));
        self::assertSame($files, $this->files());
        self::assertSame([], $this->logged());
    }

    public function testTicksOverTheLimitAreRefusedAndDoNothingEvenWhenSomethingIsDue(): void
    {
        $this->scheduleAndCache();
        $this->clockAt('2027-12-19T23:59:55Z');
        self::assertSame(200, $this->get(self::TICK)['status']);

        $this->clockAt('2027-12-20T00:00:01Z');
        $files = $this->files();
        $refused = $this->get(self::TICK);

        self::assertSame(429, $refused['status'], $refused['body']);
        self::assertSame('4', $refused['headers']['retry-after']);
        self::assertSame($files, $this->files(), 'A refused tick touches nothing, though a Change set is due.');

        $this->clockAt('2027-12-20T00:00:05Z');
        $statuses = array_count_values(array_column($this->getAtOnce(20, self::TICK), 'status'));
        ksort($statuses);

        self::assertSame([200 => 1, 429 => 19], $statuses, 'One tick per window runs, whoever calls.');
        self::assertSame([1], $this->logged());
    }

    public function testTheTickTakesNoTokenInTheQueryStringAndOnlyGet(): void
    {
        $this->scheduleAndCache();
        $this->clockAt('2027-12-20T00:00:30Z');
        $files = $this->files();

        $withToken = $this->get(self::TICK . '?token=geheim');
        $post = $this->request('POST', self::TICK);

        self::assertSame(400, $withToken['status'], $withToken['body']);
        self::assertSame(405, $post['status'], $post['body']);
        self::assertSame('GET', $post['headers']['allow']);
        self::assertSame($files, $this->files(), 'Neither ran the due check, nor used up the window.');
        self::assertSame(200, $this->get(self::TICK)['status']);
    }

    /** Runs Apache, PHP-FPM and its workers on the faked clock, in UTC. */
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

    /** Schedules a new home title at 2027-12-20 00:00 UTC, writes the wake-up and caches the home Page a minute before. */
    private function scheduleAndCache(): void
    {
        $this->schedule(self::CHRISTMAS, '2027-12-20T00:00:00Z', self::HOME_TITLE, self::NEW_TITLE);
        $this->clockAt('2027-12-19T23:59:00Z');
        $this->leporello(['due'], $this->serverEnvironment);
        $this->get('/');
        $this->get('/');
        self::assertSame('cache/index.html', $this->lastServed());
    }

    /**
     * Every file in the webspace with its inode, size, time and hash, so a file written again with
     * the same bytes shows too. The tick's own time in `storage/tick/` is left out.
     *
     * @return array<string, string>
     */
    private function files(): array
    {
        $files = [];
        $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->site, \FilesystemIterator::SKIP_DOTS));
        foreach ($entries as $file) {
            \assert($file instanceof \SplFileInfo);
            $relative = substr($file->getPathname(), strlen($this->site) + 1);
            if ($file->isFile() && !str_starts_with($relative, 'storage/tick/')) {
                $files[$relative] = implode(' ', [$file->getInode(), $file->getSize(), $file->getMTime(), sha1_file($file->getPathname())]);
            }
        }
        ksort($files);

        return $files;
    }

    private function title(string $title): string
    {
        return '<h1 data-field="title">' . htmlspecialchars($title) . '</h1>';
    }
}
