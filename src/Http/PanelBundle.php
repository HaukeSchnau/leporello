<?php

declare(strict_types=1);

namespace Leporello\Http;

use Leporello\Content\Ids;

/**
 * The prebuilt panel under `/panel/`: its `index.html` and the hashed files in `assets/`. CI builds
 * the bundle into `panel/dist/` of the package, so a host serves it without running Node. Only a
 * name from one strict pattern reaches the disk.
 */
final readonly class PanelBundle
{
    public const string PREFIX = '/panel/';

    private const array TYPES = [
        'js' => 'text/javascript; charset=utf-8',
        'css' => 'text/css; charset=utf-8',
        'woff2' => 'font/woff2',
    ];

    public function __construct(private string $dist) {}

    /** The bundle that CI builds into the package, next to `src/`. */
    public static function packaged(): self
    {
        return new self(dirname(__DIR__, 2) . '/panel/dist');
    }

    /**
     * @param string $path the URL path, at or below `/panel`
     * @param string $host the Site's allowlisted host the browser asked, with its port
     * @param \Closure(): ?string $siteName what the Site is called, for the browser's tab until the panel says more there
     * @return array{int, string, array<string, string>} status, body and headers
     */
    public function answer(string $path, string $host, \Closure $siteName): array
    {
        if ($path === rtrim(self::PREFIX, '/')) {
            return [301, '', ['Location' => self::PREFIX]];
        }
        if ($path === self::PREFIX) {
            $html = @file_get_contents("$this->dist/index.html");

            return $html === false ? self::missing() : [200, str_replace('<title>Leporello</title>', '<title>' . htmlspecialchars($siteName() ?? (string) preg_replace('/:\d+\z/', '', $host)) . '</title>', $html), [
                'Content-Type' => 'text/html; charset=utf-8',
                // The page names the hashed assets of this release, so it is fetched again every time.
                'Cache-Control' => 'no-cache',
                // A frame shows nothing but previews of Pages and Proposals, whose own policy lets no script run: neither a
                // template's `<meta http-equiv="refresh">` nor a link leads it to a page that has scripts.
                'Content-Security-Policy' => "default-src 'self'; frame-src $host/panel/api/pages/ $host/panel/api/drafts/ $host/panel/api/proposals/; img-src 'self' data:; frame-ancestors 'none'; base-uri 'none'; form-action 'none'",
                'Referrer-Policy' => 'same-origin',
                'X-Content-Type-Options' => 'nosniff',
            ]];
        }
        // The review URL an Assistant hands out (ProposeChange::REVIEW_PATH). The panel routes by the hash,
        // which stays while a person logs in first.
        if (preg_match('~\A/panel/vorschlaege/(cs_' . Ids::ULID . ')/?\z~', $path, $match) === 1) {
            return [302, '', ['Location' => self::PREFIX . "#/vorschlaege/$match[1]"]];
        }
        if (preg_match('~\A/panel/assets/([A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*)\.(js|css|woff2)\z~', $path, $match) !== 1) {
            return self::missing();
        }
        $bytes = @file_get_contents("$this->dist/assets/$match[1].$match[2]");

        return $bytes === false ? self::missing() : [200, $bytes, [
            'Content-Type' => self::TYPES[$match[2]],
            // Vite puts a hash of the content in every asset name, so a name never changes its bytes.
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ]];
    }

    /** @return array{int, string, array<string, string>} */
    private static function missing(): array
    {
        return [404, "<!doctype html>\n<meta charset=\"utf-8\">\n<title>Not Found</title>\n<h1>Not Found</h1>\n", []];
    }
}
