<?php

declare(strict_types=1);

namespace Leporello\Http;

use Leporello\Changes\Publish;
use Leporello\Changes\SiteLock;
use Leporello\Render\HtmlCache;
use Leporello\Render\Renderer;
use Leporello\SiteFiles;

/**
 * Answers one request to a webspace that `.htaccess` did not answer from the HTML cache. A failure
 * reaches the server's error log in full and the visitor as a bare status page, which names no
 * system path, PHP version or stack trace.
 */
final class Front
{
    public static function serve(string $webspace, string $release): void
    {
        ini_set('display_errors', '0');
        header_remove('X-Powered-By');

        try {
            [$status, $body, $headers] = self::answer(SiteFiles::release($webspace, $release));
        } catch (\Throwable $e) {
            error_log("Leporello: $e");
            [$status, $body, $headers] = [500, self::statusPage('Internal Server Error'), []];
        }

        http_response_code($status);
        header('Content-Type: text/html; charset=utf-8');
        // A browser revalidates every time, so a stale page never outlives a Publish or a deadline.
        header('Cache-Control: no-cache');
        foreach ($headers as $name => $value) {
            header("$name: $value");
        }
        echo $body;
    }

    /** @return array{int, string, array<string, string>} status, body and extra headers */
    private static function answer(SiteFiles $site): array
    {
        if (!in_array(self::host(), $site->schema()->allowedHosts(), true)) {
            return [421, self::statusPage('Misdirected Request'), []];
        }
        $cache = HtmlCache::of($site);
        $lock = SiteLock::configured("$site->content/.changes");
        if ($cache?->wakeUpHasPassed() === true) {
            // The wake-up: `.htaccess` stopped serving the cache, so this request applies what is due.
            (new Publish($site->content, $site->schema(), $lock, $cache))->due();
        }
        $path = parse_url(self::server('REQUEST_URI'), PHP_URL_PATH);
        $path = is_string($path) && $path !== '' ? $path : '/';
        if (str_starts_with($path, PanelApi::PREFIX)) {
            return (new PanelApi($site))->answer(Request::fromGlobals($path));
        }
        $query = self::server('QUERY_STRING');
        $renderer = new Renderer($site);

        if (!str_ends_with($path, '/') && $renderer->has("$path/")) {
            return [301, self::statusPage('Moved Permanently'), ['Location' => "$path/" . ($query === '' ? '' : "?$query")]];
        }

        if ($cache !== null && self::isAnonymousGet($query)) {
            // Under the lock, so a Publish cannot re-render this Page between our read and our store.
            $html = $lock->hold(static function () use ($cache, $renderer, $path): ?string {
                $cache->refresh();
                $dates = $renderer->dates();
                $html = $renderer->render($path, $dates);
                if ($html !== null) {
                    $cache->store($path, $html, $dates->nextBoundary());
                }

                return $html;
            });
        } else {
            if ($cache?->isStale() === true) {
                $lock->hold($cache->refresh(...));
            }
            $html = $renderer->render($path);
        }

        return $html === null ? [404, self::statusPage('Not Found'), []] : [200, $html, []];
    }

    /** The request's host name in lower case, without its port. */
    private static function host(): string
    {
        return (string) preg_replace('/:\d+\z/', '', strtolower(self::server('HTTP_HOST')));
    }

    /** The requests the cache may answer, the same ones `.htaccess` sends to it. */
    private static function isAnonymousGet(string $query): bool
    {
        return self::server('REQUEST_METHOD') === 'GET'
            && $query === ''
            && self::server('HTTP_COOKIE') === ''
            && self::server('HTTP_AUTHORIZATION') === ''
            && self::server('REDIRECT_HTTP_AUTHORIZATION') === '';
    }

    private static function server(string $name): string
    {
        $value = $_SERVER[$name] ?? '';

        return is_string($value) ? $value : '';
    }

    private static function statusPage(string $reason): string
    {
        return "<!doctype html>\n<meta charset=\"utf-8\">\n<title>$reason</title>\n<h1>$reason</h1>\n";
    }
}
