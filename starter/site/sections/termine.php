<?php /** @var \Site\TermineSection $section */ /** @var \Leporello\Render\Listing $pages */ /** @var \Leporello\Render\Dates $dates */ ?>
<?php
// An event stays through its last day: the day it starts, or `ende` when it runs for longer.
$termine = array_filter($pages->of(\Site\TerminPage::class), static fn ($termin): bool => !$dates->dayHasPassed($termin->start)
    || ($termin->ende->raw() !== '' && !$dates->dayHasPassed($termin->ende)));
usort($termine, static fn ($a, $b): int => $a->start->raw() <=> $b->start->raw());
$termine = $section->anzahl > 0 ? array_slice($termine, 0, (int) $section->anzahl) : $termine;
?>
<div class="termine-inner">
<?php if ($section->titel->raw() !== ''): ?>
<h2 class="termine-titel" data-field="<?= $section->titel->field ?>"><?= $section->titel ?></h2>
<?php endif ?>
<?php if ($termine === []): ?>
<p class="termine-leer" data-field="<?= $section->leer->field ?>"><?= $section->leer ?></p>
<?php else: ?>
<ul class="termine-liste">
<?php foreach ($termine as $termin): ?>
<li class="termine-eintrag">
<p class="termine-wann"><time datetime="<?= $termin->start->raw() ?>"><?= $termin->start ?></time><?php if ($termin->ende->raw() !== ''): ?> <?= $section->lang() === 'de' ? 'bis' : 'to' ?> <time datetime="<?= $termin->ende->raw() ?>"><?= $termin->ende ?></time><?php endif ?></p>
<h3><a href="<?= $termin->url() ?>"><?= $termin->title ?></a></h3>
<?php if ($termin->kurztext->raw() !== ''): ?>
<p><?= $termin->kurztext ?></p>
<?php endif ?>
<?php if ($termin->ausgebucht): ?>
<p class="termine-voll"><?= $section->lang() === 'de' ? 'ausgebucht' : 'fully booked' ?></p>
<?php endif ?>
</li>
<?php endforeach ?>
</ul>
<?php endif ?>
</div>
