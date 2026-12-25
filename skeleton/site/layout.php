<?php /** @var \Leporello\Render\PageView $page */ /** @var string $body */ /** @var string $stylesheet */ /** @var list<\Leporello\Render\MenuItem> $menu */ ?>
<!doctype html>
<html lang="<?= $page->lang() ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $page->title() ?></title>
<?= $page->hreflang() ?>
<?= $stylesheet ?>
</head>
<body data-tone="hell">
<nav class="menu"><?php foreach ($menu as $item): ?><a href="<?= $item->url ?>"><?= $item->title ?></a><?php endforeach ?></nav>
<main>
<?= $body ?>
</main>
</body>
</html>
