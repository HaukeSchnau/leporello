<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Seam 2 on Apache in UTC, with a faked clock: `.htaccess` serves the cache until the next wake-up,
 * and the first visit from that second on reaches PHP, which applies what is due and serves the
 * new page.
 */
#[Group('apache')]
final class WakeUpTest extends TestCase
{
    use SecondFactorLogin;
    use FirstAdmin;
    use WakeUpHarness;
    use ApacheWebspace {
        startServer as private startApache;
        tearDown as private tearDownApache;
    }

    private const string TERMINE = 'pg_01JFQ9TERM0000000000000000';
    private const string LATER = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y1A';
    private const string DEADLINE = '2027-12-20T00:00:00Z';

    public function testAChangeSetDueAtTheDeadlineGoesLiveOnThatSecond(): void
    {
        $this->schedule(self::CHRISTMAS, self::DEADLINE, self::HOME_TITLE, 'Weihnachten: 8–12 Uhr');
        $this->clockAt('2027-12-19T23:59:00Z');
        $this->leporello(['due'], $this->serverEnvironment);
        self::assertStringContainsString("RewriteCond %{TIME} <20271220000000\n", $this->read('.htaccess'));
        $this->get('/');

        $this->clockAt('2027-12-19T23:59:59Z');
        $before = $this->get('/');

        self::assertSame('cache/index.html', $this->lastServed());
        self::assertStringContainsString('<h1 data-field="title">' . htmlspecialchars(self::HOME_TITLE) . '</h1>', $before['body']);

        $this->clockAt(self::DEADLINE);
        $at = $this->get('/');

        self::assertSame('index.php', $this->lastServed());
        self::assertSame(200, $at['status']);
        self::assertStringContainsString('<h1 data-field="title">Weihnachten: 8–12 Uhr</h1>', $at['body']);
        self::assertSame([1], $this->logged());
        self::assertSame(self::DEADLINE, self::decode($this->read('content/.changes/log/0000/00000001.json'))['appliedAt']);

        $this->clockAt('2027-12-20T00:00:01Z');
        $after = $this->get('/');

        self::assertSame('cache/index.html', $this->lastServed(), 'The waking visit wrote the next wake-up.');
        self::assertSame($at['body'], $after['body']);
    }

    public function testACliPublishAfterAnUnappliedDeadlineKeepsTheWakeUpSoTheNextVisitAppliesIt(): void
    {
        $this->schedule(self::CHRISTMAS, self::DEADLINE, self::HOME_TITLE, 'Weihnachten: 8–12 Uhr');
        $this->clockAt('2027-12-19T23:59:00Z');
        $this->leporello(['due'], $this->serverEnvironment);
        $this->get('/');

        // Nobody visits at the deadline, and then another Change set goes live from the CLI.
        $this->clockAt('2027-12-20T00:05:00Z');
        [$exitCode, $stdout] = $this->publishByCli('cs_01JFQ8M3XK7T9V2B5N4R6W8Y2B', [
            ['page' => self::TERMINE, 'field' => 'title', 'before' => 'Termine', 'after' => 'Termine im Advent'],
        ]);
        self::assertSame(0, $exitCode, $stdout);

        self::assertStringContainsString("RewriteCond %{TIME} <20271220000000\n", $this->read('.htaccess'));
        $visit = $this->get('/');

        self::assertSame('index.php', $this->lastServed());
        self::assertStringContainsString('<h1 data-field="title">Weihnachten: 8–12 Uhr</h1>', $visit['body']);
        self::assertSame([1, 2], $this->logged());
        $this->clockAt('2027-12-20T00:05:01Z');
        $this->get('/');
        self::assertSame('cache/index.html', $this->lastServed(), 'Once applied, the deadline no longer holds the wake-up.');
    }

