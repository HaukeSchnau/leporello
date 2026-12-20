<?php

declare(strict_types=1);

namespace Leporello\Http;

use Leporello\Render\Renderer;
use Leporello\SiteFiles;

/**
 * Answers one request to a webspace. A failure reaches the server's error log in full and the
 * visitor as a bare status page, which names no system path, PHP version or stack trace.
 */
final class Front
{
    public static function serve(string $webspace, string $release): void
    {
        ini_set('display_errors', '0');
        header_remove('X-Powered-By');

        try {
            $uri = $_SERVER['REQUEST_URI'] ?? '/';
            $path = parse_url(is_string($uri) ? $uri : '/', PHP_URL_PATH);
            $html = (new Renderer(SiteFiles::release($webspace, $release)))->render(is_string($path) ? $path : '');
            [$status, $body] = $html === null ? [404, self::statusPage('Not Found')] : [200, $html];
        } catch (\Throwable $e) {
            error_log("Leporello: $e");
            [$status, $body] = [500, self::statusPage('Internal Server Error')];
        }

        http_response_code($status);
        header('Content-Type: text/html; charset=utf-8');
        echo $body;
    }

    private static function statusPage(string $reason): string
    {
        return "<!doctype html>\n<meta charset=\"utf-8\">\n<title>$reason</title>\n<h1>$reason</h1>\n";
    }
}
