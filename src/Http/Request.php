<?php

declare(strict_types=1);

namespace Leporello\Http;

/** The parts of the current request the panel's API and the MCP endpoint read. */
final readonly class Request
{
    /**
     * Larger bodies are refused unread. An autosave sends every change of an editing Change set, and
     * a long article's rich text runs to hundreds of kilobytes of ProseMirror JSON, before and after.
     */
    private const int MAX_BODY_BYTES = 2 * 1048576;

    /** An uploaded file may be larger: the panel sends a photo the browser shrank to 3200 px, which stays well under this. */
    public const int MAX_FILE_BYTES = 16 * 1048576;

    /**
     * @param string $path the URL path, still percent-encoded
     * @param string $query the query string, still percent-encoded
     * @param array<string, string> $headers by lower-case name
     * @param array<string, string> $cookies
     * @param string $address the client's IP address: the peer's, unless the peer is a trusted proxy
     * @param ?string $body null when it is over MAX_BODY_BYTES
     * @param ?string $file the body as an uploaded file: null when it is over MAX_FILE_BYTES
     * @param string $server where this server answered, as a socket URL such as `tcp://203.0.113.7:80`
     * @param bool $https whether the client used HTTPS: to this server, or to a trusted proxy that says so
     */
    public function __construct(
        public string $method,
        public string $path,
        public string $query,
        private array $headers,
        private array $cookies,
        public string $address,
        public ?string $body,
        public ?string $file,
        public string $server,
        private bool $https,
    ) {}

    /** @param list<string> $trustedProxies the peers whose `X-Forwarded-For` and `X-Forwarded-Proto` count */
    public static function fromGlobals(string $path, array $trustedProxies): self
    {
        $headers = [];
        foreach ($_SERVER as $name => $value) {
            if (is_string($value) && preg_match('/\A(?:HTTP_|(?=CONTENT_(?:TYPE|LENGTH)\z))(.+)\z/', (string) $name, $match) === 1) {
                $headers[strtolower(str_replace('_', '-', $match[1]))] = $value;
            }
        }
        // Apache drops this header. `.htaccess` passes it on, and Apache prefixes the copy where the host redirects to PHP once more.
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
        $input = file_get_contents('php://input', length: self::MAX_FILE_BYTES + 1);
        $file = is_string($input) && strlen($input) <= self::MAX_FILE_BYTES ? $input : null;
        $peer = is_string($_SERVER['REMOTE_ADDR'] ?? null) ? $_SERVER['REMOTE_ADDR'] : '';
        $server = self::server();
        // A proxy that ends TLS talks to PHP in plain HTTP, so only a trusted one can say the client used HTTPS.
        $forwardedProto = strtolower(trim(explode(',', $headers['x-forwarded-proto'] ?? '')[0]));

        return new self(
            method: is_string($_SERVER['REQUEST_METHOD'] ?? null) ? $_SERVER['REQUEST_METHOD'] : 'GET',
            path: $path,
            query: is_string($_SERVER['QUERY_STRING'] ?? null) ? $_SERVER['QUERY_STRING'] : '',
            headers: $headers,
            cookies: $cookies,
            address: self::client($peer, $headers['x-forwarded-for'] ?? '', $trustedProxies),
            body: $file !== null && strlen($file) <= self::MAX_BODY_BYTES ? $file : null,
            file: $file,
            server: $server,
            https: str_starts_with($server, 'ssl://') || (in_array($peer, $trustedProxies, true) && $forwardedProto === 'https'),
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

    /**
     * The Site's own origin as this request reached it, such as `https://backstube-moewe.de`. The
     * front controller refuses a Host the Site does not allow before anything reads this. It follows
     * the request rather than the config's canonical host, because an OAuth client checks that the
     * issuer is the host it asked.
     */
    public function origin(): string
    {
        return ($this->https ? 'https' : 'http') . '://' . strtolower($this->header('Host'));
    }

    public function cookie(string $name): string
    {
        return $this->cookies[$name] ?? '';
    }

    /**
     * The token in `Authorization: Bearer`, or in `X-Api-Key` where a host drops that header.
     *
     * @return array{bool, string} whether the request presented any credential, and the token it presented
     */
    public function credential(): array
    {
        $authorization = $this->header('Authorization');
        if ($authorization !== '') {
            return [true, preg_match('/\ABearer +(\S+)\z/i', $authorization, $match) === 1 ? $match[1] : ''];
        }
        $key = $this->header('X-Api-Key');

        return [$key !== '', $key];
    }
}
