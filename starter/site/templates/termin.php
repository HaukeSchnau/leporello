<?php /** @var \Site\TerminPage $page */ ?>
<header class="seitenkopf">
<div class="seitenkopf-inner">
<?php if ($page->kategorie !== null): ?>
<p class="seitenkopf-marke"><?= $page->kategorie->label() ?><?= $page->ausgebucht ? ' · ausgebucht' : '' ?></p>
<?php elseif ($page->ausgebucht): ?>
<p class="seitenkopf-marke">ausgebucht</p>
<?php endif ?>
<h1 data-field="<?= $page->title->field ?>"><?= $page->title ?></h1>
</div>
</header>
<?php foreach ($page->inhalt as $section): ?>
<?= $section ?>
<?php endforeach ?>
