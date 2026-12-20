<?php /** @var \Leporello\Render\EmbedView&object{text: \Leporello\Render\Text, ziel: \Leporello\Render\Url} $embed */ ?>
<aside class="hinweis"><p data-field="<?= $embed->text->field ?>"><?= $embed->text ?></p><?php if ($embed->ziel->raw() !== '') { ?> <a href="<?= $embed->ziel ?>">Mehr dazu</a><?php } ?></aside>
