<?php /** @var \Leporello\Render\PageView&object{title: \Leporello\Render\Text, text: \Leporello\Render\RichText} $page */ ?>
<!doctype html>
<html lang="<?= $page->lang() ?>">
<meta charset="utf-8">
<title><?= $page->title ?></title>
<h1 data-field="<?= $page->title->field ?>"><?= $page->title ?></h1>
<div data-field="<?= $page->text->field ?>"><?= $page->text ?></div>
</html>
