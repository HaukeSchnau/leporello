<?php /** @var \Site\AktuellesSection $section */ /** @var \Leporello\Render\PageView $page */ /** @var \Leporello\Render\Listing $pages */ /** @var \Leporello\Render\Dates $dates */ ?>
<?php
$neuigkeiten = array_filter($pages->of(\Site\NeuigkeitPage::class), static fn ($neuigkeit): bool => !$dates->dayHasPassed($neuigkeit->bis));
$neuigkeiten = $section->anzahl > 0 ? array_slice($neuigkeiten, 0, (int) $section->anzahl) : $neuigkeiten;
$liste = $page->paged($neuigkeiten);
?>
<div class="aktuelles-inner">
<?php if (!$section->titel->isEmpty()): ?>
<h2 class="aktuelles-titel" data-field="<?= $section->titel->field ?>"><?= $section->titel ?></h2>
<?php endif ?>
<?php if ($liste->entries === []): ?>
<p class="aktuelles-leer" data-field="<?= $section->leer->field ?>"><?= $section->leer ?></p>
<?php else: ?>
<ul class="aktuelles-liste">
<?php foreach ($liste->entries as $neuigkeit): ?>
<li class="aktuelles-eintrag">
<p class="aktuelles-wann"><time datetime="<?= $neuigkeit->datum->raw() ?>"><?= $neuigkeit->datum ?></time></p>
<h3><a href="<?= $neuigkeit->url() ?>"><?= $neuigkeit->title ?></a></h3>
<?php if (!$neuigkeit->kurztext->isEmpty()): ?>
<p><?= $neuigkeit->kurztext ?></p>
<?php endif ?>
</li>
<?php endforeach ?>
</ul>
<?php endif ?>
<?php if ($liste->count > 1): ?>
<nav class="aktuelles-seiten" aria-label="<?= $section->lang() === 'de' ? 'Weitere Neuigkeiten' : 'More news' ?>">
<?php for ($seite = 1; $seite <= $liste->count; $seite++): ?>
<a href="<?= $liste->url($seite) ?>"<?= $seite === $liste->number ? ' aria-current="page"' : '' ?>><?= $seite ?></a>
<?php endfor ?>
</nav>
<?php endif ?>
</div>
