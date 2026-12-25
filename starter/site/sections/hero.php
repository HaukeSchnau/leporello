<?php /** @var \Site\HeroSection $section */ ?>
<div class="hero-inner">
<div class="hero-text">
<h1 class="hero-titel" data-field="<?= $section->titel->field ?>"><?= $section->titel ?></h1>
<?php if (!$section->text->isEmpty()): ?>
<p class="hero-untertitel" data-field="<?= $section->text->field ?>"><?= $section->text ?></p>
<?php endif ?>
<?php if (!$section->knopf->isEmpty() && !$section->ziel->isEmpty()): ?>
<a class="hero-knopf" href="<?= $section->ziel ?>" data-field="<?= $section->knopf->field ?>"><?= $section->knopf ?></a>
<?php endif ?>
</div>
<?php if ($section->variant !== \Site\HeroSectionVariant::Schlicht && !$section->bild->isEmpty()): ?>
<figure class="hero-bild" data-field="<?= $section->bild->field ?>"><?= $section->bild->img($section->variant === \Site\HeroSectionVariant::Gross ? '100vw' : '(min-width: 68rem) 34rem, (min-width: 44rem) 50vw, 100vw', fetchpriority: 'high') ?></figure>
<?php endif ?>
</div>
