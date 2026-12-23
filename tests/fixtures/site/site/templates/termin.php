<?php /** @var \Site\TerminPage $page */ ?>
<h1 data-field="<?= $page->title->field ?>"><?= $page->title ?></h1>
<p data-field="<?= $page->untertitel->field ?>"><?= $page->untertitel ?></p>
<dl>
<dt>Einlass</dt><dd data-field="<?= $page->einlass->field ?>"><?= $page->einlass ?> Uhr</dd>
<dt>Preis</dt><dd><?= $page->preis === null ? 'frei' : number_format($page->preis, 2, ',', '.') . ' €' ?></dd>
<dt>Plätze</dt><dd><?= $page->plaetze ?? 'unbegrenzt' ?></dd>
<dt>Kategorie</dt><dd class="kategorie-<?= $page->kategorie?->value ?>"><?= $page->kategorie?->label() ?></dd>
<dt>Status</dt><dd><?= $page->ausgebucht ? 'ausgebucht' : 'Plätze frei' ?></dd>
<dt>Telefon</dt><dd><a href="tel:<?= $page->telefon ?>"><?= $page->telefon ?></a></dd>
<dt>E-Mail</dt><dd><a href="mailto:<?= $page->email ?>"><?= $page->email ?></a></dd>
</dl>
