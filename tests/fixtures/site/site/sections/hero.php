<?php /** @var \Site\HeroSection $section */ ?>
<h2 data-field="<?= $section->titel->field ?>"><?= $section->titel ?></h2>
<?php if ($section->variant !== \Site\HeroSectionVariant::Schlicht): ?>
<?= $section->bild->img('(min-width: 60rem) 50vw, 100vw') ?>
<?php endif ?>
