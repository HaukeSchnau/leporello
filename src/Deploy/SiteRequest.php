<?php

declare(strict_types=1);

namespace Leporello\Deploy;

use Leporello\SiteFiles;
use Leporello\TestHooks;

/** A request from the Site's repository to the live Site at its origin, the canonical host over HTTPS, as a Deploy and the nightly backup make it. */
final class SiteRequest
{
    /**
     * Follows no redirect, so a token in $headers goes nowhere but the Site.
     *
     * @param list<string> $headers
     * @param bool $here whether the Site runs on this machine. Then the request goes to the web server here,
     *     which also works before the domain leads to it, and to the origin when nothing listens here.
     * @return array{int, array<string, string>, string} status, headers by lower-case name, body; status 0 when the Site could not be reached
     */
    public static function send(SiteFiles $site, string $method, string $path, array $headers = [], string $body = '', bool $here = false): array
    {
        $config = $site->config();
        $host = $config->hosts[0];
        $address = TestHooks::siteAddress();
        $http = ['http' => [
            'method' => $method,
            'header' => [...$headers, "Host: $host", 'Content-Length: ' . strlen($body)],
            'content' => $body,
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => 30,
        ]];
        $stream = false;
        if ($address === null && $here) {
            // The certificate may still be the old server's to renew, and nobody sits between this machine and itself.
            $stream = @fopen("https://127.0.0.1$path", 'r', false, stream_context_create($http + ['ssl' => ['peer_name' => $host, 'verify_peer' => false, 'verify_peer_name' => false]]));
        }
        $stream = $stream ?: @fopen($address === null ? $config->origin() . $path : "http://$address$path", 'r', false, stream_context_create($http));
        if ($stream === false) {
            return [0, [], ''];
        }
        $head = stream_get_meta_data($stream)['wrapper_data'] ?? [];
        $answer = (string) stream_get_contents($stream);
        fclose($stream);
        $status = 0;
        $named = [];
        foreach (is_array($head) ? $head : [] as $line) {
            if (!is_string($line)) {
                continue;
            }
            if (preg_match('~\AHTTP/\S+ (\d{3})~', $line, $match) === 1) {
                $status = (int) $match[1];
            } elseif (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $named[strtolower(trim($name))] = trim($value);
            }
        }

        return [$status, $named, $answer];
    }
}
