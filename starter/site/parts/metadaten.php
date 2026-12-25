<?php

declare(strict_types=1);

namespace Site\Parts;

use Leporello\Render\PageView;
use Site\BildSection;
use Site\HeroSection;
use Site\HomePage;
use Site\NeuigkeitPage;
use Site\SeitePage;
use Site\TerminePage;
use Site\TerminPage;

/** What search engines and shared links show of a Page: its Kurztext, or its hero's text, and its first picture. */
function metadaten(PageView $page): void
{
    $text = $page instanceof TerminPage || $page instanceof NeuigkeitPage ? $page->kurztext : null;
    $bild = null;
    $inhalt = $page instanceof HomePage || $page instanceof SeitePage || $page instanceof TerminePage || $page instanceof TerminPage || $page instanceof NeuigkeitPage ? $page->inhalt : [];
    foreach ($inhalt as $section) {
        $text ??= $section instanceof HeroSection ? $section->text : null;
        $bild ??= ($section instanceof HeroSection || $section instanceof BildSection) && !$section->bild->isEmpty() ? $section->bild : null;
    }
    ?>
<meta property="og:type" content="website">
<meta property="og:title" content="<?= $page->title() ?>">
<?php if ($text !== null && !$text->isEmpty()): ?>
<meta name="description" content="<?= $text ?>">
<meta property="og:description" content="<?= $text ?>">
<?php endif ?>
<?php if (!$page->url()->isEmpty()): ?>
<link rel="canonical" href="<?= $page->url()->absolute() ?>">
<meta property="og:url" content="<?= $page->url()->absolute() ?>">
<?php endif ?>
<?php if ($bild !== null): ?>
<meta property="og:image" content="<?= $bild->url()->absolute() ?>">
<?php endif ?>
<?php
}
