<?php

declare(strict_types=1);

namespace Leporello\Http;

use Leporello\Changes\Migrate;
use Leporello\Changes\Publish;
use Leporello\Changes\SiteLock;
use Leporello\Doctor;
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
        if (!in_array(self::host(), $site->config()->hosts, true)) {
            return [421, self::statusPage('Misdirected Request'), []];
        }
        $path = parse_url(self::server('REQUEST_URI'), PHP_URL_PATH);
        $path = is_string($path) && $path !== '' ? $path : '/';
        $apacheTime = self::server('REDIRECT_LEP_TIME') ?: self::server('LEP_TIME');
        if (str_starts_with($path, Doctor::PROBES)) {
            $answer = Doctor::answerProbe($site, $path, Request::fromGlobals($path, $site->config()->trustedProxies), $apacheTime !== '');

            return $answer === null
                ? [404, self::statusPage('Not Found'), []]
                : [200, json_encode($answer, JSON_THROW_ON_ERROR), ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store']];
        }
        $cache = HtmlCache::of($site);
        $lock = SiteLock::of($site);
        $zone = $cache?->zoneLearnedFrom($apacheTime);
        if ($cache !== null && $zone !== null) {
            // Rare: once when the zone is first learned, and when the host's zone changes.
            $lock->hold(static fn () => $cache->storeApacheZone($zone));
        }
        if ($cache !== null && $path === Tick::PATH) {
            // Before the wake-up below, so a refused tick does nothing.
            return (new Tick($site, $cache))->answer(self::server('REQUEST_METHOD'), self::server('QUERY_STRING'));
        }
        if (str_starts_with($path, SiteAssets::PREFIX)) {
            // Before migrating and the wake-up: the bundle belongs to the release, not to Content.
            return SiteAssets::of($site)->answer($path);
        }
        if ($path === SnapshotEndpoint::PATH) {
            // Before migrating too: a backup must work while the Content is behind the release.
            return (new SnapshotEndpoint($site))->answer(Request::fromGlobals($path, $site->config()->trustedProxies));
        }
        // Migrating comes first, because behind the format every due Change set is a format-mismatch.
        if (!Migrate::caughtUp($site)) {
            return self::whileMigrating($site, $path);
        }
        if ($cache?->wakeUpHasPassed() === true) {
            // The wake-up: `.htaccess` stopped serving the cache, so this request applies what is due.
            Publish::of($site, $site->schema())->due();
        }
        if (str_starts_with($path, PanelApi::PREFIX)) {
            return (new PanelApi($site))->answer(Request::fromGlobals($path, $site->config()->trustedProxies));
        }
        if (OAuth::handles($path)) {
            return (new OAuth($site))->answer(Request::fromGlobals($path, $site->config()->trustedProxies));
        }
        if ($path === '/panel' || str_starts_with($path, PanelBundle::PREFIX)) {
            return PanelBundle::packaged()->answer($path);
        }
        if ($path === Server::PATH) {
            return (new Server($site))->answer(Request::fromGlobals($path, $site->config()->trustedProxies));
        }
        $query = self::server('QUERY_STRING');
        $withQuery = static fn (string $path): string => $path . ($query === '' ? '' : "?$query");
        $missing = static fn (bool $gone): string => self::missing($site, $path, $gone);
        $renderer = new Renderer($site);

        if ($path === '/sitemap.xml') {
            return [200, $renderer->sitemap(), ['Content-Type' => 'application/xml; charset=utf-8']];
        }
        if (!str_ends_with($path, '/')) {
            // Straight to where the slash path leads, so an old URL without its slash is one hop too.
            return $renderer->has("$path/")
                ? self::redirected([301, "$path/"], $withQuery, $missing)
                : self::redirected($renderer->redirect("$path/"), $withQuery, $missing);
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
        return self::redirected($renderer->redirect($path), $withQuery, $missing);
    }

    /**
     * @param array{301|302, string}|array{410, null}|null $redirect status and `Location`, or null for none
     * @param \Closure(string): string $withQuery
     * @param \Closure(bool): string $missing the page for a path with no Page, 410 Gone when given true; a 404 when there is no redirect
     * @return array{int, string, array<string, string>}
     */
    private static function redirected(?array $redirect, \Closure $withQuery, \Closure $missing): array
    {
        [$status, $location] = $redirect ?? [404, null];
        $body = match ($status) {
            301 => self::statusPage('Moved Permanently'),
            302 => self::statusPage('Found'),
            404, 410 => $missing($status === 410),
        };

        return [$status, $body, $location === null ? [] : ['Location' => $withQuery($location)]];
    }

    /**
     * The 404 or 410 page in the language $path is in: the source language at the root, another
     * language under `/<lang>/`. It names no Page, so it needs no template, and it links to the home Page.
     *
     * @param bool $gone whether the path had a Page that is gone (410) rather than none (404)
     */
    private static function missing(SiteFiles $site, string $path, bool $gone): string
    {
        $schema = $site->schema();
        $first = explode('/', $path)[1] ?? '';
        $lang = in_array($first, $schema->translationLanguages(), true) ? $first : $schema->sourceLanguage();
        [$title, $home] = $lang === 'de'
            ? [$gone ? 'Diese Seite gibt es nicht mehr' : 'Seite nicht gefunden', 'Zur Startseite']
            : [$gone ? 'This page is no longer here' : 'Page not found', 'To the home page'];
        $href = $lang === $schema->sourceLanguage() ? '/' : "/$lang/";

        return "<!doctype html>\n<html lang=\"$lang\">\n<meta charset=\"utf-8\">\n<title>$title</title>\n<h1>$title</h1>\n<p><a href=\"$href\">$home</a></p>\n</html>\n";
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
