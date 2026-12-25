<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/** Seam 1: `leporello check` runs PHPStan on the fixture Site's templates against the typed template classes. */
final class TemplateTypesTest extends TestCase
{
    use FixtureSite;

    /** The schema-shapes prototype's three planted mistakes, written against the fixture's Schema. */
    private const string TYPOS = <<<'PHP'
        <?php /** @var \Site\TerminPage $page */ ?>
        <time><?= $page->strat->format('d.m.Y') ?></time>
        <p><?= $page->kategorie->label() ?></p>
        <?php /** @var \Site\AbschnittePage $other */ ?>
        <?php foreach ($other->inhalt as $section): ?>
          <?php if ($section instanceof \Site\TextSection && $section->tone === \Site\Tone::Dunkel): ?>dark<?php endif ?>
        <?php endforeach ?>
        <p><?= $page->start->formt('d.m.Y') ?></p>
        <p><?= $page->parent()->title() ?></p>
        <p><?= $page->anmeldung->target()?->size() ?></p>
        <?= $page->bild->img(loading: 'spaet') ?>
        <?php foreach ($page->children() as $child): ?><?= $child->start ?><?php endforeach ?>

        PHP;

    /** A custom Field type's value: its class types the properties its shape declares. */
    private const string CUSTOM_TYPO = <<<'PHP'
        <?php /** @var \Site\AngebotPage $page */ ?>
        <p><?= $page->gilt->bsi ?></p>
        <p><?= strlen($page->gilt->von) ?></p>

        PHP;

    private const string CUSTOM_CORRECT = <<<'PHP'
        <?php /** @var \Site\AngebotPage $page */ /** @var \Leporello\Render\Dates $dates */ ?>
        <?php if ($page->gilt->bis !== null && !$dates->hasPassed("{$page->gilt->bis}T24:00")): ?>
          <p data-field="<?= $page->gilt->field ?>"><?= $page->gilt ?></p>
        <?php endif ?>

        PHP;

    /** The same reads, written correctly, each in the template of the Page it reads. */
    private const string CORRECT = <<<'PHP'
        <?php /** @var \Site\TerminPage $page */ /** @var \Leporello\Render\Dates $dates */ ?>
        <h1 data-field="<?= $page->title->field ?>"><?= $page->title ?></h1>
        <p><?= $page->kategorie?->label() ?><?= $page->ausgebucht ? ' · Ausgebucht' : '' ?></p>
        <?php if (!$dates->dayHasPassed($page->start)): ?>
          <time datetime="<?= $page->start->raw() ?>"><?= $page->start->format('d.m.Y') ?></time>
        <?php endif ?>
        <a href="<?= $page->anmeldung ?>"><?= $page->anmeldung->target()?->title() ?> <?= $page->anmeldung->file()?->size() ?></a>
        <?= $page->bild->img('50vw', class: 'gross', fetchpriority: 'high') ?>
        <?php foreach ($page->children() as $child): ?><?= $child instanceof \Site\TerminPage ? $child->start : $child->title() ?><?php endforeach ?>
        <?php foreach ($page->teaser->headings() as $heading): ?><a href="#<?= $heading->id ?>"><?= $heading->text ?></a><?php endforeach ?>

        PHP;

    private const string CORRECT_SECTIONS = <<<'PHP'
        <?php /** @var \Site\AbschnittePage $page */ ?>
        <?php foreach ($page->inhalt as $section): ?>
          <?php if ($section instanceof \Site\HeroSection && $section->tone === \Site\Tone::Dunkel): ?>
            <h2 class="v-<?= $section->variant->value ?>"><?= $section->titel ?></h2>
          <?php elseif ($section instanceof \Site\OeffnungszeitenSection): ?>
            <?php foreach ($section->zeiten as $zeit): ?><?= $zeit->tage ?>: <?= $zeit->zeit ?><?php endforeach ?>
          <?php endif ?>
        <?php endforeach ?>

        PHP;

    public function testCheckReportsEachPlantedTemplateMistakeWithFileAndLine(): void
    {
        file_put_contents("$this->site/site/templates/termin.php", self::TYPOS);
        file_put_contents("$this->site/site/templates/angebot.php", self::CUSTOM_TYPO);

        [$exitCode, $stdout, $stderr] = $this->leporello(['check'], self::REAL_PHPSTAN);

        self::assertSame('', $stderr);
        self::assertSame(1, $exitCode);
        $output = self::decode($stdout);
        self::assertSame([], $output['schema']);
        $found = [];
        foreach (self::array($output['phpstan']) as $problem) {
            $problem = self::array($problem);
            self::assertSame(['path', 'line', 'message'], array_keys($problem));
            self::assertIsInt($problem['line']);
            $found[] = self::string($problem['path']) . ":{$problem['line']}: " . self::string($problem['message']);
        }
        self::assertContains('site/templates/termin.php:2: Access to an undefined property Site\TerminPage::$strat.', $found);
        self::assertContains('site/templates/termin.php:3: Cannot call method label() on Site\TerminPageKategorieOption|null.', $found);
        self::assertContains('site/templates/termin.php:8: Call to an undefined method Leporello\Render\Date::formt().', $found);
        self::assertContains('site/templates/termin.php:9: Cannot call method title() on Leporello\Render\PageView|null.', $found);
        self::assertContains('site/templates/termin.php:10: Call to an undefined method Leporello\Render\File|Leporello\Render\PageView::size().', $found);
        self::assertContains("site/templates/termin.php:11: Parameter \$loading of method Leporello\Render\Image::img() expects 'eager'|'lazy'|null, 'spaet' given.", $found);
        self::assertContains('site/templates/termin.php:12: Access to an undefined property Leporello\Render\PageView::$start.', $found);
        self::assertContains('site/templates/angebot.php:2: Access to an undefined property Site\\ZeitraumValue::$bsi.', $found);
        self::assertContains('site/templates/angebot.php:3: Parameter #1 $string of function strlen expects string, string|null given.', $found);
        self::assertContains('site/templates/termin.php:6: Strict comparison using === between Site\Tone::Hell and Site\Tone::Dunkel will always evaluate to false.', $found);
    }

    public function testTheSameReadsWrittenCorrectlyPass(): void
    {
        file_put_contents("$this->site/site/templates/termin.php", self::CORRECT);
        file_put_contents("$this->site/site/templates/abschnitte.php", self::CORRECT_SECTIONS);
        file_put_contents("$this->site/site/templates/angebot.php", self::CUSTOM_CORRECT);

        [$exitCode, $stdout] = $this->leporello(['check'], self::REAL_PHPSTAN);

        self::assertSame([], self::decode($stdout)['phpstan'], $stdout);
        self::assertSame(0, $exitCode);
    }

    /** @return array<mixed> */
    private static function array(mixed $value): array
    {
        self::assertIsArray($value);

        return $value;
    }

    private static function string(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }
}
