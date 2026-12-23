<?php

declare(strict_types=1);

// The webspace's stable entry point. It is uploaded once and never changes, so it must keep working
// with every release. The highest name in pointers/ is the live release: "00000041-<release ID>".
// While a Deploy checks the release it is about to switch to, it names it in candidates/, and the
// deploy endpoints go to that release, which answers only to the Deploy's token.
ini_set('display_errors', '0');
$pointers = scandir(__DIR__ . '/pointers', SCANDIR_SORT_DESCENDING) ?: [];
$release = substr((string) reset($pointers), 9);
$uri = $_SERVER['REQUEST_URI'] ?? '';
if (is_string($uri) && str_starts_with($uri, '/_leporello/deploy/')) {
    $candidates = array_filter(@scandir(__DIR__ . '/candidates', SCANDIR_SORT_DESCENDING) ?: [], static fn (string $name): bool => $name[0] !== '.');
    $release = reset($candidates) ?: $release;
}
require __DIR__ . '/releases/' . $release . '/bootstrap.php';
