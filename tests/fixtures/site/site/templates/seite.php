<?php /** @var \Site\SeitePage $page */ /** @var \Leporello\Render\Dates $dates */ /** @var list<\Leporello\Render\MenuItem> $menu */ ?>
<!doctype html>
<html lang="<?= $page->lang() ?>">
<meta charset="utf-8">
<title><?= $page->title ?></title>
<?= $page->hreflang() ?>
<nav><?php foreach ($menu as $item): ?><a href="<?= $item->url ?>"><?= $item->title ?></a><?php endforeach ?></nav>
<h1 data-field="<?= $page->title->field ?>"><?= $page->title ?></h1>
</html>
