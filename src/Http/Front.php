<?php

declare(strict_types=1);

namespace Leporello\Http;

use Leporello\Changes\DueRun;
use Leporello\Changes\Migrate;
use Leporello\Changes\Publish;
use Leporello\Changes\SiteLock;
use Leporello\Doctor;
use Leporello\Forms\Inbox;
use Leporello\Forms\Outcome;
use Leporello\Mcp\Server;
use Leporello\Media\Library;
use Leporello\Media\Upload;
use Leporello\Render\Feed;
use Leporello\Render\HtmlCache;
use Leporello\Render\OldAddresses;
use Leporello\Render\Rendered;
use Leporello\Render\Renderer;
use Leporello\Search\IndexNow;
use Leporello\Search\SearchIndex;
use Leporello\Serve;
use Leporello\SiteFiles;

/**
 * Answers one request to a webspace that `.htaccess` did not answer from the HTML cache. A failure
 * reaches the server's error log in full and the visitor as a bare status page, which names no
 * system path, PHP version or stack trace.
 */
final class Front
{
    /** A version of a media file, or one of its widths, by the name it was stored under. */
    private const string MEDIA = '~\A/media/(md_[0-9A-HJKMNP-TV-Z]{26})/([0-9a-f]{16}(?:-[1-9][0-9]{0,3})?\.(?:' . Upload::EXTENSION . '))\z~';
    /** A document by an address with a readable name at its end, which may be any: the hash before it says which version. */
    private const string DOCUMENT = '~\A/media/(md_[0-9A-HJKMNP-TV-Z]{26})/([0-9a-f]{16})/[^/]+\.pdf\z~';

    public static function serve(string $webspace, string $release): void
    {
        ini_set('display_errors', '0');
        // PHP writes the arguments of each call into a trace, and a login's hold the password.
        ini_set('zend.exception_ignore_args', '1');
        header_remove('X-Powered-By');

        try {
            $answer = self::answer(SiteFiles::release($webspace, $release));
            if ($answer === null) {
                return;
            }
            [$status, $body, $headers] = $answer;
        } catch (\Throwable $e) {
            error_log("Leporello: $e");
            [$status, $body, $headers] = [500, self::statusPage('Internal Server Error'), []];
        }

        http_response_code($status);
        if ($status === 200 && self::isCacheGone()) {
            // Apache has begun to answer 403 or 404 here, and PHP names a status only when it is another than 200.
            header('Status: 200 OK');
        }
        if ($body === '' && !isset($headers['Content-Type'])) {
            // An empty answer, such as a 202 or a 405, has nothing to type.
            ini_set('default_mimetype', '');
        } else {
            header('Content-Type: text/html; charset=utf-8');
        }
        // As the webspace's .htaccess does where Apache can: what a Feed or a page says it is, it is.
        header('X-Content-Type-Options: nosniff');
        // A browser revalidates every time, so a stale page never outlives a Publish or a deadline.
        header('Cache-Control: no-cache');
        // A Deploy's health check reads which release answered.
        header('X-Leporello-Release: ' . basename($release));
        foreach ($headers as $name => $value) {
            // Only Set-Cookie may have more than one value, each on a line of its own.
            foreach (explode("\n", $value) as $i => $line) {
                header("$name: $line", replace: $i === 0);
            }
        }
        if ($body instanceof \Closure) {
            $body();
        } else {
            echo $body;
        }
    }

