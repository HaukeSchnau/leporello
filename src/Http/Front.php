<?php

declare(strict_types=1);

namespace Leporello\Http;

use Leporello\Changes\Migrate;
use Leporello\Changes\Migrations;
use Leporello\Changes\Publish;
use Leporello\Changes\SiteLock;
use Leporello\Mcp\Server;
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
        if ($body === '' && !isset($headers['Content-Type'])) {
            // An empty answer, such as a 202 or a 405, has nothing to type.
            ini_set('default_mimetype', '');
        } else {
            header('Content-Type: text/html; charset=utf-8');
        }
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
        $zone = $cache?->zoneLearnedFrom(self::server('REDIRECT_LEP_TIME') ?: self::server('LEP_TIME'));
        if ($cache !== null && $zone !== null) {
            // Rare: once when the zone is first learned, and when the host's zone changes.
            $lock->hold(static fn () => $cache->storeApacheZone($zone));
        }
        $path = parse_url(self::server('REQUEST_URI'), PHP_URL_PATH);
        $path = is_string($path) && $path !== '' ? $path : '/';
        if ($cache !== null && $path === Tick::PATH) {
            // Before the wake-up below, so a refused tick does nothing.
            return (new Tick($site, $cache))->answer(self::server('REQUEST_METHOD'), self::server('QUERY_STRING'));
        }
        // Read before migrating: a step's cache refresh writes the next wake-up after now, which
        // passes over a Change set that is due.
        $wakeUp = $cache?->wakeUpHasPassed() === true;
        // Migrating comes first, because behind the format every due Change set is a format-mismatch.
        if (Migrate::isBehind($site->content, Migrations::shipped()) && !self::migrate($site)) {
            return self::whileMigrating($site, $path);
        }
        if ($wakeUp) {
            // The wake-up: `.htaccess` stopped serving the cache, so this request applies what is due.
            Publish::of($site, $site->schema())->due();
        }
        if (str_starts_with($path, PanelApi::PREFIX)) {
            return (new PanelApi($site))->answer(Request::fromGlobals($path));
        }
        if ($path === '/panel' || str_starts_with($path, PanelBundle::PREFIX)) {
            return PanelBundle::packaged()->answer($path);
        }
        if ($path === Server::PATH) {
            return (new Server($site))->answer(Request::fromGlobals($path));
        }
        $query = self::server('QUERY_STRING');
        $withQuery = static fn (string $path): string => $path . ($query === '' ? '' : "?$query");
        $renderer = new Renderer($site);

        if ($path === '/sitemap.xml') {
            return [200, $renderer->sitemap(), ['Content-Type' => 'application/xml; charset=utf-8']];
        }
        if (!str_ends_with($path, '/')) {
            // Straight to where the slash path leads, so an old URL without its slash is one hop too.
            return $renderer->has("$path/")
                ? self::redirected([301, "$path/"], $withQuery)
                : self::redirected($renderer->redirect("$path/"), $withQuery);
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

        if ($html !== null) {
            return [200, $html, []];
        }
        return self::redirected($renderer->redirect($path), $withQuery);
    }

    /**
     * @param array{int, ?string}|null $redirect status and `Location`, or null for none
     * @param \Closure(string): string $withQuery
     * @return array{int, string, array<string, string>}
     */
    private static function redirected(?array $redirect, \Closure $withQuery): array
    {
        [$status, $location] = $redirect ?? [404, null];
        $reason = match ($status) {
            301 => 'Moved Permanently',
            302 => 'Found',
            410 => 'Gone',
            default => 'Not Found',
        };

        return [$status, self::statusPage($reason), $location === null ? [] : ['Location' => $withQuery($location)]];
    }

    /**
     * Brings the Content to this release's format, the first request after a Deploy that finds it
     * behind. Whether the format now matches: not while another process holds the Site lock, most
     * likely an earlier request migrating, nor when the migration fails.
     */
    private static function migrate(SiteFiles $site): bool
    {
        try {
            return (new Migrate($site->content, Publish::of($site, $site->schema()), Migrations::shipped()))->ifFree() !== null;
        } catch (\Throwable $e) {
            error_log("Leporello: migrating the Content failed: $e");

            return false;
        }
    }

    /**
     * What a visitor gets while the Content is behind this release's format: the cached page, which
     * the release before rendered, or a 503 to come back shortly.
     *
     * @return array{int, string, array<string, string>}
     */
    private static function whileMigrating(SiteFiles $site, string $path): array
    {
        $html = self::isAnonymousGet(self::server('QUERY_STRING')) ? HtmlCache::of($site)?->cached($path) : null;

        return $html === null ? [503, self::statusPage('Service Unavailable'), ['Retry-After' => '5']] : [200, $html, []];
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
