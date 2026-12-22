<?php /** @var \Site\AktuellesSection $section */ /** @var \Leporello\Render\Dates $dates */ ?>
<?php $eintraege = array_filter($section->eintraege, static fn ($eintrag): bool => $eintrag->zeitraum->bis !== null && !$dates->hasPassed("{$eintrag->zeitraum->bis}T24:00")) ?>
<div class="aktuelles-inner">
<?php if ($section->titel->raw() !== ''): ?>
<h2 class="aktuelles-titel" data-field="<?= $section->titel->field ?>"><?= $section->titel ?></h2>
<?php endif ?>
<?php if ($eintraege === []): ?>
<p class="aktuelles-leer" data-field="<?= $section->leer->field ?>"><?= $section->leer ?></p>
<?php else: ?>
<ul class="aktuelles-liste">
<?php foreach ($eintraege as $eintrag): ?>
<li class="aktuelles-eintrag">
<p class="aktuelles-wann" data-field="<?= $eintrag->zeitraum->field ?>"><?= $eintrag->zeitraum ?></p>
<h3 data-field="<?= $eintrag->titel->field ?>"><?= $eintrag->titel ?></h3>
<?php if ($eintrag->text->raw() !== ''): ?>
<p data-field="<?= $eintrag->text->field ?>"><?= $eintrag->text ?></p>
<?php endif ?>
<?php if ($eintrag->ziel->raw() !== ''): ?>
<a class="aktuelles-mehr" href="<?= $eintrag->ziel ?>" data-field="<?= $eintrag->ziel->field ?>"><?= $section->lang() === 'de' ? 'Mehr dazu' : 'Read more' ?></a>
<?php endif ?>
</li>
<?php endforeach ?>
</ul>
<?php endif ?>
</div>
