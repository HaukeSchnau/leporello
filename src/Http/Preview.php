<?php

declare(strict_types=1);

namespace Leporello\Http;

use Leporello\Changes\EditingChangeSets;
use Leporello\Changes\FieldChange;
use Leporello\Changes\PreviewLink;
use Leporello\Changes\PreviewLinks;
use Leporello\Changes\Publish;
use Leporello\Render\Renderer;
use Leporello\Render\UrlState;
use Leporello\Render\UrlTree;
use Leporello\SiteFiles;
use Leporello\TestHooks;

/**
 * The Site as a preview link shows it. Opening `/_leporello/vorschau/<token>` puts the token in a
 * cookie and sends the visitor to the Page the Change set changes. From then on every Page that
 * visitor opens renders with the set applied, under a banner, so links and the menu stay inside the
 * preview. A Page the set touches shows at its address though it isn't public, since whoever shares the
 * link wants it seen. Each request opens the link again, so one that expires, is revoked, or whose set went
 * live or was discarded stops at once.
 *
 * A preview is only ever answered by PHP: neither `.htaccess` nor Front serves or stores the HTML
 * cache for a request with a cookie. Every answer is `private, no-store` and `noindex`, and nothing
 * but GET and HEAD gets through, so forms send nothing. Front keeps the MCP endpoint closed to it.
 */
final readonly class Preview
{
    public const string PREFIX = '/_leporello/vorschau/';
    public const string COOKIE = 'leporello_preview';
    public const string BANNER = 'Vorschau, noch nicht veröffentlicht';

    /** The path after PREFIX that ends the preview in this browser. */
    private const string END = 'ende';

    /** @var array<string, string> */
    public const array HEADERS = [
        'Cache-Control' => 'private, no-store',
        'X-Robots-Tag' => 'noindex',
        // The token never leaves in a Referer, from the landing or from a Page's outbound links.
        'Referrer-Policy' => 'no-referrer',
    ];

    private function __construct(
        private PreviewLink $link,
        private Renderer $renderer,
        private ?string $landing,
    ) {}

    /** @return array{id: string, createdAt: string, expiresAt: string, url: ?string} a link as the panel shows it, with its address */
    public static function linked(SiteFiles $site, PreviewLink $link): array
    {
        return $link->toJson() + ['url' => $link->token === null ? null : $site->config()->origin() . self::PREFIX . $link->token];
    }

    /** The preview the token opens, while its link lives. */
    public static function open(SiteFiles $site, string $secret): ?self
    {
        $found = PreviewLinks::of($site)->open($secret);
        if ($found === null) {
            return null;
        }
        [$link, $set] = $found;
        $schema = $site->schema();
        $live = UrlState::pagesIn($site->content, $schema->translationLanguages());
        $publish = Publish::of($site, $schema);
        // With what its author wrote about the files the Page shows, as it goes online.
        $page = $link->record ?? $set->record();
        $set = $link->record !== null ? $set : (new EditingChangeSets($site->content, $schema, $publish))->linked($set->author, (string) $page) ?? $set;
        $tree = UrlTree::of($site, $publish->previewAll($live, $set->changes), array_map(static fn (FieldChange $change): string => $change->page, $set->changes));

        return new self($link, new Renderer($site, $tree, $publish->media()->library($set->changes)), $page === null ? null : $tree->href($page, $schema->sourceLanguage()));
    }

    /**
     * The answer at PREFIX: a living link sets the cookie and goes to its Page, `ende` clears the
     * cookie and goes home, and any other token is not found.
     *
     * @return array{int, string, array<string, string>}
     */
    public static function land(SiteFiles $site, string $method, string $token): array
    {
        if ($method !== 'GET' && $method !== 'HEAD') {
            return self::refused();
        }
        if ($token === self::END) {
            return [303, '', ['Location' => '/', 'Set-Cookie' => self::cookie('', 0)] + self::HEADERS];
        }
        $preview = self::open($site, $token);
        if ($preview === null) {
            return [404, self::page('Dieser Vorschau-Link gilt nicht mehr', 'Er ist abgelaufen oder wurde zurückgezogen, oder die Änderungen sind inzwischen veröffentlicht.'), ['Set-Cookie' => self::cookie('', 0)] + self::HEADERS];
        }

        return [303, '', [
            'Location' => $preview->landing ?? '/',
            'Set-Cookie' => self::cookie($token, $preview->link->expiresAt - TestHooks::time()),
        ] + self::HEADERS];
    }

    /**
     * What Front answers for a Page in the preview: $page's answer with the set applied, under the banner.
     *
     * @param \Closure(Renderer): array{int, string, array<string, string>} $page Front's answer for the path, rendered by the given Renderer
     * @return array{int, string, array<string, string>}
     */
    public function answer(string $method, \Closure $page): array
    {
        if ($method !== 'GET' && $method !== 'HEAD') {
            return self::refused();
        }
        [$status, $body, $headers] = $page($this->renderer);

        return [$status, isset($headers['Content-Type']) ? $body : self::withBanner($body), self::HEADERS + $headers];
    }

    /** The Set-Cookie header that removes a preview cookie a link left after it ended. */
    public static function cleared(): string
    {
        return self::cookie('', 0);
    }

    /** @return array{int, string, array<string, string>} */
    private static function refused(): array
    {
        return [405, self::page('In der Vorschau lässt sich nichts abschicken', 'Die Vorschau zeigt die Website nur an.'), ['Allow' => 'GET, HEAD'] + self::HEADERS];
    }

    /** The banner goes last in the body, where a fixed bar covers nothing once a spacer makes room for it. */
    private static function withBanner(string $html): string
    {
        $banner = '<div role="status" style="position:fixed;left:0;right:0;bottom:0;z-index:2147483647;display:flex;flex-wrap:wrap;gap:4px 16px;justify-content:center;align-items:center;padding:10px 16px;background:#18191b;color:#fff;font:15px/1.4 system-ui,sans-serif">'
            . self::BANNER
            . ' <a href="' . self::PREFIX . self::END . '" style="color:inherit">Vorschau beenden</a></div>'
            . '<div aria-hidden="true" style="height:64px"></div>';

        return self::beforeTheEnd($html, $banner);
    }

    /** $html with $element as the last in its body. */
    public static function beforeTheEnd(string $html, string $element): string
    {
        foreach (['</body>', '</html>'] as $end) {
            $at = strripos($html, $end);
            if ($at !== false) {
                return substr($html, 0, $at) . $element . substr($html, $at);
            }
        }

        return $html . $element;
    }

    private static function cookie(string $token, int $maxAge): string
    {
        return self::COOKIE . "=$token; Path=/; Max-Age=" . max(0, $maxAge) . '; Secure; HttpOnly; SameSite=Lax';
    }

    private static function page(string $title, string $text): string
    {
        return "<!doctype html>\n<html lang=\"de\">\n<meta charset=\"utf-8\">\n<title>$title</title>\n<h1>$title</h1>\n<p>$text</p>\n<p><a href=\"/\">Zur Website</a></p>\n</html>\n";
    }
}
