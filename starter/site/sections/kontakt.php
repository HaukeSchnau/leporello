<?php /** @var \Site\KontaktSection $section */ ?>
<div class="kontakt-inner">
<?php if ($section->titel->raw() !== ''): ?>
<h2 class="kontakt-titel" data-field="<?= $section->titel->field ?>"><?= $section->titel ?></h2>
<?php endif ?>
<div class="kontakt-daten">
<address data-field="<?= $section->adresse->field ?>"><?= $section->adresse ?></address>
<?php if ($section->telefon->raw() !== '' || $section->email->raw() !== ''): ?>
<ul class="kontakt-wege">
<?php if ($section->telefon->raw() !== ''): ?>
<li><a href="tel:<?= $section->telefon ?>" data-field="<?= $section->telefon->field ?>"><?= $section->telefon ?></a></li>
<?php endif ?>
<?php if ($section->email->raw() !== ''): ?>
<li><a href="mailto:<?= $section->email ?>" data-field="<?= $section->email->field ?>"><?= $section->email ?></a></li>
<?php endif ?>
</ul>
<?php endif ?>
<?php if ($section->hinweis->raw() !== ''): ?>
<p class="kontakt-hinweis" data-field="<?= $section->hinweis->field ?>"><?= $section->hinweis ?></p>
<?php endif ?>
</div>
<div class="kontakt-formular">
<h3><?= $section->lang() === 'de' ? 'Schreib uns' : 'Write to us' ?></h3>
<?= $section->form ?>
</div>
</div>
