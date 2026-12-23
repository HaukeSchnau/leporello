<?php /** @var \Site\NeuigkeitPage $page */ ?>
<header class="seitenkopf">
<div class="seitenkopf-inner">
<h1 data-field="<?= $page->title->field ?>"><?= $page->title ?></h1>
<p class="seitenkopf-wann"><time datetime="<?= $page->datum->raw() ?>" data-field="<?= $page->datum->field ?>"><?= $page->datum ?></time></p>
<?php if ($page->kurztext->raw() !== ''): ?>
<p data-field="<?= $page->kurztext->field ?>"><?= $page->kurztext ?></p>
<?php endif ?>
</div>
</header>
<?php foreach ($page->inhalt as $section): ?>
<?= $section ?>
<?php endforeach ?>
