<?php /** @var \Site\HeroSection $section */ ?>
<h2 data-field="<?= $section->titel->field ?>"><?= $section->titel ?></h2>
<?php if ($section->bild->raw() !== '' && $section->variant !== \Site\HeroSectionVariant::Schlicht): ?>
<img src="<?= $section->bild ?>" alt="<?= $section->bild->alt() ?>" width="<?= $section->bild->width() ?>" height="<?= $section->bild->height() ?>">
<?php endif ?>
