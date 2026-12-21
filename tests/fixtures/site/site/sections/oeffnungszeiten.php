<?php /** @var \Site\OeffnungszeitenSection $section */ ?>
<h2 data-field="<?= $section->titel->field ?>"><?= $section->titel ?></h2>
<dl>
<?php foreach ($section->zeiten as $zeit): ?>
<dt data-field="<?= $zeit->tage->field ?>"><?= $zeit->tage ?></dt><dd><?= $zeit->zeit->raw() === '' ? 'geschlossen' : $zeit->zeit ?></dd>
<?php endforeach ?>
</dl>
