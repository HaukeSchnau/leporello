<?php /** @var \Site\HinweisEmbed $embed */ ?>
<aside class="hinweis"><p data-field="<?= $embed->text->field ?>"><?= $embed->text ?></p><?php if ($embed->ziel->raw() !== '') { ?> <a href="<?= $embed->ziel ?>">Mehr dazu</a><?php } ?></aside>
