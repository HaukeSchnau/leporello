<?php

declare(strict_types=1);

namespace Leporello\Http;

use Leporello\Design\ScreenUnits;
use Leporello\SiteFiles;

/**
 * The Site's CSS bundle, its fonts, pictures and scripts, and the search client, under `/assets/`,
 * from the `build/assets/` that CI built into the live release. Only a name from one strict pattern
 * reaches the disk: a stem, the hash of the bytes and an extension the build writes.
 *
 * On a webspace, a name the live release lacks comes from a release a Deploy kept. A page rendered
 * just before a switch, from the cache or still in a visitor's browser, links the release before's
 * stylesheet, and the name's hash says the bytes are the same whichever release has them.
 */
final readonly class SiteAssets
{
    public const string PREFIX = '/assets/';

    /** Each file type the build writes into `build/assets/`, with the type it is served as. */
    public const array TYPES = [
        'css' => 'text/css; charset=utf-8',
        'js' => 'text/javascript; charset=utf-8',
        'woff2' => 'font/woff2',
        'woff' => 'font/woff',
        'svg' => 'image/svg+xml',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
        'webp' => 'image/webp',
    ];

    /** @param list<string> $folders where to look, the live release's first */
    private function __construct(private array $folders) {}

    public static function of(SiteFiles $site): self
    {
        $kept = $site->webspace === null ? [] : glob("$site->webspace/releases/*/build/assets", GLOB_ONLYDIR | GLOB_NOSORT);
        // A folder whose upload has not finished may hold a file cut short.
        $kept = array_filter($kept ?: [], static fn (string $folder): bool => !str_contains($folder, '.part/'));
        rsort($kept, SORT_STRING);

        return new self(array_values(array_unique(["$site->code/build/assets", ...$kept])));
    }

    /**
     * @param string $path the URL path, below `/assets/`
     * @param string $query ScreenUnits::query() for a stylesheet as the panel's preview needs it
     * @return array{int, string, array<string, string>} status, body and headers
     */
    public function answer(string $path, string $query = ''): array
    {
        $types = implode('|', array_keys(self::TYPES));
        if (preg_match("~\\A/assets/([A-Za-z0-9_-]+\\.[0-9a-f]{16}\\.($types))\\z~", $path, $match) !== 1) {
            return self::missing();
        }
        $bytes = false;
        foreach ($this->folders as $folder) {
            if (($bytes = @file_get_contents("$folder/$match[1]")) !== false) {
                break;
            }
        }

        if ($bytes !== false && $match[2] === 'css' && ScreenUnits::isAskedBy($query)) {
            // The query names what turns the bytes into these, so only the one of this release may be kept for good.
            $kept = $query === ScreenUnits::query() ? ['Cache-Control' => 'public, max-age=31536000, immutable'] : [];

            return [200, ScreenUnits::css($bytes), ['Content-Type' => self::TYPES['css'], 'X-Content-Type-Options' => 'nosniff'] + $kept];
        }

        return $bytes === false ? self::missing() : [200, $bytes, [
            'Content-Type' => self::TYPES[$match[2]],
            // The name holds a hash of the bytes, so a name never changes what it serves.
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
