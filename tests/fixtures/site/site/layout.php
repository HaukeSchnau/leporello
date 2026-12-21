<?php /** @var \Leporello\Render\PageView $page */ /** @var string $body */ /** @var string $stylesheet */ /** @var list<\Leporello\Render\MenuItem> $menu */ ?>
<!doctype html>
<html lang="<?= $page->lang() ?>">
<meta charset="utf-8">
<title><?= $page->title() ?></title>
<?= $page->hreflang() ?>
<?= $stylesheet ?>
<nav><?php foreach ($menu as $item): ?><a href="<?= $item->url ?>"><?= $item->title ?></a><?php endforeach ?></nav>
<main>
<?= $body ?>
</main>
<footer>Backstube Möwe</footer>
</html>
