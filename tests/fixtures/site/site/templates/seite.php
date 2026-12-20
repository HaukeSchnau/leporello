<?php /** @var \Leporello\Render\PageView&object{title: \Leporello\Render\Text} $page */ /** @var \Leporello\Render\Dates $dates */ ?>
<!doctype html>
<html lang="de">
<meta charset="utf-8">
<title><?= $page->title ?></title>
<h1 data-field="<?= $page->title->field ?>"><?= $page->title ?></h1>
<footer>© <?= $dates->now()->format('Y') ?></footer>
</html>
