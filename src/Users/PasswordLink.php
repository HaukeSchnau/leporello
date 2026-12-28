<?php

declare(strict_types=1);

namespace Leporello\Users;

use Leporello\TestHooks;

/**
 * A one-time link that sets an account's password: the one an admin hands a new person, or the one
 * a reset mails. The person gets the token once, inside the link's URL fragment; the account's file
 * keeps only its SHA-256 and when it expires.
 */
final readonly class PasswordLink
{
    private function __construct(
        public string $token,
        public string $expiresAt,
    ) {}

    public static function mint(int $seconds): self
    {
        return new self(
            rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='),
            gmdate('Y-m-d\TH:i:s\Z', TestHooks::time() + $seconds),
        );
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /** Whether $stored, from an account's file, is an open link with the hash $hash. */
    public static function opens(mixed $stored, string $hash): bool
    {
        return $stored instanceof \stdClass && is_string($stored->hash ?? null) && is_string($stored->expiresAt ?? null)
            && hash_equals($stored->hash, $hash)
            && strtotime($stored->expiresAt) > TestHooks::time();
    }

    /** Until when the link $stored, from an account's file, is or was open: null once it is used or voided. */
    public static function expiry(mixed $stored): ?string
    {
        return $stored instanceof \stdClass && is_string($stored->expiresAt ?? null) ? $stored->expiresAt : null;
    }

    /** @return array{hash: string, expiresAt: string} what the account's file keeps */
    public function stored(): array
    {
        return ['hash' => self::hash($this->token), 'expiresAt' => $this->expiresAt];
    }

    /** @return array{token: string, expiresAt: string} what the admin gets, once */
    public function toJson(): array
    {
        return ['token' => $this->token, 'expiresAt' => $this->expiresAt];
    }
}
