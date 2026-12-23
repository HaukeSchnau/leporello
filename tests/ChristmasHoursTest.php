<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * The proof of phase 6 on Apache, with a faked clock: the starter's client schedules Christmas opening
 * hours in the panel, and visitors see them from the second they start until the second they end.
 */
#[Group('apache')]
final class ChristmasHoursTest extends TestCase
{
    use SecondFactorLogin;
    use FirstAdmin;
    use WakeUpHarness;
    use ApacheWebspace {
        startServer as private startApache;
        tearDown as private tearDownApache;
    }

    private const string EMAIL = 'anna@backstube-moewe.test';
    private const string PASSWORD = 'Sauerteig seit 1987';
    private const string STARTSEITE = 'pg_01MAC74CGMC8CQ4X2HYD3WR07T';
    private const string NOTE = 'Vorbestellungen nehmen wir bis 18 Uhr am Vortag an.';
    private const string CHRISTMAS_NOTE = 'Vom 20. Dezember bis Neujahr: 8–12 Uhr.';

    protected static function siteFixture(): string
    {
        return dirname(__DIR__) . '/starter';
    }

    public function testChristmasHoursSwitchOnAtTheirStartAndRevertAtTheirEnd(): void
    {
        $this->createFirstAdmin(self::EMAIL, self::PASSWORD);
        $anna = $this->logIn(self::EMAIL, self::PASSWORD);
        $file = 'content/home/page.json';
        $before = $this->read($file);
        [$section, $hours] = self::hours($before);
        $christmas = $hours;
        foreach ($christmas as $i => $row) {
            $christmas[$i]['fields']['zeit'] = '8–12 Uhr';
        }
        $url = '/panel/api/pages/' . self::STARTSEITE . '/change-set';

        $saved = $this->request('PUT', $url, $anna, (string) json_encode(['rev' => 0, 'changes' => [
            ['field' => "inhalt/$section/zeiten", 'before' => $hours, 'after' => $christmas],
            ['field' => "inhalt/$section/hinweis", 'before' => self::NOTE, 'after' => self::CHRISTMAS_NOTE],
        ]]));
        self::assertSame(200, $saved['status'], $saved['body']);
        // Midnight on the client's clock in Berlin is 23:00 UTC, where Apache runs.
        $scheduled = $this->request('POST', "$url/schedule", $anna, (string) json_encode(['changeSet' => self::changeSetId($saved), 'rev' => 1, 'start' => '2027-12-20T00:00', 'end' => '2028-01-02T00:00']));
        self::assertSame(200, $scheduled['status'], $scheduled['body']);
        self::assertSame(['RewriteCond %{TIME} <20271219230000'], $this->wakeUpConditions());

        foreach ([
            '2027-12-19T22:59:59Z' => false,
            '2027-12-19T23:00:00Z' => true,
            '2027-12-24T12:00:00Z' => true,
            '2028-01-01T22:59:59Z' => true,
            '2028-01-01T23:00:00Z' => false,
        ] as $at => $festive) {
            $this->clockAt($at);
            $visit = $this->get('/');
            self::assertSame(200, $visit['status'], $at);
            self::assertSame($festive ? 3 : 0, substr_count($visit['body'], '8–12 Uhr') - substr_count($visit['body'], self::CHRISTMAS_NOTE), $at);
            self::assertSame([$festive, !$festive], [str_contains($visit['body'], self::CHRISTMAS_NOTE), str_contains($visit['body'], self::NOTE)], $at);
        }
        self::assertSame($before, $this->read($file), 'The end puts back every byte.');
        self::assertSame([], glob("$this->site/content/.changes/pending/*.json"));
    }

    private function startServer(): void
    {
        $this->serverEnvironment = $this->fakeClock('UTC');
        $this->startApache();
    }

    protected function tearDown(): void
    {
        $this->tearDownApache();
        $this->removeClock();
    }

    /** @return array{string, list<array{id: string, fields: array<string, mixed>}>} the home Page's opening hours: their Section and its rows */
    private static function hours(string $json): array
    {
        /** @var array{fields: array{inhalt: list<array{id: string, type: string, fields: array{zeiten: list<array{id: string, fields: array<string, mixed>}>}}>}} $page */
        $page = self::decode($json);
        foreach ($page['fields']['inhalt'] as $section) {
            if ($section['type'] === 'oeffnungszeiten') {
                return [$section['id'], $section['fields']['zeiten']];
            }
        }
        self::fail('The starter shows no opening hours.');
    }
}
