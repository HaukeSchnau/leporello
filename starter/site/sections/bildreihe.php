<?php /** @var \Site\BildreiheSection $section */ ?>
<div class="bildreihe-inner">
<?php if ($section->titel->raw() !== ''): ?>
<h2 class="bildreihe-titel" data-field="<?= $section->titel->field ?>"><?= $section->titel ?></h2>
<?php endif ?>
<ul class="bildreihe-bilder">
<?php foreach ($section->bilder as $i => $bild): ?>
<li data-field="<?= $bild->bild->field ?>"><?= $bild->bild->img($section->variant === \Site\BildreiheSectionVariant::Gross && $i === 0 ? '(min-width: 44rem) 40rem, 100vw' : '(min-width: 44rem) 22rem, 100vw') ?></li>
<?php endforeach ?>
</ul>
</div>
