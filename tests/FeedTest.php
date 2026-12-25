<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Seam 2 on Apache: a Page in a second format beside its HTML, for calendars and feed readers. */
#[Group('apache')]
final class FeedTest extends TestCase
{
    use FakeClock;
    use OldAddresses;
    use RedirectChanges;
    use SchoolNews;
    use SearchPages;
    use ApacheWebspace {
        startServer as private startApache;
        tearDown as private tearDownApache;
    }

    private function startServer(): void
    {
        $this->serverEnvironment = $this->fakeClock('UTC');
        $this->clockAt('2027-01-31T12:00:00Z');
        $this->addSchoolNews($this->release());
        $this->startApache();
    }

    protected function tearDown(): void
    {
        $this->tearDownApache();
        $this->removeClock();
    }

    public function testAFeedHasItsOwnTypeAndNoLayoutAndComesFromTheCacheUntilAPageItShowsChanges(): void
    {
        foreach (['index.php', 'cache/termine.ics'] as $from) {
            $calendar = $this->get('/termine.ics');
            self::assertSame(200, $calendar['status'], $this->serverLog());
            self::assertSame($from, $this->lastServed());
            self::assertSame(['text/calendar; charset=utf-8', 'no-cache'], [$calendar['headers']['content-type'] ?? null, $calendar['headers']['cache-control'] ?? null]);
            self::assertStringStartsWith("BEGIN:VCALENDAR\r\n", $calendar['body']);
            self::assertStringEndsWith("END:VCALENDAR\r\n", $calendar['body']);
        }
        foreach (['index.php', 'cache/aktuelles.xml'] as $from) {
            self::assertSame('application/xml; charset=utf-8', $this->get('/aktuelles.xml')['headers']['content-type'] ?? null);
            self::assertSame($from, $this->lastServed());
        }

        $this->publish([[self::KURS, 'title', null, 'Brotbackkurs', 'Kuchenkurs']]);
        self::assertStringContainsString("\r\nSUMMARY:Kuchenkurs\r\n", $this->get('/termine.ics')['body'], 'An event it lists.');
        $this->publish([[self::KURS, 'raum', null, 'Backstube', 'Hof']]);
        self::assertStringContainsString("\r\nLOCATION:Hof\r\n", $this->get('/termine.ics')['body']);
        $this->get('/termine/');
        $this->publish([[self::TERMINE, 'title', null, 'Termine', 'Kalender']]);
        self::assertStringContainsString("\r\nX-WR-CALNAME:Kalender\r\n", $this->get('/termine.ics')['body'], 'Its own Page.');
    }

    public function testAVisitorGetsTheFeedWhileItsCachedFileIsDeleted(): void
    {
        $this->get('/termine/');
        $this->get('/termine.ics');
        $visitors = new Hammer($this->address, 'backstube-moewe.test', ['/termine/', '/termine.ics']);
        $visitors->runWhileTheyGo("$this->site/cache/termine/index.html", "$this->site/cache/termine.ics");

        self::assertSame([], $visitors->report([])['failed'], $this->serverLog());
    }

    /** A change to a Page at the top of the URL tree clears the whole cache, so this one is further down. */
    public function testAFeedOfAPageFurtherDownFollowsThatPage(): void
    {
        file_put_contents($this->release() . '/site/templates/termin.json.php', '<?= json_encode(["title" => $page->title->raw()], JSON_THROW_ON_ERROR) ?>');
        $feed = $this->get('/termine/brotbackkurs.json');
        self::assertSame(['application/json', '{"title":"Brotbackkurs"}'], [$feed['headers']['content-type'] ?? null, $feed['body']]);
        $this->get('/termine/brotbackkurs.json');
        self::assertSame('cache/termine/brotbackkurs.json', $this->lastServed());

        $this->publish([[self::KURS, 'title', null, 'Brotbackkurs', 'Kuchenkurs']]);
        self::assertSame('{"title":"Kuchenkurs"}', $this->get('/termine/brotbackkurs.json')['body']);
    }

