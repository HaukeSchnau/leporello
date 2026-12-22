<?php /** @var \Site\TerminPage $page */ ?>
<header class="seitenkopf">
<div class="seitenkopf-inner">
<?php if ($page->kategorie !== null): ?>
<p class="seitenkopf-marke"><?= $page->kategorie->label() ?><?= $page->ausgebucht ? ' · ausgebucht' : '' ?></p>
<?php elseif ($page->ausgebucht): ?>
<p class="seitenkopf-marke">ausgebucht</p>
<?php endif ?>
<h1 data-field="<?= $page->title->field ?>"><?= $page->title ?></h1>
<p class="seitenkopf-wann"><time datetime="<?= $page->start->raw() ?>" data-field="<?= $page->start->field ?>"><?= $page->start ?></time><?php if ($page->ende->raw() !== ''): ?> bis <time datetime="<?= $page->ende->raw() ?>" data-field="<?= $page->ende->field ?>"><?= $page->ende ?></time><?php endif ?></p>
<?php if ($page->kurztext->raw() !== ''): ?>
<p data-field="<?= $page->kurztext->field ?>"><?= $page->kurztext ?></p>
<?php endif ?>
</div>
</header>
<?php foreach ($page->inhalt as $section): ?>
<?= $section ?>
<?php endforeach ?>
