<?php

declare(strict_types=1);

namespace Leporello\Users;

/** A passkey an account registered: the authenticator's credential and the public key that checks it. */
final readonly class Passkey
{
    /**
     * @param string $id the credential ID, base64url
     * @param string $publicKey PEM
     * @param string $rpId the host it was registered for
     */
    public function __construct(
        public string $id,
        public string $publicKey,
        public string $rpId,
        public int $signCount,
        public string $createdAt,
        public ?string $lastUsedAt,
    ) {}

    public static function fromStored(mixed $stored): ?self
    {
        if (
            !$stored instanceof \stdClass || !is_string($stored->id ?? null) || !is_string($stored->publicKey ?? null) || !is_string($stored->rpId ?? null)
            || !is_int($stored->signCount ?? null) || !is_string($stored->createdAt ?? null)
        ) {
            return null;
        }

        return new self($stored->id, $stored->publicKey, $stored->rpId, $stored->signCount, $stored->createdAt, is_string($stored->lastUsedAt ?? null) ? $stored->lastUsedAt : null);
    }

    /** @return array{id: string, publicKey: string, rpId: string, signCount: int, createdAt: string, lastUsedAt: ?string} */
    public function stored(): array
    {
        return ['id' => $this->id, 'publicKey' => $this->publicKey, 'rpId' => $this->rpId, 'signCount' => $this->signCount, 'createdAt' => $this->createdAt, 'lastUsedAt' => $this->lastUsedAt];
    }

    /** @return array{id: string, host: string, createdAt: string, lastUsedAt: ?string} what the panel lists */
    public function toJson(): array
    {
        return ['id' => $this->id, 'host' => $this->rpId, 'createdAt' => $this->createdAt, 'lastUsedAt' => $this->lastUsedAt];
    }
}