    public function testAFeedChangesWhenADateItComparedPasses(): void
    {
        $this->clockAt('2027-02-14T22:59:58Z');
        self::assertStringContainsString('SUMMARY:Brotbackkurs', $this->get('/termine.ics')['body']);
        $this->get('/termine.ics');
        self::assertSame('cache/termine.ics', $this->lastServed());

        $this->clockAt('2027-02-14T23:00:00Z');
        self::assertStringNotContainsString('BEGIN:VEVENT', $this->get('/termine.ics')['body'], 'The course was on the 14th in Berlin.');
        self::assertSame('index.php', $this->lastServed());
    }

    public function testOnlyAPageWhoseTemplateHasTheFormatHasAFeed(): void
    {
        foreach (['/kontakt.xml', '/backstube.ics', '/termine.rss', '/nie.ics', '/termine.ics/', '/cache/termine.ics', '/aktuelles/a.xml'] as $path) {
            $this->get('/termine.ics');
            self::assertSame(404, $this->get($path)['status'], $path);
        }
        // Not cached, as no request with a query or a cookie is.
        self::assertSame(200, $this->get('/termine.ics?abo=1')['status']);
        self::assertSame('text/calendar; charset=utf-8', $this->get('/termine.ics', ['Cookie' => 'a=b'])['headers']['content-type'] ?? null);
        self::assertSame('index.php', $this->lastServed());
    }

    public function testAFeedHasEachLanguageAndGoesWhereItsPageGoes(): void
    {
        self::assertSame([302, '/termine.ics'], $this->leads('/en/termine.ics'), 'No Translation yet.');
        $this->publish(self::translateTermine());
        $calendar = $this->get('/en/events.ics')['body'];
        self::assertStringContainsString("\r\nSUMMARY:Bread baking class\r\n", $calendar);
        self::assertStringContainsString('/en/events/bread-class/', str_replace("\r\n ", '', $calendar));
        self::assertSame([302, '/en/events.ics'], $this->leads('/en/termine.ics'));

        $this->get('/termine.ics');
        $this->publish(self::move(self::TERMINE, 'termine', 'kalender'));
        self::assertSame([301, '/kalender.ics'], $this->leads('/termine.ics'), 'Whoever subscribed keeps the calendar.');
        self::assertSame(200, $this->get('/kalender.ics')['status']);
    }

    public function testAFeedWinsOverAnOldAddress(): void
    {
        $this->redirectOldAddresses(['/termine.ics' => self::KURS, '/alt.ics' => '/termine.ics']);

        self::assertSame(200, $this->get('/termine.ics')['status']);
        self::assertSame([301, '/termine.ics'], $this->leads('/alt.ics'));
    }

