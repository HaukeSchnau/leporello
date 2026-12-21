<?php /** @var \Site\BildSection $section */ ?>
<figure class="bild-inner" data-field="<?= $section->bild->field ?>">
<?= $section->bild->img($section->variant === \Site\BildSectionVariant::Breit ? '100vw' : '(min-width: 44rem) 40rem, 100vw') ?>
<?php if ($section->unterschrift->raw() !== ''): ?>
<figcaption data-field="<?= $section->unterschrift->field ?>"><?= $section->unterschrift ?></figcaption>
<?php endif ?>
</figure>
