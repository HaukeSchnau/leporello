<?php

declare(strict_types=1);

// The webspace's stable entry point. It is uploaded once and never changes, so it must keep working
// with every release. The highest name in pointers/ is the live release: "00000041-<release ID>".
ini_set('display_errors', '0');
$pointers = scandir(__DIR__ . '/pointers', SCANDIR_SORT_DESCENDING) ?: [];
require __DIR__ . '/releases/' . substr((string) reset($pointers), 9) . '/bootstrap.php';
