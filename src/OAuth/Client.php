<?php

declare(strict_types=1);

namespace Leporello\OAuth;

/**
 * An OAuth client as its Client ID Metadata Document describes it: Claude or ChatGPT. Its ID is the
 * document's URL, so its host is the one fact about it that the client does not assert itself.
 */
final readonly class Client
{
    /** @param list<string> $redirectUris */
    private function __construct(
        public string $id,
        public string $host,
        public ?string $name,
        private array $redirectUris,
    ) {}

    /** The client a document describes, or null when it describes another or one this server cannot serve. */
    public static function fromDocument(string $id, mixed $document): ?self
    {
        if (!is_array($document) || ($document['client_id'] ?? null) !== $id) {
            return null;
        }
        $redirectUris = $document['redirect_uris'] ?? null;
        if (!is_array($redirectUris) || $redirectUris === [] || !array_is_list($redirectUris) || array_filter($redirectUris, is_string(...)) !== $redirectUris) {
            return null;
        }
        // Only public clients with PKCE: ChatGPT asks for private_key_jwt but lists none too.
        $methods = $document['token_endpoint_auth_methods_supported'] ?? [];
        if (($document['token_endpoint_auth_method'] ?? null) !== 'none' && !(is_array($methods) && in_array('none', $methods, true))) {
            return null;
        }
        $name = $document['client_name'] ?? null;

        return new self($id, (string) parse_url($id, PHP_URL_HOST), is_string($name) && trim($name) !== '' ? mb_substr(trim($name), 0, 60) : null, $redirectUris);
    }

    /**
     * Whether the document lists $uri. A loopback redirect matches whatever its port, because a native
     * client such as Claude Code picks a free port at run time (RFC 8252, section 7.3).
     */
    public function allowsRedirect(string $uri): bool
    {
        if (in_array($uri, $this->redirectUris, true)) {
            return true;
        }
        $withoutPort = static fn (string $uri): ?string => preg_match('~\A(http://(?:localhost|127\.0\.0\.1|\[::1\]))(?::\d{1,5})?(/.*)?\z~', $uri, $match) === 1
            ? $match[1] . ($match[2] ?? '')
            : null;
        $loopback = $withoutPort($uri);

        return $loopback !== null && in_array($loopback, array_map($withoutPort, $this->redirectUris), true);
    }

    /** What the panel calls the Assistant token this client gets: the host first, since the name is the client's own claim. */
    public function tokenName(): string
    {
        return $this->name === null ? $this->host : "$this->host ($this->name)";
    }
}
