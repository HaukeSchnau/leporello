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
     * @param string $address the peer's IP address: no forwarded header counts while no proxy is trusted
     * @param ?string $body null when it is over MAX_BODY_BYTES
     * @param bool $secure whether the request came over HTTPS
     */
    public function __construct(
        public string $method,
        public string $path,
        public string $query,
        private array $headers,
        private array $cookies,
        public string $address,
        public ?string $body,
        public bool $secure = false,
    ) {}

    public static function fromGlobals(string $path): self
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
            address: is_string($_SERVER['REMOTE_ADDR'] ?? null) ? $_SERVER['REMOTE_ADDR'] : '',
            body: is_string($body) && strlen($body) <= self::MAX_BODY_BYTES ? $body : null,
            secure: is_string($_SERVER['HTTPS'] ?? null) && $_SERVER['HTTPS'] !== '' && strtolower($_SERVER['HTTPS']) !== 'off',
        );
    }

    public function header(string $name): string
    {
        return $this->headers[strtolower($name)] ?? '';
    }

    /**
     * The Site's own origin as this request reached it, such as `https://backstube-moewe.de`. The
     * front controller refuses a Host the Site does not allow before anything reads this.
     */
    public function origin(): string
    {
        return ($this->secure ? 'https' : 'http') . '://' . strtolower($this->header('Host'));
    }

    public function cookie(string $name): string
    {
        return $this->cookies[$name] ?? '';
    }
}