    /** @return array{int, string|\Closure(): void, array<string, string>}|null status, body or what prints it, and extra headers, or null when a file is sent already */
    private static function answer(SiteFiles $site): ?array
    {
        if (!in_array(self::host(), $site->config()->hosts, true) && !Serve::takes(self::host())) {
            return [421, self::statusPage('Misdirected Request'), []];
        }
        $path = parse_url(self::server('REQUEST_URI'), PHP_URL_PATH);
        if ($path === false) {
            // PHP takes the end of a path such as /news/page:2, as Kirby numbers its pages, for a port.
            $path = explode('?', self::server('REQUEST_URI'))[0];
        }
        $path = is_string($path) && $path !== '' ? $path : '/';
        if (self::isCacheGone()) {
            // Some hosts name the cached file here, and not what the visitor asked for.
            $path = (string) preg_replace('~\A/cache(/.*?)(?:(?<=/)index\.html)?\z~', '$1', $path);
        }
        if (str_starts_with($path, DeployEndpoint::PREFIX)) {
            // First: before the switch, this release is a candidate, which must not touch what the live one serves.
            return (new DeployEndpoint($site))->answer(Request::fromGlobals($path, $site->config()->trustedProxies));
        }
        $apacheTime = self::server(Htaccess::TIME_VARIABLE) ?: self::server('REDIRECT_' . Htaccess::TIME_VARIABLE);
        if (str_starts_with($path, Doctor::PROBES)) {
            $answer = Doctor::answerProbe($site, $path, Request::fromGlobals($path, $site->config()->trustedProxies), $apacheTime !== '', self::server('REDIRECT_URL') !== '');

            return $answer === null
                ? [404, self::statusPage('Not Found'), []]
                : [200, json_encode($answer, JSON_THROW_ON_ERROR), ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store']];
        }
        $indexNow = $site->config()->indexNow;
        if ($indexNow !== null && $path === "/$indexNow.txt") {
            return [200, $indexNow, ['Content-Type' => 'text/plain; charset=utf-8']];
        }
        if (!Serve::takes(self::host())) {
            // Before the tick and the wake-up below, since what they publish counts too.
            IndexNow::afterTheAnswer($site);
        }
        $cache = HtmlCache::of($site);
        $zone = $cache?->zoneLearnedFrom($apacheTime);
        if ($cache !== null && $zone !== null) {
            // Rare: once when the zone is first learned, and when the host's zone changes.
            SiteLock::of($site)->hold(static fn () => $cache->storeApacheZone($zone));
        }
        if ($cache !== null && $path === Tick::PATH) {
            // Before the wake-up below, so a refused tick does nothing.
            return (new Tick($site, $cache))->answer(self::server('REQUEST_METHOD'), self::server('QUERY_STRING'));
        }
        if (str_starts_with($path, SiteAssets::PREFIX)) {
            // Before migrating and the wake-up: the bundle belongs to the release, not to Content.
            return SiteAssets::of($site)->answer($path, self::server('QUERY_STRING'));
        }
        if ($path === SnapshotEndpoint::PATH) {
            // Before migrating too: a backup must work while the Content is behind the release.
            return (new SnapshotEndpoint($site))->answer(Request::fromGlobals($path, $site->config()->trustedProxies));
        }
        if (str_starts_with($path, BackupEndpoint::PREFIX)) {
            return (new BackupEndpoint($site))->answer(Request::fromGlobals($path, $site->config()->trustedProxies));
        }
        // Migrating comes first, because behind the format every due Change set is a format-mismatch.
        if (!Migrate::caughtUp($site)) {
            return self::whileMigrating($site, $path);
        }
        if ($cache?->wakeUpHasPassed() === true) {
            // The wake-up: `.htaccess` stopped serving the cache, so this request applies what is due.
            (DueRun::of($site))();
        }
        self::bringSearchUp($site);
        if (str_starts_with($path, Preview::PREFIX)) {
            return Preview::land($site, self::server('REQUEST_METHOD'), substr($path, strlen(Preview::PREFIX)));
        }
        if (str_starts_with($path, PanelApi::PREFIX)) {
            [$api, $request] = [new PanelApi($site), Request::fromGlobals($path, $site->config()->trustedProxies)];
            $file = $api->file($request);
            if (is_string($file)) {
                // A document opens in the tab, since whoever looks at it here wants to read it.
                header('Cache-Control: private, no-store');
                Serve::send($file);

                return null;
            }

            return $file ?? $api->answer($request);
        }
        if (OAuth::handles($path)) {
            return (new OAuth($site))->answer(Request::fromGlobals($path, $site->config()->trustedProxies));
        }
        if (str_starts_with($path, EditorModules::PREFIX)) {
            return (new PanelApi($site))->editorModule(Request::fromGlobals($path, $site->config()->trustedProxies));
        }
        if ($path === '/panel/kit/') {
            return (new PanelApi($site))->kit(Request::fromGlobals($path, $site->config()->trustedProxies));
        }
        if ($path === '/panel' || str_starts_with($path, PanelBundle::PREFIX)) {
            return PanelBundle::packaged()->answer($path, strtolower(self::server('HTTP_HOST')), static fn (): ?string => Titles::ofSite($site));
        }
        $editCookie = self::cookie(EditButton::COOKIE);
        if (str_starts_with($path, EditButton::PREFIX)) {
            return (new EditButton($site))->answer(self::server('REQUEST_METHOD'), $path, $editCookie, $_POST['zurueck'] ?? null);
        }
        $previewCookie = self::cookie(Preview::COOKIE);
        if ($path === Server::PATH) {
            if ($previewCookie !== '') {
                return [403, json_encode(['error' => 'In der Vorschau ist der MCP-Zugang aus.'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), ['Content-Type' => 'application/json'] + Preview::HEADERS];
            }

            return (new Server($site))->answer(Request::fromGlobals($path, $site->config()->trustedProxies));
        }
        if (preg_match(self::MEDIA, $path, $media) === 1) {
            // The web server hands out the current version itself, and PHP hears of the others.
            $current = Library::of($site)->insteadOf($media[1], $media[2]);
            if ($current !== null) {
                return [302, self::statusPage('Found'), ['Location' => $current]];
            }
        }
        if (preg_match(self::DOCUMENT, $path, $media) === 1) {
            $library = Library::of($site);
            $current = $library->insteadOf($media[1], "$media[2].pdf");
            if ($current !== null) {
                return [302, self::statusPage('Found'), ['Location' => $current]];
            }
            $file = $library->holds($media[1]) ? $library->stored($media[1], "$media[2].pdf") : null;
            if ($file !== null) {
                // Apache serves it itself. This is for a host without `.htaccess`.
                header('Content-Disposition: attachment');
                Serve::send($file);

                return null;
            }
        }
        $page = static fn (Renderer $renderer, ?Outcome $outcome = null): array => self::page($site, $path, $renderer, $cache, $outcome);
        if ($previewCookie === '') {
            // A preview answers a post with 405 below, so only the live Site takes form posts, and only at a Page.
            $renderer = new Renderer($site);
            $outcome = self::server('REQUEST_METHOD') === 'POST' && str_ends_with($path, '/') && $renderer->has($path)
                ? Inbox::of($site)->receive($_POST, Request::fromGlobals($path, $site->config()->trustedProxies)->address, $path)
                : null;

            $answer = $page($renderer, $outcome);

            return $editCookie === '' ? $answer : (new EditButton($site))->on($answer, self::server('REQUEST_METHOD'), $path, $editCookie, $renderer);
        }
        $preview = Preview::open($site, $previewCookie);
        if ($preview === null) {
            // The link ended since this browser opened it: the live Site, and the cookie goes.
            [$status, $body, $headers] = $page(new Renderer($site));

            return [$status, $body, $headers + ['Set-Cookie' => Preview::cleared()]];
        }

        return $preview->answer(self::server('REQUEST_METHOD'), $page);
    }

    /**
     * The search index of a release that just went live still is that of the Schema before, which may hold a Field
     * the search leaves out now. The build takes most of a Publish, so no visitor waits for it, and only one
     * request at a time builds.
     */
    private static function bringSearchUp(SiteFiles $site): void
    {
        $index = new SearchIndex($site);
        if (!$index->isSeen()) {
            AfterTheAnswer::run(static function () use ($site, $index): void {
                if (!$index->isSeen() && !$index->isBeingBuilt()) {
                    Publish::of($site, $site->schema())->holdIfFree(static fn () => null);
                }
            }, 'the search index did not follow the new release');
        }
    }

    /**
     * The Page at $path, a part of its list or its Feed, as $renderer renders it, a redirect, or the page for a path with no Page. Only
     * an anonymous GET is stored in the HTML cache, so a request with a preview cookie never is, and
     * neither is a Page with a form, which no one but this visitor may get: its token is fresh, and
     * after a post it shows what the visitor sent.
     *
     * @param ?Outcome $outcome what became of this request's form post
     * @return array{int, string, array<string, string>}
     */
    private static function page(SiteFiles $site, string $path, Renderer $renderer, ?HtmlCache $cache, ?Outcome $outcome = null): array
    {
        $query = self::server('QUERY_STRING');
        $withQuery = static fn (string $location): string => OldAddresses::withQuery($location, $query);
        $missing = static fn (bool $gone): string => self::missing($site, $path, $renderer, $cache, $gone);

        if ($path === '/sitemap.xml') {
            return [200, $renderer->sitemap(), ['Content-Type' => 'application/xml; charset=utf-8']];
        }
        $old = $renderer->redirectQuery($path, $query);
        if ($old !== null) {
            return self::redirected($old, static fn (string $location): string => $location, $missing);
        }
        if (!str_ends_with($path, '/') && (Feed::split($path) === null || !$renderer->has($path))) {
            // Straight to where the slash path leads, so an old URL without its slash is one hop too.
            return $renderer->has("$path/")
                ? self::redirected([301, "$path/"], $withQuery, $missing)
                : self::redirected($renderer->redirect("$path/"), $withQuery, $missing);
        }

        if ($cache !== null && self::isAnonymousGet($query)) {
            $rendered = self::stored($site, $path, $renderer, $cache);
        } else {
            if ($cache?->isStale() === true) {
                Publish::of($site, $site->schema())->onceCaughtUp(static fn () => null);
            }
            $rendered = $renderer->render($path, outcome: $outcome);
        }

        if ($rendered !== null) {
            return [$outcome?->httpStatus() ?? 200, $rendered->html, ($rendered->hasForm ? ['Cache-Control' => 'no-store'] : []) + Feed::headers($path)];
        }
        return self::redirected($renderer->redirect($path), $withQuery, $missing);
    }

    /** The Page at $path, rendered and stored in the HTML cache, once for all who ask for it at the same time. Null when there is none. */
    private static function stored(SiteFiles $site, string $path, Renderer $renderer, HtmlCache $cache): ?Rendered
    {
        $isNew = $cache->cached($path) === null;

        // Under the lock, so a Publish cannot let go of this Page between our read and our store.
        return Publish::of($site, $site->schema())->onceCaughtUp(static function () use ($cache, $renderer, $path, $isNew): ?Rendered {
            $html = $isNew ? $cache->cached($path) : null;
            if ($html !== null) {
                // Another visitor's request rendered it while this one waited for the lock.
                return new Rendered($html, false, []);
            }
            $dates = $renderer->dates();
            $rendered = $renderer->render($path, $dates);
            if ($rendered !== null) {
                $cache->store($path, $rendered, $dates->nextBoundary());
            }

            return $rendered;
        });
    }

    /**
     * What a visitor sees at $path, which serves no Page: the Site's own Page for that, or Leporello's.
     * The Page comes from the HTML cache whatever the request is, since scanners ask for hundreds of paths
     * that never were, and one whose template fails must not make each of them a 500.
     */
    private static function missing(SiteFiles $site, string $path, Renderer $renderer, ?HtmlCache $cache, bool $gone): string
    {
        $page = $renderer->missingPage($path);
        if ($page === null) {
            return $renderer->missing($path, $gone);
        }
        try {
            $html = $cache === null || self::cookie(Preview::COOKIE) !== ''
                ? $renderer->render($page)?->html
                : ($cache->isStale() ? null : $cache->cached($page)) ?? self::stored($site, $page, $renderer, $cache)?->html;
        } catch (\Throwable $e) {
            error_log("Leporello: the Page for a missing path failed: $e");
            $html = null;
        }

        return $html ?? $renderer->missing($path, $gone);
    }

    /**
     * @param array{301|302, string}|array{404|410, null}|null $redirect status and `Location`, or null for none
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
     * What a visitor gets while the Content is behind this release's format: the cached page, which
     * the release before rendered, or a 503 to come back shortly.
     *
     * @return array{int, string, array<string, string>}
     */
    private static function whileMigrating(SiteFiles $site, string $path): array
    {
        $html = self::isAnonymousGet(self::server('QUERY_STRING')) ? HtmlCache::of($site)?->cached($path) : null;

        return $html === null ? [503, self::statusPage('Service Unavailable'), ['Retry-After' => '5']] : [200, $html, Feed::headers($path)];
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

    private static function cookie(string $name): string
    {
        $value = $_COOKIE[$name] ?? '';

        return is_string($value) ? $value : '';
    }

    /** Whether a refresh deleted the cached file while Apache was serving it to this visitor. */
    private static function isCacheGone(): bool
    {
        return self::server(Htaccess::CACHE_GONE_VARIABLE) !== '';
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
