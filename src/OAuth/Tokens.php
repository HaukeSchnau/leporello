<?php

declare(strict_types=1);

namespace Leporello\OAuth;

/** What the token endpoint gives a client: an Assistant token, a refresh token, and the scope the token's publish switch grants. */
final readonly class Tokens
{
    public function __construct(
        public string $accessToken,
        public string $refreshToken,
        public bool $publish,
    ) {}

    /** @return array{access_token: string, token_type: string, expires_in: int, refresh_token: string, scope: string} the token endpoint's answer (RFC 6749, section 5.1) */
    public function toJson(): array
    {
        return [
            'access_token' => $this->accessToken,
            'token_type' => 'Bearer',
            'expires_in' => Grants::ACCESS_SECONDS,
            'refresh_token' => $this->refreshToken,
            'scope' => $this->publish ? 'propose publish' : 'propose',
        ];
    }
}
