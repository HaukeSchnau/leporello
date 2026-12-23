<?php /** @var \Site\AktuellesSection $section */ /** @var \Leporello\Render\Listing $pages */ /** @var \Leporello\Render\Dates $dates */ ?>
<?php
$neuigkeiten = array_filter($pages->of(\Site\NeuigkeitPage::class), static fn ($neuigkeit): bool => !$dates->dayHasPassed($neuigkeit->bis));
usort($neuigkeiten, static fn ($a, $b): int => $b->datum->raw() <=> $a->datum->raw());
$neuigkeiten = $section->anzahl > 0 ? array_slice($neuigkeiten, 0, (int) $section->anzahl) : $neuigkeiten;
?>
<div class="aktuelles-inner">
<?php if ($section->titel->raw() !== ''): ?>
<h2 class="aktuelles-titel" data-field="<?= $section->titel->field ?>"><?= $section->titel ?></h2>
<?php endif ?>
<?php if ($neuigkeiten === []): ?>
<p class="aktuelles-leer" data-field="<?= $section->leer->field ?>"><?= $section->leer ?></p>
<?php else: ?>
<ul class="aktuelles-liste">
<?php foreach ($neuigkeiten as $neuigkeit): ?>
<li class="aktuelles-eintrag">
<p class="aktuelles-wann"><time datetime="<?= $neuigkeit->datum->raw() ?>"><?= $neuigkeit->datum ?></time></p>
<h3><a href="<?= $neuigkeit->url() ?>"><?= $neuigkeit->title ?></a></h3>
<?php if ($neuigkeit->kurztext->raw() !== ''): ?>
<p><?= $neuigkeit->kurztext ?></p>
<?php endif ?>
</li>
<?php endforeach ?>
</ul>
<?php endif ?>
</div>
