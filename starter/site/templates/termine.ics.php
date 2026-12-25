<?php /** @var \Site\TerminePage $page */ /** @var \Leporello\Render\Listing $pages */ /** @var \Leporello\Render\Dates $dates */
$kalender = new \Leporello\Render\Calendar($page->title, $dates);
foreach ($pages->of(\Site\TerminPage::class) as $termin) {
    $kalender->event($termin, $termin->start, $termin->ende, ['DESCRIPTION' => $termin->kurztext]);
}
echo $kalender;
