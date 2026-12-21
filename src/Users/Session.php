<?php

declare(strict_types=1);

namespace Leporello\Users;

final readonly class Session
{
    /** @param int $expiresAt Unix seconds */
    public function __construct(
        public string $accountId,
        public string $csrf,
        public int $expiresAt,
        public Stage $stage,
    ) {}

    /** Whether $token, from the request's CSRF header, is this session's token. */
    public function allowsWrite(string $token): bool
    {
        return hash_equals($this->csrf, $token);
    }
}
