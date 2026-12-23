<?php /** @var \Site\TextSection $section */ ?>
<div class="text-inner">
<?php if ($section->titel->raw() !== ''): ?>
<h2 class="text-titel" data-field="<?= $section->titel->field ?>"><?= $section->titel ?></h2>
<?php endif ?>
<div class="text-fliess" data-field="<?= $section->text->field ?>"><?= $section->text ?></div>
</div>
