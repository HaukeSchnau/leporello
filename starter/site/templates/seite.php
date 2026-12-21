<?php /** @var \Site\SeitePage $page */ ?>
<header class="seitenkopf">
<div class="seitenkopf-inner">
<h1 data-field="<?= $page->title->field ?>"><?= $page->title ?></h1>
</div>
</header>
<?php foreach ($page->inhalt as $section): ?>
<?= $section ?>
<?php endforeach ?>