    public function testTheRuleComparesAsTextAndHasNoTimeLineWithNothingPending(): void
    {
        $this->clockAt('2027-12-19T12:00:00Z');
        $this->get('/');
        self::assertSame([], $this->wakeUpConditions());

        $this->schedule(self::CHRISTMAS, self::DEADLINE, self::HOME_TITLE, 'Weihnachten: 8–12 Uhr');
        $this->leporello(['due'], $this->serverEnvironment);
        $scheduled = $this->read('.htaccess');

        self::assertCount(1, $this->wakeUpConditions(), $scheduled);
        self::assertStringNotContainsString('-lt', $scheduled);

        $this->clockAt('2027-12-20T08:00:00Z');
        $this->get('/');

        self::assertSame([1], $this->logged());
        self::assertSame([], $this->wakeUpConditions());
        self::assertStringNotContainsString('-lt', $this->read('.htaccess'));
    }

    public function testTwentyVisitorsRightAfterTheDeadlineApplyItOnceAndAllGetTheNewPage(): void
    {
        // A slow render keeps the visitors inside PHP together, as the spike's 500 ms render did.
        $template = $this->release() . '/site/templates/abschnitte.php';
        file_put_contents($template, "<?php usleep(200_000); ?>\n" . file_get_contents($template));
        $this->schedule(self::CHRISTMAS, self::DEADLINE, self::HOME_TITLE, 'Weihnachten: 8–12 Uhr');
        $this->clockAt('2027-12-19T23:59:00Z');
        $this->leporello(['due'], $this->serverEnvironment);
        $this->get('/');

        $this->clockAt('2027-12-20T00:00:01Z');
        $responses = $this->getAtOnce(20, '/');

        self::assertSame([1], $this->logged());
        foreach ($responses as $i => $response) {
            self::assertSame(200, $response['status'], "visitor $i");
            self::assertStringContainsString('<h1 data-field="title">Weihnachten: 8–12 Uhr</h1>', $response['body'], "visitor $i");
        }
        $this->get('/');
        self::assertSame('cache/index.html', $this->lastServed());
    }

    public function testADueChangeSetWhoseBeforeNoLongerMatchesTurnsConflictedAndThePageStays(): void
    {
        $this->schedule(self::CHRISTMAS, self::DEADLINE, 'Ein alter Titel', 'Weihnachten: 8–12 Uhr');
        $this->clockAt('2027-12-19T23:59:00Z');
        $this->leporello(['due'], $this->serverEnvironment);
        $before = $this->get('/');

        $this->clockAt(self::DEADLINE);
        $at = $this->get('/');

        self::assertSame('index.php', $this->lastServed());
        self::assertSame($before['body'], $at['body']);
        self::assertSame([], $this->logged());
        $pending = self::decode($this->read('content/.changes/pending/' . self::CHRISTMAS . '.json'));
        self::assertSame('conflicted', $pending['status']);
        self::assertSame([['page' => self::HOME, 'field' => 'title', 'now' => self::HOME_TITLE]], $pending['conflicts']);
        self::assertSame([], $this->wakeUpConditions());
        $this->get('/');
        self::assertSame('cache/index.html', $this->lastServed());
    }

