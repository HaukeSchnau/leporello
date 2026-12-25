<?php /** @var \Site\SeitePage $page */ ?>
<?php Site\Parts\seitenkopf($page->lang(), $page->title) ?>
<?php foreach ($page->inhalt as $section): ?>
<?= $section ?>
<?php endforeach ?>
