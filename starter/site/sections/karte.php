<?php /** @var \Site\KarteSection $section */ ?>
<div class="karte-inner">
<?php if ($section->titel->raw() !== ''): ?>
<h2 class="karte-titel" data-field="<?= $section->titel->field ?>"><?= $section->titel ?></h2>
<?php endif ?>
<ul class="karte-sorten">
<?php foreach ($section->sorten as $sorte): ?>
<li class="karte-sorte">
<span class="karte-name" data-field="<?= $sorte->name->field ?>"><?= $sorte->name ?></span>
<?php if ($sorte->preis !== null): ?>
<span class="karte-preis"><?= $section->lang() === 'de' ? number_format($sorte->preis, 2, ',', '.') . ' €' : '€' . number_format($sorte->preis, 2) ?></span>
<?php endif ?>
<?php if ($sorte->info->raw() !== ''): ?>
<span class="karte-info" data-field="<?= $sorte->info->field ?>"><?= $sorte->info ?></span>
<?php endif ?>
</li>
<?php endforeach ?>
</ul>
</div>
