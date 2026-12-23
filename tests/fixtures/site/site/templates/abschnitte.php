<?php /** @var \Site\AbschnittePage $page */ /** @var \Leporello\Render\Dates $dates */ ?>
<h1 data-field="<?= $page->title->field ?>"><?= $page->title ?></h1>
<?php foreach ($page->inhalt as $section): ?>
<?= $section ?>
<?php endforeach ?>