    public function testAListBuiltWithTheDateHelpersDropsAnItemAtItsBoundaryWhichIsTheWakeUp(): void
    {
        // Wall-clock dates in the Site's zone, Europe/Berlin: the market ends as 20 December
        // begins there, which is 23:00 UTC the day before.
        file_put_contents($this->release() . '/site/templates/seite.php', <<<'PHP'
            <?php /** @var \Leporello\Render\PageView&object{title: \Leporello\Render\Text} $page */ /** @var \Leporello\Render\Dates $dates */ ?>
            <h1 data-field="title"><?= $page->title ?></h1>
            <ul>
            <?php foreach (['Adventsmarkt' => '2027-12-20', 'Neujahrsbrezeln' => '2028-01-01T12:00'] as $name => $ends) { if (!$dates->hasPassed($ends)) { echo "<li>$name</li>\n"; } } ?>
            </ul>

            PHP);
        $this->schedule(self::CHRISTMAS, '2027-12-24T08:00:00Z', self::HOME_TITLE, 'Weihnachten: 8–12 Uhr');
        $this->clockAt('2027-12-19T22:59:00Z');
        $this->get('/termine/');
        self::assertStringContainsString("RewriteCond %{TIME} <20271219230000\n", $this->read('.htaccess'), 'The boundary comes before the Change set.');
        [, $due] = $this->leporello(['due'], $this->serverEnvironment);
        self::assertSame(['applied' => [], 'nextWakeUp' => '2027-12-19T23:00:00Z'], self::decode($due));

        $this->clockAt('2027-12-19T22:59:59Z');
        $before = $this->get('/termine/');

        self::assertSame('cache/termine/index.html', $this->lastServed());
        self::assertStringContainsString('<li>Adventsmarkt</li>', $before['body']);

        $this->clockAt('2027-12-19T23:00:00Z');
        $at = $this->get('/termine/');

        self::assertSame('index.php', $this->lastServed());
        self::assertStringNotContainsString('Adventsmarkt', $at['body']);
        self::assertStringContainsString('<li>Neujahrsbrezeln</li>', $at['body']);
        self::assertSame([], $this->logged());
        self::assertStringContainsString("RewriteCond %{TIME} <20271224080000\n", $this->read('.htaccess'), 'Now the Change set comes first.');

        $this->clockAt('2027-12-19T23:00:01Z');
        self::assertSame($at['body'], $this->get('/termine/')['body']);
        self::assertSame('cache/termine/index.html', $this->lastServed());
    }

    public function testAKillAtAnyCrashPointWhileDatedContentEndsLeavesNoPageBehind(): void
    {
        $this->offerUntil(['Kontakt' => '2027-12-20', 'Termine' => '2027-12-20']);
        $this->clockAt('2027-12-19T12:00:00Z');
        $kept = [];
        foreach (['/kontakt/', '/termine/'] as $path) {
            self::assertStringContainsString('Angebot', $this->get($path)['body']);
        }
        foreach (['.boundaries', '.wake', 'kontakt/index.html', 'termine/index.html'] as $file) {
            $kept["cache/$file"] = $this->read("cache/$file");
        }
        $kept['.htaccess'] = $this->read('.htaccess');
        $this->clockAt('2027-12-19T23:00:00Z');

        for ($n = 1; ; $n++) {
            foreach ($kept as $file => $bytes) {
                file_put_contents("$this->site/$file", $bytes);
            }
            [$exitCode] = $this->leporello(['due'], $this->serverEnvironment + ['LEPORELLO_TEST_CRASH_AT' => (string) $n]);
            foreach (['/kontakt/', '/termine/'] as $path) {
                self::assertStringNotContainsString('Angebot', $this->get($path)['body'], "$path after a kill at crash point $n");
            }
            if ($exitCode !== 9) {
                break;
            }
        }
        self::assertGreaterThan(5, $n, 'The run should pass several crash points.');
    }

    public function testRewritingHtaccessUnderLoadGivesNoFailedResponses(): void
    {
        $this->clockAt('2027-12-19T12:00:00Z');
        $this->get('/');
        $this->get('/termine/');
        $statuses = [];
        $rules = [];
        for ($round = 0; $round < 40; $round++) {
            // Each round moves the wake-up, so `leporello due` writes a new `.htaccess` while visitors arrive.
            $this->schedule(self::LATER, sprintf('2027-12-2%dT08:00:00Z', 1 + $round % 2), self::HOME_TITLE, 'Später');
            $due = $this->startLeporello(['due']);
            do {
                foreach ([...$this->getAtOnce(4, '/'), ...$this->getAtOnce(4, '/termine/')] as $response) {
                    $statuses[] = $response['status'];
                }
                $status = proc_get_status($due);
            } while ($status['running']);
            proc_close($due);
            self::assertSame(0, $status['exitcode'], (string) @file_get_contents($this->clockFolder() . '/leporello.log'));
            $rules[$this->read('.htaccess')] = true;
        }

        self::assertCount(2, $rules, 'The rule flipped between two wake-ups.');
        self::assertGreaterThan(300, count($statuses));
        self::assertSame([200], array_values(array_unique($statuses)));
        self::assertStringNotContainsString('htaccess', (string) file_get_contents($this->serverRun() . '/error.log'));
    }

