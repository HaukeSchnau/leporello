<?php

declare(strict_types=1);

namespace Leporello\Render;

/**
 * A Feed: a Page in a second format, for a program such as a calendar or a feed reader. The file
 * `site/templates/termine.ics.php` beside `termine.php` gives every Page of that Template one, at the
 * Page's URL with the format for its last slash: `/termine.ics` for `/termine/`. The home Page, whose URL is
 * `/`, has `/index.ics`.
 */
final class Feed
{
    /** @var array<string, string> the formats, and what each is sent as */
    public const array TYPES = [
        'ics' => 'text/calendar; charset=utf-8',
        'xml' => 'application/xml; charset=utf-8',
        'json' => 'application/json',
        'txt' => 'text/plain; charset=utf-8',
    ];

    /** The URL of the Feed in $format of the Page at $url. */
    public static function at(string $url, string $format): string
    {
        return ($url === '/' ? '/index' : rtrim($url, '/')) . ".$format";
    }

    /** @return array{string, string}|null the URL of the Page whose Feed would be at $path, and the format; null for a path no Feed has */
    public static function split(string $path): ?array
    {
        $format = pathinfo($path, PATHINFO_EXTENSION);
        $url = $path === "/index.$format" ? '/' : substr($path, 0, -strlen($format) - 1) . '/';

        return isset(self::TYPES[$format]) && self::at($url, $format) === $path ? [$url, $format] : null;
    }

    /** Whether a request for the Feed in $format of the Page at $url gets it: `/index.ics` is the home Page's, and `/sitemap.xml` the Site's own. */
    public static function isReachable(string $url, string $format): bool
    {
        $at = self::at($url, $format);

        return $at !== '/sitemap.xml' && self::split($at) === [$url, $format];
    }

    /** @return array{'Content-Type'?: string} the header that says what the answer at $path is; empty for HTML, which needs none */
    public static function headers(string $path): array
    {
        $format = self::split($path)[1] ?? null;

        return $format === null ? [] : ['Content-Type' => self::TYPES[$format]];
    }
}
