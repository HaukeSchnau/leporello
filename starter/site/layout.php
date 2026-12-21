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
<header class="kopf">
<div class="kopf-inner">
<a class="kopf-name" href="<?= $page->lang() === 'de' ? '/' : "/{$page->lang()}/" ?>">Backstube Möwe</a>
<nav><?php foreach ($menu as $item): ?><a href="<?= $item->url ?>"><?= $item->title ?></a><?php endforeach ?></nav>
</div>
</header>
<main>
<?= $body ?>
</main>
<footer class="fuss" data-tone="dunkel">
<div class="fuss-inner">
<address>Backstube Möwe · Hafenstraße 12 · 25980 Sylt</address>
<p><a href="tel:+494651000000">04651 000000</a></p>
</div>
</footer>
</body>
</html>
