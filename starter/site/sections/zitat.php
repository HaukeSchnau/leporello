<?php /** @var \Site\ZitatSection $section */ ?>
<figure class="zitat-inner">
<blockquote data-field="<?= $section->text->field ?>"><p><?= $section->text ?></p></blockquote>
<?php if ($section->autor->raw() !== ''): ?>
<figcaption data-field="<?= $section->autor->field ?>"><?= $section->autor ?></figcaption>
<?php endif ?>
</figure>
