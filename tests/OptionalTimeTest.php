<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Seam 2: a date Field whose time may be left out, with days and times side by side, for `check`, a list and a
 * calendar on the Site, the panel's list, an Assistant and `schema:diff`.
 */
final class OptionalTimeTest extends TestCase
{
    use EditingTab;
    use FirstAdmin;
    use McpCalls;
    use SecondFactorLogin;
    use Webspace {
        startServer as private startWebspace;
    }

    private const string START = "Date::make('start', 'Beginn')->required()->default('today')";
    private const string MARKT = 'pg_01JFQ9AN1ASS00000000000001';

    private function startServer(): void
    {
        $release = $this->release();
        $schema = "$release/site/schema.php";
        file_put_contents($schema, str_replace('    ->templates(', "    ->templates(\n        Template::make('anlass', 'Anlass')->newestFirst('start')->fields(\$titel(), " . self::START . "->withTime(optional: true), Date::make('ende', 'Ende')->withTime(optional: true)),\n        Template::make('kalender', 'Kalender')->fields(\$titel()),", (string) file_get_contents($schema)));
        file_put_contents("$release/site/templates/anlass.php", <<<'PHP'
            <?php /** @var \Site\AnlassPage $page */ ?>
            <p><?= $page->start ?>, <?= $page->start->hasTime() ? 'ab ' . $page->start->format('H:i') : 'ganztägig' ?></p>
            PHP);
        file_put_contents("$release/site/templates/kalender.php", <<<'PHP'
            <?php /** @var \Site\KalenderPage $page */ /** @var \Leporello\Render\Listing $pages */ ?>
            <?php foreach ($pages->of(\Site\AnlassPage::class) as $anlass): ?><li><?= $anlass->title ?></li><?php endforeach ?>
            PHP);
        file_put_contents("$release/site/templates/kalender.ics.php", <<<'PHP'
            <?php /** @var \Site\KalenderPage $page */ /** @var \Leporello\Render\Listing $pages */ /** @var \Leporello\Render\Dates $dates */
            $kalender = new \Leporello\Render\Calendar($page->title, $dates);
            foreach ($pages->of(\Site\AnlassPage::class) as $anlass) {
                $kalender->event($anlass, $anlass->start, $anlass->ende);
            }
            echo $kalender;
            PHP);
        [$exitCode, $stdout] = $this->leporello(['build']);
        self::assertSame(0, $exitCode, $stdout);
        $this->page('kalender', 'pg_01JFQ9KA1ENDER000000000000', 'kalender', ['title' => 'Kalender']);
        $this->startWebspace();
    }

    public function testDaysAndTimesStandTogetherInEveryListAndADayFollowsItsTimes(): void
    {
        $this->anlass('markt', 1, '2027-05-08');
        $this->anlass('konzert', 2, '2027-05-08T19:30');
        $this->anlass('vorher', 3, '2027-05-07T23:00');
        $this->anlass('kurs', 4, '2027-05-08T09:00');
        $this->anlass('nachher', 5, '2027-05-09');
        $order = ['nachher', 'konzert', 'kurs', 'markt', 'vorher'];

        self::assertSame([], $this->check());
        preg_match_all('~<li>([^<]*)</li>~', $this->get('/kalender/')['body'], $listed);
        self::assertSame($order, $listed[1]);
        $this->connectAssistant('anna@backstube-moewe.test', 'Sauerteig seit 1987');
        $pages = self::decode($this->request('GET', '/panel/api/pages', ['Cookie' => $this->owner['cookie']])['body'])['pages'];
        self::assertIsArray($pages);
        self::assertSame(array_map(static fn (string $slug): string => "kalender/$slug", $order), array_values(array_filter(array_column($pages, 'path'), static fn (mixed $path): bool => is_string($path) && str_starts_with($path, 'kalender/'))));

        self::assertStringContainsString('<p>8. Mai 2027, ganztägig</p>', $this->get('/kalender/markt/')['body']);
        self::assertStringContainsString('<p>8. Mai 2027, 19:30 Uhr, ab 19:30</p>', $this->get('/kalender/konzert/')['body']);
    }

