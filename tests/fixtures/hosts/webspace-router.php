<?php

declare(strict_types=1);

// A router for PHP's built-in server that stands in for Apache on a webspace: it serves the media
// library's files and the search index as they are, with the headers `.htaccess` gives them, and
// sends every other request to the webspace's index.php.
$uri = $_SERVER['REQUEST_URI'] ?? '/';
$docroot = $_SERVER['DOCUMENT_ROOT'] ?? '';
$path = is_string($uri) ? parse_url($uri, PHP_URL_PATH) : null;
if (!is_string($docroot)) {
    throw new LogicException('PHP\'s built-in server sets the document root.');
}
require_once dirname(__DIR__, 3) . '/vendor/autoload.php';
if (is_string($path) && !str_contains($path, '..') && is_file($docroot . $path) && !Leporello\Media\Library::isOld($docroot . $path)) {
    if (preg_match('~\A/media/md_[0-9A-HJKMNP-TV-Z]{26}/[0-9a-f]{16}\.pdf\z~', $path) === 1) {
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment');
        header('X-Content-Type-Options: nosniff');
        readfile($docroot . $path);

        return true;
    }
    if (preg_match('~\A/media/md_[0-9A-HJKMNP-TV-Z]{26}/[0-9a-f]{16}(?:-[1-9][0-9]{0,3})?\.(?:jpg|png|webp|gif|mp3|m4a|wav|mp4)\z~', $path) === 1) {
        // PHP's own server sends no ranges, without which a player cannot seek.
        Leporello\Serve::send($docroot . $path);

        return true;
    }
    if (preg_match('~\A/search/[a-z]+(?:-[a-z]+)*/(?:manifest\.json|[0-9a-f]{16}/(?:t/[0-9a-f]+|[mf]/[0-9]+)\.gz)\z~', $path) === 1) {
        // The client inflates the index itself, so the server must not say it is encoded.
        header(str_ends_with($path, '.gz') ? 'Content-Type: application/gzip' : 'Content-Type: application/json');
        readfile($docroot . $path);

        return true;
    }
}

require $docroot . '/index.php';