    public function testDueRendersNothingAndTheNextVisitRecordsTheWakeUpOfWhatItRenders(): void
    {
        $this->offerUntil(['Weihnachten: 8–12 Uhr' => '2027-12-27']);
        $this->schedule(self::CHRISTMAS, self::DEADLINE, self::HOME_TITLE, 'Weihnachten: 8–12 Uhr');
        $this->schedule(self::LATER, '2027-12-31T00:00:00Z', 'Weihnachten: 8–12 Uhr', 'Silvester');
        $this->clockAt('2027-12-19T23:59:00Z');
        $this->get('/');
        file_put_contents($this->rendersFile(), '');

        $this->clockAt(self::DEADLINE);
        [$exitCode, $stdout] = $this->leporello(['due'], $this->serverEnvironment);

        self::assertSame(0, $exitCode, $stdout);
        self::assertSame(['applied' => [['result' => 'live', 'id' => self::CHRISTMAS, 'seq' => 1]], 'nextWakeUp' => '2027-12-31T00:00:00Z'], self::decode($stdout));
        self::assertSame([], $this->renders());

        // Only the Page the new title renders knows this boundary, and it comes before the later Change set.
        $this->clockAt('2027-12-20T00:00:01Z');
        self::assertStringContainsString('<p>Angebot bis 2027-12-27</p>', $this->get('/')['body']);
        self::assertSame('index.php', $this->lastServed());
        self::assertStringContainsString("RewriteCond %{TIME} <20271226230000\n", $this->read('.htaccess'));
        $this->clockAt('2027-12-20T00:00:02Z');
        $this->get('/');
        self::assertSame('cache/index.html', $this->lastServed());
        self::assertSame(['de Weihnachten: 8–12 Uhr'], $this->renders());
    }

    public function testAnEnglishPageRecordsItsBoundaryUnderItsEnglishPathAndReRendersAtIt(): void
    {
        $this->offerUntil(['Events' => '2027-12-20']);
        $this->clockAt('2027-12-19T22:00:00Z');
        [$exitCode, $stdout] = $this->publishByCli('cs_01JFQ8M3XK7T9V2B5N4R6W8Y2B', [
            ['page' => self::TERMINE, 'field' => '$slug', 'lang' => 'en', 'before' => null, 'after' => ['value' => 'events', 'source' => self::source('termine')]],
            ['page' => self::TERMINE, 'field' => 'title', 'lang' => 'en', 'before' => null, 'after' => ['value' => 'Events', 'source' => self::source('Termine')]],
        ]);
        self::assertSame(0, $exitCode, $stdout);

        $this->get('/en/events/');
        self::assertSame(['/en/events/' => (int) strtotime('2027-12-19T23:00:00Z')], self::decode($this->read('cache/.boundaries')));
        self::assertStringContainsString("RewriteCond %{TIME} <20271219230000\n", $this->read('.htaccess'));

        $this->clockAt('2027-12-19T22:59:59Z');
        self::assertStringContainsString('<p>Angebot bis 2027-12-20</p>', $this->get('/en/events/')['body']);
        self::assertSame('cache/en/events/index.html', $this->lastServed());

        $this->clockAt('2027-12-19T23:00:00Z');
        $at = $this->get('/en/events/');

        self::assertSame('index.php', $this->lastServed());
        self::assertStringContainsString('<h1 data-field="title">Events</h1>', $at['body']);
        self::assertStringNotContainsString('Angebot', $at['body']);
        self::assertSame([], $this->wakeUpConditions());
        $this->clockAt('2027-12-19T23:00:01Z');
        self::assertSame($at['body'], $this->get('/en/events/')['body']);
        self::assertSame('cache/en/events/index.html', $this->lastServed());
    }