    public function testACalendarHasAWholeDayWhereThereIsNoTime(): void
    {
        $this->anlass('markt', 1, '2027-05-08', '2027-05-09T18:00');
        $this->anlass('konzert', 2, '2027-05-10T19:30', '2027-05-11');
        $calendar = $this->get('/kalender.ics')['body'];

        self::assertStringContainsString("\r\nDTSTART;VALUE=DATE:20270508\r\nDTEND;VALUE=DATE:20270510\r\n", $calendar, 'One that starts without a time lasts whole days.');
        self::assertStringContainsString("\r\nDTSTART:20270510T173000Z\r\nDTEND:20270511T220000Z\r\n", $calendar, 'One that ends without a time lasts through that day.');
    }

    public function testCheckTakesADayWithAndWithoutATimeAndNothingElse(): void
    {
        foreach (['2027-05-08T9:00', '2027-05-08T24:00', '2027-05-08T', '2027-02-30', '2027-02-30T10:00'] as $wrong) {
            $this->anlass('markt', 1, $wrong);
            self::assertSame(["must be a date as YYYY-MM-DD or YYYY-MM-DDTHH:MM, got \"$wrong\""], $this->check());
        }
        $this->anlass('markt', 1, '2027-05-08');

        self::assertSame(0, $this->leporello(['check'], self::REAL_PHPSTAN)[0], 'PHPStan knows hasTime() on the typed class.');
    }

    public function testAnAssistantSetsADayWithOrWithoutATimeAndANewPageStartsWithTheDay(): void
    {
        $this->anlass('markt', 1, '2027-05-08T10:00');
        $this->connectAssistant('anna@backstube-moewe.test', 'Sauerteig seit 1987');

        $fields = $this->tool('get_page', ['page' => self::MARKT])['fields'];
        self::assertIsArray($fields);
        self::assertSame('date as YYYY-MM-DD, or with a time as YYYY-MM-DDTHH:MM, required', array_column($fields, 'rules', 'path')['start'] ?? null);
        $schema = (string) json_encode($this->tool('get_schema', ['template' => 'anlass']), JSON_UNESCAPED_SLASHES);
        self::assertStringContainsString((string) json_encode('^\d{4}-\d{2}-\d{2}(T([01]\d|2[0-3]):[0-5]\d)?$'), $schema);

        $changes = $this->tool('propose_change', ['note' => 'Markt', 'changes' => [
            ['op' => 'set', 'page' => self::MARKT, 'field' => 'start', 'value' => '2027-05-08'],
            ['op' => 'set', 'page' => self::MARKT, 'field' => 'ende', 'value' => '2027-05-08T18:00'],
            ['op' => 'create_page', 'template' => 'anlass', 'path' => 'kalender/neu', 'fields' => ['title' => 'Neu']],
        ]])['changes'];
        self::assertIsArray($changes);
        self::assertSame(['2027-05-08', '2027-05-08T18:00'], array_slice(array_column($changes, 'after'), 0, 2));
        self::assertMatchesRegularExpression('/"start":"\d{4}-\d\d-\d\d"/', (string) json_encode($changes));
    }

    public function testMakingTheTimeOptionalTouchesNoContent(): void
    {
        $this->anlass('markt', 1, '2027-05-08T10:00');
        $schema = $this->release() . '/site/schema.php';
        $optional = (string) file_get_contents($schema);
        file_put_contents($schema, str_replace(self::START . '->withTime(optional: true)', self::START . '->withTime()', $optional));
        self::assertSame(0, $this->leporello(['build'])[0]);
        file_put_contents($schema, $optional);

        $diff = self::decode($this->leporello(['schema:diff'])[1]);
        self::assertSame(['orphaned' => [], 'missing' => [], 'stale' => [], 'orphanedTranslations' => []], array_intersect_key($diff, array_flip(['orphaned', 'missing', 'stale', 'orphanedTranslations'])));
        self::assertSame([], $this->check());
    }

    private function anlass(string $slug, int $number, string $start, ?string $end = null): void
    {
        $this->page("kalender/$slug", "pg_01JFQ9AN1ASS0000000000000$number", 'anlass', ['title' => $slug, 'start' => $start, 'ende' => $end]);
    }

    /** @param array<string, mixed> $fields */
    private function page(string $path, string $id, string $template, array $fields): void
    {
        @mkdir("$this->site/content/$path", 0777, true);
        file_put_contents("$this->site/content/$path/page.json", json_encode(['format' => 2, 'id' => $id, 'template' => $template, 'status' => 'listed', 'fields' => $fields], JSON_THROW_ON_ERROR));
    }

    /** @return list<mixed> what `check` says of the Content */
    private function check(): array
    {
        $content = self::decode($this->leporello(['check'])[1])['content'];
        self::assertIsArray($content);

        return array_column($content, 'message');
    }
}
