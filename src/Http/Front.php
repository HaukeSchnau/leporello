<?php

declare(strict_types=1);

namespace Leporello\Http;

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
        if ($cache?->wakeUpHasPassed() === true) {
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
        $notFound = static fn (): string => self::notFound($site, $path);
        $renderer = new Renderer($site);

        if ($path === '/sitemap.xml') {
            return [200, $renderer->sitemap(), ['Content-Type' => 'application/xml; charset=utf-8']];
        }
        if (!str_ends_with($path, '/')) {
            // Straight to where the slash path leads, so an old URL without its slash is one hop too.
            return $renderer->has("$path/")
                ? self::redirected([301, "$path/"], $withQuery, $notFound)
                : self::redirected($renderer->redirect("$path/"), $withQuery, $notFound);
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
        return self::redirected($renderer->redirect($path), $withQuery, $notFound);
    }

    /**
     * @param array{301|302, string}|array{410, null}|null $redirect status and `Location`, or null for none
     * @param \Closure(string): string $withQuery
     * @param \Closure(): string $notFound the 404 page, sent when there is no redirect
     * @return array{int, string, array<string, string>}
     */
    private static function redirected(?array $redirect, \Closure $withQuery, \Closure $notFound): array
    {
        if ($redirect === null) {
            return [404, $notFound(), []];
        }
        [$status, $location] = $redirect;
        $reason = match ($status) {
            301 => 'Moved Permanently',
            302 => 'Found',
            410 => 'Gone',
        };

        return [$status, self::statusPage($reason), $location === null ? [] : ['Location' => $withQuery($location)]];
    }

    /**
     * The 404 page in the language $path is in: the source language at the root, another language
     * under `/<lang>/`. It names no Page, so it needs no template, and it links to the home Page.
     */
    private static function notFound(SiteFiles $site, string $path): string
    {
        $schema = $site->schema();
        $first = explode('/', $path)[1] ?? '';
        $lang = in_array($first, $schema->translationLanguages(), true) ? $first : $schema->sourceLanguage();
        [$title, $home] = match ($lang) {
            'de' => ['Seite nicht gefunden', 'Zur Startseite'],
            default => ['Page not found', 'To the home page'],
        };
        $href = $lang === $schema->sourceLanguage() ? '/' : "/$lang/";

        return "<!doctype html>\n<html lang=\"$lang\">\n<meta charset=\"utf-8\">\n<title>$title</title>\n<h1>$title</h1>\n<p><a href=\"$href\">$home</a></p>\n</html>\n";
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