    /** The rules of RFC 5545 a calendar program relies on. */
    public function testTheCalendarFollowsRfc5545WhateverTheTextsHold(): void
    {
        $title = 'Brot, Käse; Wein \ Öl';
        $text = str_repeat('Größe 🥐 zählt, ', 12) . "\nund \"mehr\"\x0B";
        $this->publish([
            [self::KURS, 'title', null, 'Brotbackkurs', $title],
            [self::KURS, 'untertitel', null, "Sauerteig von Grund auf\nmit Anna aus der Backstube", $text],
            [self::KURS, 'ende', null, null, '2027-02-16'],
        ]);
        $calendar = $this->get('/termine.ics')['body'];

        self::assertSame(substr_count($calendar, "\n"), substr_count($calendar, "\r\n"));
        foreach (explode("\r\n", $calendar) as $line) {
            self::assertLessThanOrEqual(75, strlen($line));
            self::assertTrue(mb_check_encoding($line, 'UTF-8'), 'No character is cut in two.');
        }
        self::assertDoesNotMatchRegularExpression('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $calendar);
        $lines = explode("\r\n", rtrim(str_replace("\r\n ", '', $calendar)));
        $values = [];
        foreach ($lines as $line) {
            [$name, $value] = explode(':', $line, 2) + [1 => ''];
            $values[$name][] = $value;
        }
        self::assertSame(['2.0'], $values['VERSION']);
        self::assertCount(1, $values['PRODID']);
        self::assertSame([self::KURS], $values['UID'], 'The same event however its title or date changes.');
        self::assertSame(['20270131T120000Z'], $values['DTSTAMP']);
        self::assertSame(['20270214T090000Z'], $values['DTSTART'], '10:00 in Berlin.');
        self::assertSame(['20270216T230000Z'], $values['DTEND'], 'Through its last day in Berlin.');
        self::assertSame(['https://backstube-moewe.test/termine/brotbackkurs/'], $values['URL']);
        self::assertSame(['Brot\, Käse\; Wein \\\\ Öl'], $values['SUMMARY']);
        self::assertSame([str_replace([',', "\n", "\x0B"], ['\,', '\n', ''], $text)], $values['DESCRIPTION']);
    }

    public function testAnEventOfWholeDaysEndsAfterItsLastOne(): void
    {
        $schema = $this->release() . '/site/schema.php';
        file_put_contents($schema, str_replace("Date::make('start', 'Beginn')->required()->withTime()", "Date::make('start', 'Beginn')->required()", (string) file_get_contents($schema)));
        self::assertSame(0, $this->leporello(['build'])[0]);
        $this->publish([[self::KURS, 'start', null, '2027-02-14T10:00', '2027-03-27'], [self::KURS, 'ende', null, null, '2027-03-28']]);
        $calendar = $this->get('/termine.ics')['body'];

        self::assertStringContainsString("\r\nDTSTART;VALUE=DATE:20270327\r\nDTEND;VALUE=DATE:20270329\r\n", $calendar, 'Also over the night the clocks change.');
    }

    public function testAFeedThatSomethingElseCoversIsNamedAndNotExported(): void
    {
        file_put_contents($this->release() . '/site/templates/seite.xml.php', '<page><?= $page->title ?></page>');
        foreach (['index' => 'Verzeichnis', 'sitemap' => 'Karte'] as $slug => $title) {
            $this->writePage($slug, 'seite', 'listed', ['title' => $title]);
        }

        $render = self::decode($this->leporello(['check'])[1])['render'];
        self::assertIsArray($render);
        self::assertSame([
            "its Feed would be at /index.ics, which is the home Page's, so nobody can reach it; give the Page another address",
            "its Feed would be at /index.xml, which is the home Page's, so nobody can reach it; give the Page another address",
            'its Feed would be at /sitemap.xml, which is the sitemap, so nobody can reach it; give the Page another address',
        ], array_column($render, 'message'));
        self::assertStringNotContainsString('Verzeichnis', $this->get('/index.xml')['body']);
        self::assertSame(0, $this->leporello(['export'])[0]);
        self::assertStringNotContainsString('Verzeichnis', $this->read('public/index.xml'));
        self::assertStringContainsString('<urlset', $this->read('public/sitemap.xml'));
    }

    /** RSS 2.0's required elements, in XML that a strict parser takes. */
    public function testTheRssFeedIsWellFormedWhateverTheTextsHold(): void
    {
        $title = "Käse & <b>Brot</b> 'gut'";
        $this->publish([[$this->pageId('aktuelles/g'), 'title', null, 'G', "$title\x0B\u{FFFE}\u{FFFF}"]]);
        $rss = $this->get('/aktuelles.xml');

        $document = new \DOMDocument();
        self::assertTrue($document->loadXML($rss['body']));
        $xpath = new \DOMXPath($document);
        self::assertSame('2.0', $xpath->evaluate('string(/rss/@version)'));
        self::assertSame(['Aktuelles', 'https://backstube-moewe.test/aktuelles/', 'Neues aus der Schule'], [$xpath->evaluate('string(/rss/channel/title)'), $xpath->evaluate('string(/rss/channel/link)'), $xpath->evaluate('string(/rss/channel/description)')]);
        self::assertSame(3.0, $xpath->evaluate('count(//item[title and link and guid])'), 'As many as a page of the list has.');
        self::assertSame($title, $xpath->evaluate('string(//item[1]/title)'));
        self::assertSame('Wed, 20 Jan 2027 00:00:00 +0100', $xpath->evaluate('string(//item[1]/pubDate)'));
        self::assertSame('https://backstube-moewe.test/aktuelles.xml', $xpath->evaluate('string(//*[local-name()="link" and @rel="self"]/@href)'));
    }

    /** @return array{int, ?string} the status and the path a request is sent to */
    private function leads(string $path): array
    {
        $answer = $this->get($path);

        return [$answer['status'], isset($answer['headers']['location']) ? (string) preg_replace('~\Ahttps?://[^/]+~', '', $answer['headers']['location']) : null];
    }
}
