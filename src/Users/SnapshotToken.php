<?php

declare(strict_types=1);

namespace Leporello\Users;

/**
 * The credential `leporello pull` and a backup over SFTP send to the snapshot endpoint, or, with a public key,
 * the one a backup over HTTPS sends to the backup endpoint. Each opens its own endpoint and nothing else.
 */
final readonly class SnapshotToken
{
    public function __construct(
        public string $id,
        public string $name,
        public string $createdAt,
        public ?string $revokedAt,
        public ?string $publicKey = null,
    ) {}

    /** @return array{id: string, name: string, createdAt: string, lastUsedAt: ?string, revokedAt: ?string, publicKey?: string} what an admin sees; never the hash */
    public function toJson(?string $lastUsedAt): array
    {
        return ['id' => $this->id, 'name' => $this->name, 'createdAt' => $this->createdAt, 'lastUsedAt' => $lastUsedAt, 'revokedAt' => $this->revokedAt]
            + ($this->publicKey === null ? [] : ['publicKey' => $this->publicKey]);
    }
}
