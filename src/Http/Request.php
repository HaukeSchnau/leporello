<?php

declare(strict_types=1);

namespace Leporello\Http;

/** The parts of the current request the panel's API and the MCP endpoint read. */
final readonly class Request
{
    /**
     * Larger bodies are refused unread. An autosave sends every change of an editing Change set, and
     * a long article's rich text runs to hundreds of kilobytes of ProseMirror JSON.
     */
    private const int MAX_BODY_BYTES = 1048576;

    /**
     * @param string $path the URL path, still percent-encoded
     * @param string $query the query string, still percent-encoded
     * @param array<string, string> $headers by lower-case name
     * @param array<string, string> $cookies
     * @param string $address the client's IP address: the peer's, unless the peer is a trusted proxy
     * @param ?string $body null when it is over MAX_BODY_BYTES
     * @param string $server where this server answered, as a socket URL such as `tcp://203.0.113.7:80`
     */
    public function __construct(
        public string $method,
        public string $path,
        public string $query,
        private array $headers,
        private array $cookies,
        public string $address,
        public ?string $body,
        public string $server,
    ) {}

    /** @param list<string> $trustedProxies the peers whose `X-Forwarded-For` names the client */
    public static function fromGlobals(string $path, array $trustedProxies): self
    {
        $headers = [];
        foreach ($_SERVER as $name => $value) {
            if (is_string($value) && preg_match('/\A(?:HTTP_|(?=CONTENT_(?:TYPE|LENGTH)\z))(.+)\z/', (string) $name, $match) === 1) {
                $headers[strtolower(str_replace('_', '-', $match[1]))] = $value;
            }
        }
        // Apache with PHP-FPM drops this header. `.htaccess` passes it on, and Apache prefixes the copy after the rewrite.
        $redirected = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? null;
        if (!isset($headers['authorization']) && is_string($redirected) && $redirected !== '') {
            $headers['authorization'] = $redirected;
        }
        $cookies = [];
        foreach ($_COOKIE as $name => $value) {
            if (is_string($value)) {
                $cookies[(string) $name] = $value;
            }
        }
        $body = file_get_contents('php://input', length: self::MAX_BODY_BYTES + 1);

        return new self(
            method: is_string($_SERVER['REQUEST_METHOD'] ?? null) ? $_SERVER['REQUEST_METHOD'] : 'GET',
            path: $path,
            query: is_string($_SERVER['QUERY_STRING'] ?? null) ? $_SERVER['QUERY_STRING'] : '',
            headers: $headers,
            cookies: $cookies,
            address: self::client(is_string($_SERVER['REMOTE_ADDR'] ?? null) ? $_SERVER['REMOTE_ADDR'] : '', $headers['x-forwarded-for'] ?? '', $trustedProxies),
            body: is_string($body) && strlen($body) <= self::MAX_BODY_BYTES ? $body : null,
            server: self::server(),
        );
    }

    /**
     * The client behind the trusted proxies: walking `X-Forwarded-For` from its end, each trusted
     * proxy names the hop before it, and the first address no trusted proxy is the client. Anything
     * further left is the client's own to forge.
     *
     * @param list<string> $trustedProxies
     */
    private static function client(string $peer, string $forwardedFor, array $trustedProxies): string
    {
        $client = $peer;
        $hops = array_reverse(array_map(trim(...), explode(',', $forwardedFor)));
        foreach ($hops as $hop) {
            if (!in_array($client, $trustedProxies, true) || filter_var($hop, FILTER_VALIDATE_IP) === false) {
                break;
            }
            $client = $hop;
        }

        return $client;
    }

    private static function server(): string
    {
        $address = is_string($_SERVER['SERVER_ADDR'] ?? null) ? $_SERVER['SERVER_ADDR'] : '127.0.0.1';
        $port = is_scalar($_SERVER['SERVER_PORT'] ?? null) ? (int) $_SERVER['SERVER_PORT'] : 80;
        $tls = is_string($_SERVER['HTTPS'] ?? null) && $_SERVER['HTTPS'] !== '' && strtolower($_SERVER['HTTPS']) !== 'off';

        return sprintf('%s://%s:%d', $tls ? 'ssl' : 'tcp', str_contains($address, ':') ? "[$address]" : $address, $port);
    }

    public function header(string $name): string
    {
        return $this->headers[strtolower($name)] ?? '';
    }

    public function cookie(string $name): string
    {
        return $this->cookies[$name] ?? '';
    }
}
