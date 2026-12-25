<?php /** @var \Site\TerminePage $page */ ?>
<?php Site\Parts\seitenkopf($page->lang(), $page->title) ?>
<?php foreach ($page->inhalt as $section): ?>
<?= $section ?>
<?php endforeach ?>
<p class="abo"><a href="<?= strtr((string) $page->feed('ics')->absolute(), ['https:' => 'webcal:']) ?>"><?= $page->lang() === 'de' ? 'Termine als Kalender abonnieren' : 'Subscribe to the events in your calendar' ?></a></p>