    public function testAPageWhoseBoundaryComesWhileItRendersIsNotStored(): void
    {
        $this->offerUntil(['Kontakt' => '2027-12-20']);
        $this->clockAt('2027-12-19T22:59:59Z');
        $this->clockPassesDuringTheNextRender('2027-12-19T23:00:01Z');

        self::assertStringContainsString('Angebot', $this->get('/kontakt/')['body']);

        self::assertFileDoesNotExist("$this->site/cache/kontakt/index.html");
        self::assertStringNotContainsString('Angebot', $this->get('/kontakt/')['body']);
    }

    public function testACachedPageWhoseBoundaryComesWhileAnotherPageRendersEndsAtTheNextVisit(): void
    {
        $this->offerUntil(['Kontakt' => '2027-12-20']);
        $this->clockAt('2027-12-19T22:59:59Z');
        self::assertStringContainsString('Angebot', $this->get('/kontakt/')['body']);
        $this->clockPassesDuringTheNextRender('2027-12-19T23:00:01Z');

        self::assertSame(200, $this->get('/termine/')['status']);

        self::assertStringNotContainsString('Angebot', $this->get('/kontakt/')['body'], 'Its offer is over.');
        self::assertSame('index.php', $this->lastServed());
        $this->get('/kontakt/');
        self::assertSame('cache/kontakt/index.html', $this->lastServed(), 'Cached again, with nothing ahead.');
    }

    public function testClearingTheWholeCacheKeepsSeqAndTheWakeUpTrueToWhatIsRendered(): void
    {
        $this->offerUntil(['Kontakt' => '2027-12-20', 'Termine' => '2027-12-22']);
        $this->clockAt('2027-12-19T12:00:00Z');
        $this->get('/kontakt/');
        $this->get('/termine/');
        self::assertStringContainsString("RewriteCond %{TIME} <20271219230000\n", $this->read('.htaccess'), 'Kontakt ends first.');

        // A new Translation is one of the changes that clear the whole cache.
        [$exitCode, $stdout] = $this->publishByCli('cs_01JFQ8M3XK7T9V2B5N4R6W8Y2B', [
            ['page' => self::TERMINE, 'field' => 'title', 'lang' => 'en', 'before' => null, 'after' => ['value' => 'Termine', 'source' => self::source('Termine')]],
        ]);
        self::assertSame(0, $exitCode, $stdout);

        $termine = (int) strtotime('2027-12-21T23:00:00Z');
        self::assertFileDoesNotExist("$this->site/cache/kontakt/index.html");
        self::assertSame("1\n", $this->read('cache/.seq'));
        self::assertSame([], $this->wakeUpConditions(), 'The boundaries left with the Pages.');
        $this->get('/termine/');
        $this->get('/en/termine/');
        self::assertSame(['/termine/' => $termine, '/en/termine/' => $termine], self::decode($this->read('cache/.boundaries')));
        self::assertSame("$termine\n", $this->read('cache/.wake'));
        self::assertStringContainsString("RewriteCond %{TIME} <20271221230000\n", $this->read('.htaccess'), 'Kontakt left the cache, and its boundary with it.');

        $this->get('/kontakt/');

        self::assertSame((int) strtotime('2027-12-19T23:00:00Z'), self::decode($this->read('cache/.boundaries'))['/kontakt/'] ?? null);
        self::assertStringContainsString("RewriteCond %{TIME} <20271219230000\n", $this->read('.htaccess'), 'Caching Kontakt again brings its boundary back.');
    }

