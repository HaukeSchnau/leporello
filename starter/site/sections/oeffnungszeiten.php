<?php /** @var \Site\OeffnungszeitenSection $section */ /** @var \Leporello\Render\Dates $dates */ ?>
<?php $sonderzeiten = array_filter($section->sonderzeiten, static fn ($sonder): bool => $sonder->zeitraum->bis !== null && !$dates->hasPassed("{$sonder->zeitraum->bis}T24:00")) ?>
<?php $geschlossen = $section->lang() === 'de' ? 'geschlossen' : 'closed' ?>
<div class="oeffnungszeiten-inner">
<?php if ($section->titel->raw() !== ''): ?>
<h2 class="oeffnungszeiten-titel" data-field="<?= $section->titel->field ?>"><?= $section->titel ?></h2>
<?php endif ?>
<dl class="oeffnungszeiten-zeiten">
<?php foreach ($section->zeiten as $zeile): ?>
<div class="oeffnungszeiten-zeile">
<dt data-field="<?= $zeile->tage->field ?>"><?= $zeile->tage ?></dt>
<dd data-field="<?= $zeile->zeit->field ?>"><?= $zeile->zeit->raw() === '' ? $geschlossen : $zeile->zeit ?></dd>
</div>
<?php endforeach ?>
</dl>
<?php if ($section->hinweis->raw() !== ''): ?>
<p class="oeffnungszeiten-hinweis" data-field="<?= $section->hinweis->field ?>"><?= $section->hinweis ?></p>
<?php endif ?>
<?php if ($sonderzeiten !== []): ?>
<ul class="oeffnungszeiten-sonder">
<?php foreach ($sonderzeiten as $sonder): ?>
<li>
<strong data-field="<?= $sonder->anlass->field ?>"><?= $sonder->anlass ?></strong>
<span data-field="<?= $sonder->zeitraum->field ?>"><?= $sonder->zeitraum ?></span>
<span data-field="<?= $sonder->zeit->field ?>"><?= $sonder->zeit->raw() === '' ? $geschlossen : $sonder->zeit ?></span>
</li>
<?php endforeach ?>
</ul>
<?php endif ?>
</div>
