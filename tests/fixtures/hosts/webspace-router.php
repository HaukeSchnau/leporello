<?php

declare(strict_types=1);

// A router for PHP's built-in server that stands in for Apache on a webspace: it serves the media
// library's files as they are, and sends every other request to the webspace's index.php.
$uri = $_SERVER['REQUEST_URI'] ?? '/';
$docroot = $_SERVER['DOCUMENT_ROOT'] ?? '';
$path = is_string($uri) ? parse_url($uri, PHP_URL_PATH) : null;
if (!is_string($docroot)) {
    throw new LogicException('PHP\'s built-in server sets the document root.');
}
if (is_string($path) && str_starts_with($path, '/media/') && !str_contains($path, '..') && is_file($docroot . $path)) {
    return false;
}

require $docroot . '/index.php';
