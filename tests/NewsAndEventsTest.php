<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Seam 2: the starter's events and news on Apache, on a faked clock. They are Pages of the Templates
 * `termin` and `neuigkeit`, and the Sections `termine` and `aktuelles` list them. The Site's zone is
 * Europe/Berlin, and Apache runs in UTC.
 */
#[Group('apache')]
final class NewsAndEventsTest extends TestCase
{
    use SecondFactorLogin;
    use FirstAdmin;
    use FakeClock;
    use McpCalls;
    use ApacheWebspace {
        startServer as private startApache;
        tearDown as private tearDownApache;
    }

    private const string KURS = 'pg_01MAC74CGM9KQD1MBMR9VNNMZP';
    private const array EVENTS = ['Brotbackkurs für Einsteiger', 'Hoffest zum Frühlingsanfang', 'Wochenmarkt Westerland'];

    protected static function siteFixture(): string
    {
        return dirname(__DIR__) . '/starter';
    }

    public function testAnEventLeavesTheUpcomingListAtItsBoundaryWithNoPublishAndThatBoundaryWasTheWakeUp(): void
    {
        $this->clockAt('2027-03-12T09:00:00Z');
        self::assertSame(self::EVENTS, $this->listed('/termine/'));
        self::assertSame(['RewriteCond %{TIME} <20270313230000'], $this->wakeUpConditions(), 'The Brotbackkurs on 13 March ends with its day in Berlin.');
        $log = glob("$this->site/content/.changes/log/*/*.json");

        $this->clockAt('2027-03-13T22:59:59Z');
        self::assertSame(self::EVENTS, $this->listed('/termine/'), 'The event stays through its day, though it began at 10:00.');
        self::assertSame('cache/termine/index.html', $this->lastServed());

        $this->clockAt('2027-03-13T23:00:00Z');
        self::assertSame(array_slice(self::EVENTS, 1), $this->listed('/termine/'));
        self::assertSame('index.php', $this->lastServed());
        self::assertSame($log, glob("$this->site/content/.changes/log/*/*.json"), 'Nothing was published.');
        self::assertSame(['RewriteCond %{TIME} <20270320230000'], $this->wakeUpConditions(), 'The Hoffest is next.');
        self::assertSame(200, $this->get('/termine/brotbackkurs/')['status'], 'The event keeps its own Page.');

        // The Wochenmarkt runs from 3 April to 30 October, so it stays past the day it began.
        $this->clockAt('2027-10-30T21:59:59Z');
        self::assertSame(['Wochenmarkt Westerland'], $this->listed('/termine/'));
        self::assertSame(['RewriteCond %{TIME} <20271030220000'], $this->wakeUpConditions());
        $this->clockAt('2027-10-30T22:00:00Z');
        self::assertSame([], $this->listed('/termine/'));
        self::assertStringContainsString('Gerade steht kein Termin an.', $this->get('/termine/')['body']);
    }

    public function testAnEventPrintsItsDatesOnItsPageAndInTheListInTheOrderTheyComeAndAChangedDateMovesIt(): void
    {
        $this->clockAt('2027-03-12T09:00:00Z');
        self::assertStringContainsString('<time datetime="2027-03-13T10:00" data-field="start">13. März 2027, 10:00 Uhr</time>', $this->get('/termine/brotbackkurs/')['body']);
        $list = $this->get('/termine/')['body'];
        self::assertStringContainsString('<time datetime="2027-03-13T10:00">13. März 2027, 10:00 Uhr</time></p>', $list);
        self::assertStringContainsString('<time datetime="2027-04-03T08:00">3. April 2027, 08:00 Uhr</time> bis <time datetime="2027-10-30">30. Oktober 2027</time>', $list);
        self::assertStringContainsString('<h3><a href="/termine/brotbackkurs/">Brotbackkurs für Einsteiger</a></h3>', $list);

        $this->publishNow([['page' => self::KURS, 'field' => 'start', 'before' => '2027-03-13T10:00', 'after' => '2027-03-27T10:00']]);

        self::assertSame(['RewriteCond %{TIME} <20270320230000'], $this->wakeUpConditions(), 'The Hoffest now ends first.');
        self::assertSame([self::EVENTS[1], self::EVENTS[0], self::EVENTS[2]], $this->listed('/termine/'));
        self::assertSame('cache/termine/index.html', $this->lastServed(), 'Publish rendered the list again.');
    }

