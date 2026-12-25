<?php /** @var \Leporello\Render\PageView $page */ /** @var string $body */ /** @var string $stylesheet */ /** @var string $search */ /** @var list<\Leporello\Render\MenuItem> $menu */ /** @var \Leporello\Render\Dates $dates */ ?>
<!doctype html>
<html lang="<?= $page->lang() ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $page->title() ?></title>
<?php Site\Parts\metadaten($page) ?>
<?= $page->hreflang() ?>
<link rel="icon" href="<?= Site\asset('icon.svg') ?>" type="image/svg+xml">
<?= $stylesheet ?>
<?= $search ?>
</head>
<body data-tone="hell">
<header class="kopf">
<div class="kopf-inner">
<a class="kopf-name" href="<?= $page->lang() === 'de' ? '/' : "/{$page->lang()}/" ?>">Backstube Möwe</a>
<nav><?php foreach ($menu as $item): ?><a href="<?= $item->url ?>"><?= $item->title ?></a><?php endforeach ?></nav>
<?php [$suchen, $keine, $einer, $treffer, $weitere] = $page->lang() === 'de'
    ? ['Suchen', 'Keine Treffer für „{query}“', '1 Treffer', '{total} Treffer', 'Weitere Treffer']
    : ['Search', 'No results for “{query}”', '1 result', '{total} results', 'More results'] ?>
<form class="suche" role="search" data-search="/search/<?= $page->lang() ?>/" hidden data-none="<?= $keine ?>" data-one="<?= $einer ?>" data-count="<?= $treffer ?>" data-more="<?= $weitere ?>">
<label class="suche-label" for="suche_feld"><?= $suchen ?></label>
<input id="suche_feld" type="search" autocomplete="off" placeholder="<?= $suchen ?>">
<div class="suche-ergebnisse" data-search-results></div>
</form>
</div>
</header>
<main>
<?= $body ?>
</main>
<footer class="fuss" data-tone="dunkel">
<div class="fuss-inner">
<address>© <?= $dates->year() ?> Backstube Möwe · Hafenstraße 12 · 25980 Sylt</address>
<p><a href="tel:+494651000000">04651 000000</a></p>
</div>
</footer>
</body>
</html>
