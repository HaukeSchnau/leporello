<?php

declare(strict_types=1);

namespace Site\Parts;

use Leporello\Render\Date;
use Leporello\Render\Text;

/** A Page's own head above its Sections: its title, and what else the Page has. */
function seitenkopf(string $lang, Text $title, ?Date $von = null, ?Date $bis = null, ?Text $kurztext = null, string $marke = ''): void
{
    ?>
<header class="seitenkopf">
<div class="seitenkopf-inner">
<?php if ($marke !== ''): ?>
<p class="seitenkopf-marke"><?= $marke ?></p>
<?php endif ?>
<h1 data-field="<?= $title->field ?>"><?= $title ?></h1>
<?php if ($von !== null): ?>
<p class="seitenkopf-wann"><time datetime="<?= $von->raw() ?>" data-field="<?= $von->field ?>"><?= $von ?></time><?php if ($bis !== null && !$bis->isEmpty()): ?> <?= $lang === 'de' ? 'bis' : 'to' ?> <time datetime="<?= $bis->raw() ?>" data-field="<?= $bis->field ?>"><?= $bis ?></time><?php endif ?></p>
<?php endif ?>
<?php if ($kurztext !== null && !$kurztext->isEmpty()): ?>
<p data-field="<?= $kurztext->field ?>"><?= $kurztext ?></p>
<?php endif ?>
</div>
</header>
<?php
}
