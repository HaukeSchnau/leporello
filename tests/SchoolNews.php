<?php

declare(strict_types=1);

namespace Leporello\Tests;

/**
 * The fixture Site with a school's lists: a Page `aktuelles` that shows its news three at a time, for all
 * or for one level of the school, and as RSS, and a calendar at `/termine.ics`. Needs FixtureSite,
 * SearchPages and RedirectChanges.
 */
trait SchoolNews
{
    private const string AKTUELLES = <<<'PHP'
        <?php /** @var \Site\AktuellesPage $page */ /** @var \Leporello\Render\Listing $pages */
        $stufe = $page->filter();
        $liste = $page->paged(array_filter($pages->of(\Site\NeuigkeitPage::class), static fn ($eintrag): bool => $stufe === null || $eintrag->stufe === $stufe)); ?>
        <h1><?= $page->title ?><?= $stufe === null ? '' : ": {$stufe->label()}" ?></h1>
        <link rel="canonical" href="<?= $page->url()->absolute() ?>">
        <?php foreach (\Site\NeuigkeitPageStufeOption::cases() as $option): ?><a class="stufe" href="<?= $page->filterUrl($option) ?>"><?= $option->label() ?></a><?php endforeach ?>
        <?php foreach ($liste->entries as $eintrag): ?><li><a href="<?= $eintrag->url() ?>"><?= $eintrag->title ?></a></li><?php endforeach ?>
        <?php for ($seite = 1; $seite <= $liste->count; $seite++): ?><a class="seite" href="<?= $liste->url($seite) ?>"><?= $seite ?></a><?php endfor ?>

        PHP;

    private const string RSS = <<<'PHP'
        <?php /** @var \Site\AktuellesPage $page */ /** @var \Leporello\Render\Listing $pages */ /** @var \Leporello\Render\Dates $dates */ ?>
        <rss version="2.0" xmlns:atom="http://www.w3.org/2005/Atom">
        <channel>
        <title><?= $page->title ?></title>
        <link><?= $page->url()->absolute() ?></link>
        <atom:link rel="self" type="application/rss+xml" href="<?= $page->feed('xml')->absolute() ?>"/>
        <description>Neues aus der Schule</description>
        <language><?= $page->lang() ?></language>
        <?php foreach ($page->paged($pages->of(\Site\NeuigkeitPage::class))->entries as $eintrag): ?>
        <item>
        <title><?= $eintrag->title ?></title>
        <link><?= $eintrag->url()->absolute() ?></link>
        <guid><?= $eintrag->url()->absolute() ?></guid>
        <pubDate><?= $dates->at($eintrag->datum)->format(DATE_RSS) ?></pubDate>
        </item>
        <?php endforeach ?>
        </channel>
        </rss>

        PHP;

    private const string ICS = <<<'PHP'
        <?php /** @var \Site\SeitePage $page */ /** @var \Leporello\Render\Listing $pages */ /** @var \Leporello\Render\Dates $dates */
        $kalender = new \Leporello\Render\Calendar($page->title, $dates);
        foreach ($pages->of(\Site\TerminPage::class) as $termin) {
            if (!$dates->dayHasPassed($termin->start)) {
                $kalender->event($termin, $termin->start, $termin->ende, ['DESCRIPTION' => $termin->untertitel, 'LOCATION' => $termin->raum]);
            }
        }
        echo $kalender;

        PHP;

    /** Seven pieces of news, the newest first: which level of the school each is for. */
    private const array NEWS = ['g' => 'oberstufe', 'f' => null, 'e' => 'oberstufe', 'd' => 'oberstufe', 'c' => 'oberstufe', 'b' => null, 'a' => null];

    /** @param string $code the folder that holds `site/` */
    private function addSchoolNews(string $code): void
    {
        $schema = (string) file_get_contents("$code/site/schema.php");
        file_put_contents("$code/site/schema.php", str_replace("    ->templates(\n", <<<'PHP'
                ->templates(
                    Template::make('neuigkeit', 'Neuigkeit')->under('aktuelles')->newestFirst('datum')->fields(
                        $titel(),
                        Date::make('datum', 'Datum')->required(),
                        Select::make('stufe', 'Stufe')->options(oberstufe: 'Oberstufe', unterstufe: 'Unterstufe'),
                    ),
                    Template::make('aktuelles', 'Aktuelles')->paged(3)->filteredBy('neuigkeit', 'stufe')->fields($titel()),

            PHP, $schema));
        foreach (['aktuelles.php' => self::AKTUELLES, 'aktuelles.xml.php' => self::RSS, 'neuigkeit.php' => "<?php /** @var \Site\NeuigkeitPage \$page */ ?>\n<h1><?= \$page->title ?></h1>\n", 'seite.ics.php' => self::ICS] as $file => $template) {
            file_put_contents("$code/site/templates/$file", $template);
        }
        $this->writePage('aktuelles', 'aktuelles', 'listed', ['title' => 'Aktuelles']);
        foreach (array_keys(self::NEWS) as $i => $name) {
            $this->writePage("aktuelles/$name", 'neuigkeit', 'listed', ['title' => strtoupper($name), 'datum' => sprintf('2027-01-%02d', 20 - $i), 'stufe' => self::NEWS[$name]]);
        }
        self::assertSame(0, $this->leporello(['adopt'])[0]);
        [$exitCode, $stdout] = $this->leporello(['build']);
        self::assertSame(0, $exitCode, $stdout);
    }

    private function pageId(string $path): string
    {
        $id = self::decode($this->read("content/$path/page.json"))['id'];
        self::assertIsString($id);

        return $id;
    }

    /** @return list<string> the titles in the list, in order */
    private static function entries(string $html): array
    {
        preg_match_all('~<li><a href="[^"]*">([^<]*)</a></li>~', $html, $found);

        return $found[1];
    }

    /** @return list<string> the URLs of the links with this class */
    private static function linked(string $html, string $class): array
    {
        preg_match_all("~<a class=\"$class\" href=\"([^\"]*)\">~", $html, $found);

        return $found[1];
    }
}
