<?php /** @var \Site\TerminPage $page */ ?>
<?php $marken = array_filter([
    $page->lang() === 'de' ? $page->kategorie?->label() : match ($page->kategorie) {
        \Site\TerminPageKategorieOption::Kurs => 'Class',
        \Site\TerminPageKategorieOption::Fest => 'Festival',
        \Site\TerminPageKategorieOption::Markt => 'Market',
        null => null,
    },
    $page->ausgebucht ? ($page->lang() === 'de' ? 'ausgebucht' : 'fully booked') : null,
]) ?>
<?php Site\Parts\seitenkopf($page->lang(), $page->title, $page->start, $page->ende, $page->kurztext, implode(' · ', $marken)) ?>
<?php foreach ($page->inhalt as $section): ?>
<?= $section ?>
<?php endforeach ?>
