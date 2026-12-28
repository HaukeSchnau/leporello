<?php

declare(strict_types=1);

namespace Leporello\Render;

/**
 * The addresses a Site had before it ran on Leporello, and where each leads now: what
 * `site/redirects.php` returns. The Change log knows every URL a Page had here (Redirects), and
 * nothing of the time before.
 *
 * A key is an address from the first slash on, as the old Site printed it: `/ueber-uns`, a file such as
 * `/wp-content/uploads/plan.pdf`, or an address with a query, `/?p=1003`. A slash at its end makes no
 * difference. Its value is a Page ID, with a `?query` or `#anchor` if need be, a media ID, a path or an https URL.
 *
 * @phpstan-type OldAddress array{path: string, query: array<array-key, string>, to: string}
 */
final readonly class OldAddresses
{
    /** What Leporello answers itself, before it looks for a Page: these prefixes and the sitemap. */
    private const string TAKEN = '~\A/(?:(?:_leporello|\.well-known|assets|mcp|panel)/|sitemap\.xml/\z)~';

    private const string TARGET = '~\A(?!.*[\x00-\x1f\x7f])(?:pg_[0-9A-HJKMNP-TV-Z]{26}(?:\?[^\s#]+)?(?:#[^\s#]+)?|md_[0-9A-HJKMNP-TV-Z]{26}|/(?!/)[^\s\\\\]*|https?://[^\s/\\\\]+[^\s\\\\]*)\z~';

    /** @param array<string, list<OldAddress>> $byPath in the order of the file */
    private function __construct(private array $byPath) {}

    /**
     * The addresses $rules holds. One with a problem is left out, so a slip in one line never takes the others down.
     *
     * @return array{self, list<array{path: string, message: string}>} the addresses, and the problems by their key
     */
    public static function parse(mixed $rules): array
    {
        if (!is_array($rules)) {
            return [new self([]), [['path' => '', 'message' => 'site/redirects.php must return an array of old addresses and where they lead']]];
        }
        $byPath = [];
        $problems = [];
        $seen = [];
        foreach ($rules as $from => $to) {
            $from = (string) $from;
            $address = self::address($from, $to);
            if (is_array($address)) {
                // By key, since an older website may have thousands of addresses at one path, such as /?p=1003.
                $query = $address['query'];
                ksort($query, SORT_STRING);
                $key = $address['path'] . serialize($query);
                if (isset($seen[$key])) {
                    $address = 'is there twice: a slash at the end and the order of the parameters make no difference';
                }
                $seen[$key] = true;
            }
            if (is_string($address)) {
                $problems[] = ['path' => $from, 'message' => $address];
            } else {
                $byPath[$address['path']][] = $address;
            }
        }

        return [new self($byPath), $problems];
    }

    /**
     * Where the address leads whose path is $path and whose parameters are all in $query, or null. The
     * first in the file that fits wins, and one without a query fits only when $query is empty.
     *
     * @param array<array-key, string> $query from parameters()
     * @return OldAddress|null
     */
    public function at(string $path, array $query = []): ?array
    {
        foreach ($this->byPath[self::path($path)] ?? [] as $address) {
            $given = array_filter($address['query'], static fn (string $value, int|string $name): bool => ($query[$name] ?? null) === $value, ARRAY_FILTER_USE_BOTH);
            if (($address['query'] === []) === ($query === []) && $given === $address['query']) {
                return $address;
            }
        }

        return null;
    }

    /** @return list<OldAddress> */
    public function all(): array
    {
        return array_merge(...array_values($this->byPath));
    }

    /** Whether Leporello itself answers at $path, which ends in a slash. */
    public static function isTaken(string $path): bool
    {
        return preg_match(self::TAKEN, $path) === 1;
    }

    /** $location with $query added, before its `#anchor`. */
    public static function withQuery(string $location, string $query): string
    {
        [$url, $anchor] = explode('#', $location, 2) + [1 => ''];

        return $url . ($query === '' ? '' : (str_contains($url, '?') ? '&' : '?') . $query) . ($anchor === '' ? '' : "#$anchor");
    }

    /**
     * The parameters of a query string by name. Not parse_str(), which reads `a.b` as `a_b`, so no rule made
     * from it would match what a browser sends. `?print` counts as `?print=`.
     *
     * @return array<array-key, string> PHP makes a name of digits a number
     */
    public static function parameters(string $query): array
    {
        $parameters = [];
        foreach (array_filter(explode('&', $query), static fn (string $pair): bool => $pair !== '') as $pair) {
            [$name, $value] = explode('=', $pair, 2) + [1 => ''];
            $parameters[urldecode($name)] = urldecode($value);
        }

        return $parameters;
    }

    /**
     * $query without the parameters $names has, the others as they are written.
     *
     * @param array<array-key, string> $names
     */
    public static function without(string $query, array $names): string
    {
        return implode('&', array_filter(explode('&', $query), static fn (string $pair): bool => array_diff_key(self::parameters($pair), $names) !== []));
    }

    /** @return OldAddress|string the address, or its problem */
    private static function address(string $from, mixed $to): array|string
    {
        if (preg_match('~\A/(?!/)[^\s#\\\\]*\z~', $from) !== 1) {
            return 'must be an address from its first slash on, without host, space or #, such as /ueber-uns or /?p=1003';
        }
        [$path, $query] = explode('?', $from, 2) + [1 => ''];
        $path = self::path($path);
        if (preg_match('~[\x00-\x1f\x7f\\\\]|/\.{0,2}/~', $path) === 1 || !mb_check_encoding($path, 'UTF-8')) {
            return 'has an empty segment, a . or .. segment or a control character';
        }
        if (self::isTaken($path)) {
            return 'is an address Leporello answers itself';
        }
        $parameters = self::parameters($query);
        if (($query !== '' && $parameters === []) || preg_grep('/\A\z|\[/', array_map(strval(...), array_keys($parameters))) !== []) {
            return 'has a query that is not made of plain name=value pairs';
        }
        if (!is_string($to) || preg_match(self::TARGET, $to) !== 1) {
            return 'must lead to a Page ID, a media ID, a path that starts with a slash or an https URL';
        }

        return ['path' => $path, 'query' => $parameters, 'to' => $to];
    }

    /** $path decoded and with its slash at the end, as addresses are compared. */
    private static function path(string $path): string
    {
        $path = rtrim(rawurldecode($path), '/');

        return "$path/";
    }
}