    public function testAktuellesListsTheNewestNewsFirstUntilTheLastDayItShows(): void
    {
        $this->clockAt('2026-12-23T09:00:00Z');
        self::assertSame(['Neu: Möwenkruste', 'Stollen vorbestellen'], $this->listed('/aktuelles/'));

        $this->publishNow([
            ['page' => 'pg_01MAEMNEVES000000000000000', 'field' => '$page', 'before' => null, 'after' => ['format' => 1, 'id' => 'pg_01MAEMNEVES000000000000000', 'template' => 'neuigkeit', 'status' => 'listed', 'fields' => [
                'title' => 'Zwischen den Jahren geöffnet', 'datum' => '2026-12-22', 'bis' => '2026-12-31', 'kurztext' => null, 'inhalt' => null,
            ]]],
            ['page' => 'pg_01MAEMNEVES000000000000000', 'field' => '$path', 'before' => null, 'after' => 'aktuelles/zwischen-den-jahren'],
        ]);

        $news = ['Zwischen den Jahren geöffnet', 'Neu: Möwenkruste', 'Stollen vorbestellen'];
        self::assertSame($news, $this->listed('/aktuelles/'));
        self::assertSame($news, $this->listed('/'), 'The home Page lists them too.');
        $this->clockAt('2026-12-23T23:00:00Z');
        self::assertSame(array_slice($news, 0, 2), $this->listed('/aktuelles/'), 'Stollen was shown until 23 December.');
        $page = $this->get('/aktuelles/zwischen-den-jahren/')['body'];
        self::assertStringContainsString('<time datetime="2026-12-22" data-field="datum">22. Dezember 2026</time>', $page);
        self::assertStringContainsString('<address>© 2026 Backstube Möwe', $page);

        $this->clockAt('2026-12-31T23:00:00Z');
        self::assertSame(['Neu: Möwenkruste'], $this->listed('/aktuelles/'));
        $page = $this->get('/aktuelles/zwischen-den-jahren/')['body'];
        self::assertSame('cache/aktuelles/zwischen-den-jahren/index.html', $this->lastServed(), 'The first visit of the year rendered every cached Page that names the year.');
        self::assertStringContainsString('<address>© 2027 Backstube Möwe', $page);
    }

    /** What #77 has Claude and ChatGPT do. */
    public function testAnAssistantProposesAnEventAndItIsListedOnceAccepted(): void
    {
        $this->clockAt('2027-03-12T09:00:00Z');
        $this->connectAssistant('anna@backstube-moewe.test', 'Sauerteig seit 1987');
        self::assertSame(self::EVENTS, $this->listed('/termine/'));
        $propose = fn (mixed $start, mixed $ende): array => ['note' => 'Osterbacken als neuer Termin', 'changes' => [
            ['op' => 'create_page', 'template' => 'termin', 'path' => 'termine/osterbacken', 'fields' => ['title' => 'Osterbacken für Kinder', 'start' => $start, 'ende' => $ende, 'kategorie' => 'kurs']],
        ]];

        $schema = $this->tool('get_schema', ['template' => 'termin']);
        self::assertStringContainsString('"start":{"title":"Beginn","description":"date and time as YYYY-MM-DDTHH:MM, required"', (string) json_encode($schema, JSON_UNESCAPED_UNICODE));
        $refused = $this->toolError('propose_change', $propose('27.03.2027', '2027-02-30'));
        self::assertStringContainsString('changes[0].fields.start (Beginn): must be a date as YYYY-MM-DDTHH:MM, got "27.03.2027"', $refused);
        self::assertStringContainsString('changes[0].fields.ende (Letzter Tag): must be a date as YYYY-MM-DD, got "2027-02-30"', $refused);

        $id = self::str($this->tool('propose_change', $propose('2027-03-19T10:00', null))['id']);
        self::assertSame(self::EVENTS, $this->listed('/termine/'), 'A Proposal is not live.');
        [$exitCode, $stdout] = $this->leporello(['publish', $id], $this->serverEnvironment);
        self::assertSame(0, $exitCode, $stdout);

        self::assertSame([self::EVENTS[0], 'Osterbacken für Kinder', ...array_slice(self::EVENTS, 1)], $this->listed('/termine/'));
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

    /** @return list<string> the titles of the Pages the Section lists, in its order */
    private function listed(string $path): array
    {
        $response = $this->get($path);
        self::assertSame(200, $response['status'], $this->serverLog());
        preg_match_all('~<li class="(?:termine|aktuelles)-eintrag">.*?<h3><a href="[^"]+">([^<]+)</a></h3>~s', $response['body'], $found);

        return $found[1];
    }

    /** @param list<array<string, mixed>> $changes */
    private function publishNow(array $changes): void
    {
        $id = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z';
        @mkdir("$this->site/content/.changes/pending");
        file_put_contents("$this->site/content/.changes/pending/$id.json", json_encode(['id' => $id, 'status' => 'editing', 'format' => 1, 'author' => 'user:anna', 'changes' => $changes], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        [$exitCode, $stdout, $stderr] = $this->leporello(['publish', $id], $this->serverEnvironment);
        self::assertSame(0, $exitCode, $stdout . $stderr);
    }
}
