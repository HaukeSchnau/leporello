<?php

declare(strict_types=1);

namespace Leporello\Users;

final readonly class Session
{
    /**
     * @param int $expiresAt Unix seconds
     * @param ?string $passwordMark which password the account had as the session began (Accounts::behind()), null in one from before 0.2.0
     */
    public function __construct(
        public string $accountId,
        public string $csrf,
        public int $expiresAt,
        public Stage $stage,
        public ?string $passwordMark = null,
    ) {}

    /** Whether $token, from the request's CSRF header, is this session's token. */
    public function allowsWrite(string $token): bool
    {
        return hash_equals($this->csrf, $token);
    }
}
