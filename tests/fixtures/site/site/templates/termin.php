<?php /** @var \Leporello\Render\PageView&object{title: \Leporello\Render\Text, untertitel: \Leporello\Render\Text} $page */ ?>
<!doctype html>
<html lang="<?= $page->lang() ?>">
<meta charset="utf-8">
<title><?= $page->title ?></title>
<?= $page->hreflang() ?>
<h1 data-field="<?= $page->title->field ?>"><?= $page->title ?></h1>
<p data-field="<?= $page->untertitel->field ?>"><?= $page->untertitel ?></p>
</html>
