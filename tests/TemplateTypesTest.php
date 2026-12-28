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

    public function testThePagesInBothDirectionsHaveTheirTemplatesFields(): void
    {
        $schema = $this->read('site/schema.php');
        $field = "\\Leporello\\Schema\\Pages::make('kurse', 'Kurse')->of('termin')";
        file_put_contents("$this->site/site/schema.php", str_replace("Template::make('seite', 'Seite')->fields(", "Template::make('seite', 'Seite')->fields($field,", $schema));
        file_put_contents("$this->site/site/templates/seite.php", <<<'PHP'
            <?php /** @var \Site\SeitePage $page */ ?>
            <?php foreach ($page->kurse as $kurs): ?><?= $kurs->start->format('Y') ?><?php endforeach ?>
            PHP);
        file_put_contents("$this->site/site/templates/termin.php", <<<'PHP'
            <?php /** @var \Site\TerminPage $page */ /** @var \Leporello\Render\Listing $pages */ ?>
            <?php foreach ($pages->naming(\Site\SeitePage::class, $page, 'kurse') as $ort): ?><?= $ort->title ?><?php endforeach ?>
            PHP);

        [$exitCode, $stdout] = $this->leporello(['check'], self::REAL_PHPSTAN);
        self::assertSame(0, $exitCode, $stdout);
        foreach (['seite', 'termin'] as $name) {
            $file = "site/templates/$name.php";
            file_put_contents("$this->site/$file", str_replace(['->start', '->title'], '->typo', $this->read($file)));
        }
        [, $stdout] = $this->leporello(['check'], self::REAL_PHPSTAN);
        $problems = self::decode($stdout)['phpstan'];
        self::assertIsArray($problems);
        $messages = array_column($problems, 'message');
        self::assertContains('Access to an undefined property Site\TerminPage::$typo.', $messages);
        self::assertContains('Access to an undefined property Site\SeitePage::$typo.', $messages);
    }

    public function testAPartReadsAFieldOfEveryTemplateThatHasItWithoutNamingThem(): void
    {
        mkdir("$this->site/site/parts");
        file_put_contents("$this->site/site/parts/kopf.php", <<<'PHP'
            <?php

            namespace Site\Parts;

            use Leporello\Render\PageView;
            use Site\HasInhalt;
            use Site\HasStart;
            use Site\HasTitle;

            function kopf(PageView $page): void
            {
                echo $page instanceof HasStart ? $page->start->format('Y') : '';
                foreach ($page instanceof HasInhalt ? $page->inhalt : [] as $section) {
                    echo $section->id;
                }
            }

            function zeile(HasTitle&HasStart $page): void
            {
                echo $page->title, $page->start->format('Y'), $page->url();
            }

            PHP);
        file_put_contents("$this->site/site/templates/termin.php", "<?php /** @var \\Site\\TerminPage \$page */ ?>\n<?php Site\\Parts\\kopf(\$page) ?>\n<p><?php Site\\Parts\\zeile(\$page) ?></p>\n");

        [$exitCode, $stdout] = $this->leporello(['check'], self::REAL_PHPSTAN);

        self::assertSame(0, $exitCode, $stdout);
        [$exitCode, $stdout] = $this->leporello(['export']);
        self::assertSame(0, $exitCode, $stdout);
        self::assertMatchesRegularExpression('~\d{4}\s*<p>Brotbackkurs\d{4}/termine/brotbackkurs/</p>~', $this->read('public/termine/brotbackkurs/index.html'));

        file_put_contents("$this->site/site/parts/kopf.php", str_replace('$page->start->format(\'Y\'), $page->url()', '$page->ende', $this->read('site/parts/kopf.php')));
        file_put_contents("$this->site/site/templates/seite.php", "<?php /** @var \\Site\\SeitePage \$page */ ?>\n<?php Site\\Parts\\zeile(\$page) ?>\n");
        [, $stdout] = $this->leporello(['check'], self::REAL_PHPSTAN);
        $phpstan = self::decode($stdout)['phpstan'];
        self::assertIsArray($phpstan);
        self::assertSame(['site/parts/kopf.php', 'site/templates/seite.php'], array_keys(array_count_values(array_filter(array_column($phpstan, 'path'), is_string(...)))), 'A Field it doesn\'t ask for, and a Page without a start.');
    }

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

    public function testFieldsWhoseInterfaceWouldHaveATakenNameLeaveTheClassesLoadable(): void
    {
        $schema = "$this->site/site/schema.php";
        $before = (string) file_get_contents($schema);
        $after = str_replace("Template::make('termin', 'Termin')->fields(\n            \$titel(),", "Template::make('termin', 'Termin')->fields(\n            \$titel(), Text::make('tiTle', 'Zweiter Titel'), Text::make('contactPage', 'Kontakt'),", $before);
        $after = str_replace("    ->templates(\n", "    ->templates(\n        Template::make('has-contact', 'Mit Kontakt')->fields(\$titel()),\n", $after);
        file_put_contents("$this->site/site/templates/has-contact.php", '<h1><?= $page->title ?></h1>');
        self::assertNotSame($before, $after);
        file_put_contents($schema, $after);

        [$exitCode, $stdout, $stderr] = $this->leporello(['check']);

        self::assertSame([0, ''], [$exitCode, $stderr], $stdout);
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
