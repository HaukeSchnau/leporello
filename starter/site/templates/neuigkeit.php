<?php /** @var \Site\NeuigkeitPage $page */ ?>
<?php Site\Parts\seitenkopf($page->lang(), $page->title, von: $page->datum, kurztext: $page->kurztext) ?>
<?php foreach ($page->inhalt as $section): ?>
<?= $section ?>
<?php endforeach ?>
