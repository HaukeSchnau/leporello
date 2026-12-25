<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What waits for a Publish on a webspace. Building the search index takes most of one, so it runs once the Site
 * lock is free, under a lock of its own. The tests stop a Publish at a crash point in the middle of that.
 */
final class PublishWaitTest extends TestCase
{
    use Webspace;

    private const string HOME = 'pg_01JFQ9H0ME0000000000000000';
    private const string KONTAKT = 'pg_01JFQ9K0NTAKT0000000000000';
    private const string FIRST_TITLE = 'Backstube Möwe – Brot & Kuchen';

    /** @return iterable<string, array{'flock'|'mkdir'}> */
    public static function locks(): iterable
    {
        yield 'flock' => ['flock'];
        yield 'mkdir' => ['mkdir'];
    }

    /** @param 'flock'|'mkdir' $mode */
    #[DataProvider('locks')]
    public function testAVisitorOfAPageThatIsNotCachedGetsItWhileTheIndexIsStillBuilt(string $mode): void
    {
        $this->chooseLock($mode);
        $publish = $this->start('indexStarted', self::HOME, 'title', self::FIRST_TITLE, 'Sommerfest am Hafen');

        $response = $this->get('/');
        $isBuilding = proc_get_status($publish)['running'];

        self::assertSame(200, $response['status'], $this->serverLog());
        self::assertStringContainsString('Sommerfest am Hafen', $response['body']);
        self::assertTrue($isBuilding, 'The visitor did not wait for the index.');
        self::assertSame(0, proc_close($publish));
        self::assertSame(['/'], $this->found('Sommerfest'));
    }

    /** @param 'flock'|'mkdir' $mode */
    #[DataProvider('locks')]
    public function testAPageThatGoesOfflineWhileAnotherPublishBuildsTheIndexIsNotInItAfterwards(string $mode): void
    {
        $this->chooseLock($mode);
        self::assertSame([0, 'live'], $this->publish(self::HOME, 'title', self::FIRST_TITLE, 'Sommerfest'));
        self::assertSame(['/kontakt/'], $this->found('Kontakt'));
        $publish = $this->start('indexStarted', self::HOME, 'title', 'Sommerfest', 'Herbstmarkt');

        self::assertSame([0, 'live'], $this->publish(self::KONTAKT, '$status', 'listed', 'draft'));

        self::assertSame([], $this->found('Kontakt'));
        self::assertSame(['/'], $this->found('Herbstmarkt'));
        self::assertSame(0, proc_close($publish));
        self::assertSame([], $this->found('Kontakt'), 'The slower Publish does not bring it back.');
        $manifest = self::decode($this->read('search/de/manifest.json'));
        self::assertSame([3, null], [$manifest['seq'], $manifest['previous']]);
        self::assertCount(2, array_diff(scandir("$this->site/search/de") ?: [], ['.', '..']), 'The manifest and one version: the ones that hold the Page are gone.');
    }

    /** @param 'flock'|'mkdir' $mode */
    #[DataProvider('locks')]
    public function testAPublishOvertakenBeforeItReadThePagesLeavesTheIndexToTheOther(string $mode): void
    {
        $this->chooseLock($mode);
        $first = $this->start('search-locked', self::HOME, 'title', self::FIRST_TITLE, 'Sommerfest');

        self::assertSame([0, 'live'], $this->publish(self::KONTAKT, 'title', 'Kontakt', 'Anfahrt'));

        self::assertSame(0, proc_close($first));
        self::assertSame(['/'], $this->found('Sommerfest'));
        self::assertSame(['/kontakt/'], $this->found('Anfahrt'));
        self::assertSame(2, self::decode($this->read('search/de/manifest.json'))['seq']);
    }

    public function testAPublishThatHidesAPageKeepsItsLeaseWhileItWaitsForTheIndexOfAnother(): void
    {
        $this->chooseLock('mkdir');
        $lease = ['LEPORELLO_LOCK_LEASE' => '4'];
        self::assertSame([0, 'live'], $this->publish(self::HOME, 'title', self::FIRST_TITLE, 'Sommerfest'));
        // Neither build outlasts the lease, but the second Publish waits for the first one's and then builds its own.
        $first = $this->start('indexStarted', self::HOME, 'title', 'Sommerfest', 'Herbstmarkt', $lease);
        $hides = $this->start('indexStarted', self::KONTAKT, '$status', 'listed', 'draft', $lease);

        self::assertSame([0, 'live'], $this->publish(self::HOME, 'title', 'Herbstmarkt', 'Wintermarkt', $lease));

        self::assertSame([0, 0], [proc_close($first), proc_close($hides)], 'Nobody stole its lock.');
        self::assertSame([], $this->found('Kontakt'));
        self::assertSame(['/'], $this->found('Wintermarkt'));
    }

    /**
     * Starts a Publish that sleeps for 3 seconds at the crash point $at, and waits until its Change set is applied.
     *
     * @param array<string, string> $env
     * @return resource
     */
    private function start(string $at, string $page, string $field, string $before, string $after, array $env = [])
    {
        $id = $this->pending($page, $field, $before, $after);
        $env += ['LEPORELLO_TEST_PAUSE_AT' => "$at:3"] + getenv();
        $publish = proc_open([PHP_BINARY, dirname(__DIR__) . '/bin/leporello', 'publish', $id], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $this->site, $env);
        self::assertIsResource($publish);
        for ($until = microtime(true) + 10; is_file("$this->site/content/.changes/pending/$id.json") && microtime(true) < $until; clearstatcache()) {
            usleep(10_000);
        }
        // Until it is asleep: the rest of what it does first takes some hundredths of a second.
        usleep(500_000);

        return $publish;
    }

    /**
     * @param array<string, string> $env
     * @return array{int, mixed} the exit code and the result
     */
    private function publish(string $page, string $field, string $before, string $after, array $env = []): array
    {
        [$exitCode, $stdout] = $this->leporello(['publish', $this->pending($page, $field, $before, $after)], $env);

        return [$exitCode, self::decode($stdout)['result'] ?? $stdout];
    }

    private function pending(string $page, string $field, string $before, string $after): string
    {
        $id = 'cs_01JFZ' . strtoupper(substr(hash('sha256', "$page$field$after"), 0, 21));
        @mkdir("$this->site/content/.changes/pending", 0777, true);
        $change = ['page' => $page, 'field' => $field, 'before' => $before, 'after' => $after] + ($field === 'title' ? ['lang' => 'de'] : []);
        file_put_contents("$this->site/content/.changes/pending/$id.json", json_encode(['id' => $id, 'status' => 'editing', 'format' => 2, 'author' => 'user:anna', 'changes' => [$change]], JSON_THROW_ON_ERROR));

        return $id;
    }

    /** @return list<mixed> the URLs a German search finds */
    private function found(string $query): array
    {
        $hits = self::decode($this->leporello(['search', $query])[1])['hits'];
        self::assertIsArray($hits);

        return array_column($hits, 'url');
    }
}
