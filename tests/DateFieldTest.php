<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/** Seam 2: a date Field on a Page, written out in the Page's language on the Site's wall clock. */
final class DateFieldTest extends TestCase
{
    use Webspace;

    private const string KURS = 'content/termine/brotbackkurs/page.json';

    private const string TEMPLATE = <<<'PHP'
        <?php /** @var \Site\TerminPage $page */ /** @var \Leporello\Render\Dates $dates */ ?>
        <time datetime="<?= $page->start->raw() ?>" data-field="<?= $page->start->field ?>"><?= $page->start ?></time>
        <p class="ende" data-field="<?= $page->ende->field ?>"><?= $page->ende ?></p>
        <p class="stand"><?= $dates->hasPassed($page->start) ? 'begonnen' : 'kommt' ?>, <?= $dates->hasPassed($page->ende) ? 'Ende begonnen' : 'Ende offen' ?>, <?= $dates->dayHasPassed($page->ende) ? 'vorbei' : 'nicht vorbei' ?></p>

        PHP;

    public function testADatePrintsInThePagesLanguageAndAnEmptyOnePrintsNothing(): void
    {
        file_put_contents($this->release() . '/site/templates/termin.php', self::TEMPLATE);
        $this->setDates('2027-03-04T09:05', '2027-03-06');

        $german = $this->get('/termine/brotbackkurs/')['body'];
        $english = $this->get('/en/termine/brotbackkurs/')['body'];

        self::assertStringContainsString('<time datetime="2027-03-04T09:05" data-field="start">4. März 2027, 09:05 Uhr</time>', $german);
        self::assertStringContainsString('<p class="ende" data-field="ende">6. März 2027</p>', $german);
        self::assertStringContainsString('<time datetime="2027-03-04T09:05" data-field="start">4 March 2027, 09:05</time>', $english);
        self::assertStringContainsString('<p class="ende" data-field="ende">6 March 2027</p>', $english);

        $this->setDates('2027-03-04T09:05', null);

        self::assertStringContainsString('<p class="ende" data-field="ende"></p>', $this->get('/termine/brotbackkurs/?fresh')['body']);
    }

    public function testADateTakesAFormatWithTheNamesOfItsPagesLanguage(): void
    {
        file_put_contents($this->release() . '/site/templates/termin.php', <<<'PHP'
            <p>1: <?= $page->start->format('d.m.Y') ?>.</p>
            <p>2: <?= $page->start->format('l, j. F Y \u\m G:i') ?>.</p>
            <p>3: <?= $page->start->format('D j M & y') ?>.</p>
            <p>4: <?= $page->ende->format('d.m.Y') ?>.</p>
            PHP);
        $this->setDates('2027-03-04T09:05', null);

        $german = $this->get('/termine/brotbackkurs/')['body'];
        $english = $this->get('/en/termine/brotbackkurs/')['body'];

        foreach (['1: 04.03.2027.', '2: Donnerstag, 4. März 2027 um 9:05.', '3: Do 4 Mär &amp; 27.', '4: .'] as $line) {
            self::assertStringContainsString("<p>$line</p>", $german);
        }
        foreach (['1: 04.03.2027.', '2: Thursday, 4. March 2027 um 9:05.', '3: Thu 4 Mar &amp; 27.'] as $line) {
            self::assertStringContainsString("<p>$line</p>", $english);
        }
    }

    /** The Site's zone is Europe/Berlin, an hour ahead of UTC in March until the 28th. */
    public function testTheDateHelpersTakeADateFieldAndAnEmptyOneNeverPasses(): void
    {
        file_put_contents($this->release() . '/site/templates/termin.php', self::TEMPLATE);
        $this->setDates('2027-03-04T09:05', '2027-03-06');
        $state = function (string $now): string {
            $this->restartServer(['LEPORELLO_TEST_NOW' => $now]);
            preg_match('~<p class="stand">(.*)</p>~', $this->get('/termine/brotbackkurs/?fresh')['body'], $state);

            return $state[1] ?? '';
        };

        self::assertSame('kommt, Ende offen, nicht vorbei', $state('2027-03-04T08:04:59Z'));
        self::assertSame('begonnen, Ende offen, nicht vorbei', $state('2027-03-04T08:05:00Z'));
        self::assertSame('begonnen, Ende begonnen, nicht vorbei', $state('2027-03-06T22:59:59Z'), 'A day begins at its midnight and lasts until the next one.');
        self::assertSame('begonnen, Ende begonnen, vorbei', $state('2027-03-06T23:00:00Z'));

        $this->setDates('2027-03-04T09:05', null);

        self::assertSame('begonnen, Ende offen, nicht vorbei', $state('2030-01-01T00:00:00Z'));
    }

    /** New Year in Berlin is 23:00 UTC on 31 December, the day after next midnight's boundary. */
    public function testReadingTheYearOrTheDayRecordsWhenItChanges(): void
    {
        $reads = [
            '$dates->year()' => ['2027-12-30T22:59:59Z', '2027', '2027-12-31T23:00:00Z', '2028'],
            '$dates->now()->format("d.m.Y")' => ['2027-12-30T22:59:59Z', '30.12.2027', '2027-12-30T23:00:00Z', '31.12.2027'],
        ];
        foreach ($reads as $read => [$before, $shown, $boundary, $after]) {
            file_put_contents($this->release() . '/site/templates/seite.php', "<p>© <?= $read ?></p>");
            $this->restartServer(['LEPORELLO_TEST_NOW' => $before]);

            self::assertStringContainsString("<p>© $shown</p>", $this->get('/kontakt/')['body'], $read);
            self::assertSame(strtotime($boundary) . "\n", $this->read('cache/.wake'), $read);

            $this->restartServer(['LEPORELLO_TEST_NOW' => $boundary]);

            self::assertStringContainsString("<p>© $after</p>", $this->get('/kontakt/')['body'], $read);
        }
    }

    private function setDates(string $start, ?string $ende): void
    {
        $page = self::decode($this->read(self::KURS));
        self::assertIsArray($page['fields']);
        $page['fields']['start'] = $start;
        $page['fields']['ende'] = $ende;
        // One Translation makes the Page exist in English.
        $page['translations'] = ['en' => ['title' => ['value' => 'Bread baking class', 'source' => '0123456789abcdef']]];
        file_put_contents("$this->site/" . self::KURS, json_encode($page, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR) . "\n");
    }
}
