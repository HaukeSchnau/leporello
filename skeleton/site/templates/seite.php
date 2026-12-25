<?php /** @var \Site\SeitePage $page */ ?>
<h1 class="titel" data-field="<?= $page->title->field ?>"><?= $page->title ?></h1>
<?php foreach ($page->inhalt as $section): ?>
<?= $section ?>
<?php endforeach ?>