    public function testAPublishThroughThePanelApiWritesTheWakeUpAsTheCliDoes(): void
    {
        $this->offerUntil(['Termine im Advent' => '2027-12-20']);
        $this->clockAt('2027-12-19T12:00:00Z');
        $this->createFirstAdmin('anna@backstube-moewe.test', 'Sauerteig seit 1987');
        $anna = $this->logIn('anna@backstube-moewe.test', 'Sauerteig seit 1987');
        $this->get('/termine/');
        self::assertSame([], $this->wakeUpConditions());

        $autosave = $this->request('PUT', '/panel/api/pages/' . self::TERMINE . '/change-set', $anna, (string) json_encode(['rev' => 0, 'changes' => [['field' => 'title', 'before' => 'Termine', 'after' => 'Termine im Advent']]]));
        self::assertSame(200, $autosave['status'], $autosave['body']);
        $publish = $this->request('POST', '/panel/api/pages/' . self::TERMINE . '/change-set/publish', $anna, (string) json_encode(['changeSet' => self::changeSetId($autosave), 'rev' => 1]));
        self::assertSame(200, $publish['status'], $publish['body']);

        $this->get('/termine/');
        self::assertStringContainsString("RewriteCond %{TIME} <20271219230000\n", $this->read('.htaccess'));
        $this->clockAt('2027-12-19T22:59:59Z');
        self::assertStringContainsString('<p>Angebot bis 2027-12-20</p>', $this->get('/termine/')['body']);
        self::assertSame('cache/termine/index.html', $this->lastServed());
        $this->clockAt('2027-12-19T23:00:00Z');
        self::assertStringNotContainsString('Angebot', $this->get('/termine/')['body']);
        self::assertSame('index.php', $this->lastServed());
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

    /**
     * Makes `seite` print an offer until the wall-clock moment that its title maps to, through the
     * date helpers, and note each render in rendersFile().
     *
     * @param array<string, string> $untilByTitle
     */
    private function offerUntil(array $untilByTitle): void
    {
        file_put_contents($this->release() . '/site/templates/seite.php', sprintf(<<<'PHP'
            <?php /** @var \Leporello\Render\PageView&object{title: \Leporello\Render\Text} $page */ /** @var \Leporello\Render\Dates $dates */ ?>
            <?php file_put_contents(%s, $page->lang() . ' ' . $page->title->raw() . "\n", FILE_APPEND); ?>
            <h1 data-field="title"><?= $page->title ?></h1>
            <?php $until = %s[$page->title->raw()] ?? null; if ($until !== null && !$dates->hasPassed($until)) { echo "<p>Angebot bis $until</p>\n"; } ?>

            PHP, var_export($this->rendersFile(), true), var_export($untilByTitle, true)));
    }

    /** Makes the next render of `seite` take the clock to $instant before it ends. */
    private function clockPassesDuringTheNextRender(string $instant): void
    {
        $next = $this->clockFolder() . '/next';
        file_put_contents($next, (string) strtotime($instant));
        file_put_contents($this->release() . '/site/templates/seite.php', sprintf("\n<?php if (is_file(%1\$s)) { rename(%1\$s, %2\$s); } ?>\n", var_export($next, true), var_export($this->clockFile(), true)), FILE_APPEND);
    }

    private function rendersFile(): string
    {
        return $this->clockFolder() . '/renders';
    }

    /** @return list<string> each render since rendersFile() was emptied, as `<lang> <title>` */
    private function renders(): array
    {
        return file($this->rendersFile(), FILE_IGNORE_NEW_LINES) ?: [];
    }

    /**
     * Writes an editing Change set and publishes it with the CLI on the faked clock.
     *
     * @param list<array<string, mixed>> $changes
     * @return array{int, string, string}
     */
    private function publishByCli(string $id, array $changes): array
    {
        @mkdir("$this->site/content/.changes/pending");
        file_put_contents("$this->site/content/.changes/pending/$id.json", json_encode([
            'id' => $id,
            'status' => 'editing',
            'format' => 2,
            'author' => 'user:anna',
            'changes' => $changes,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        return $this->leporello(['publish', $id], $this->serverEnvironment);
    }

    /** The source hash of a string, as the spec defines it. */
    private static function source(string $value): string
    {
        return substr(hash('sha256', json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)), 0, 16);
    }

    /**
     * Starts `leporello` in the docroot on the faked clock without waiting for it.
     *
     * @param list<string> $arguments
     * @return resource
     */
    private function startLeporello(array $arguments)
    {
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/bin/leporello', ...$arguments],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', $this->clockFolder() . '/leporello.log', 'a']],
            $pipes,
            $this->site,
            $this->serverEnvironment + getenv(),
        );
        self::assertIsResource($process);

        return $process;
    }
}
