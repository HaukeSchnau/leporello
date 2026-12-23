<?php /** @var \Site\FaqSection $section */ ?>
<div class="faq-inner">
<?php if ($section->titel->raw() !== ''): ?>
<h2 class="faq-titel" data-field="<?= $section->titel->field ?>"><?= $section->titel ?></h2>
<?php endif ?>
<div class="faq-liste">
<?php foreach ($section->fragen as $frage): ?>
<details class="faq-frage">
<summary data-field="<?= $frage->frage->field ?>"><?= $frage->frage ?></summary>
<div class="faq-antwort" data-field="<?= $frage->antwort->field ?>"><?= $frage->antwort ?></div>
</details>
<?php endforeach ?>
</div>
</div>
