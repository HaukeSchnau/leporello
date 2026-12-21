<?php

declare(strict_types=1);

namespace Leporello\Users;

/** The credential the nightly backup and `leporello pull` send to the snapshot endpoint. It opens nothing else. */
final readonly class SnapshotToken
{
    public function __construct(
        public string $id,
        public string $name,
        public string $createdAt,
        public ?string $revokedAt,
    ) {}

    /** @return array{id: string, name: string, createdAt: string, lastUsedAt: ?string, revokedAt: ?string} what an admin sees; never the hash */
    public function toJson(?string $lastUsedAt): array
    {
        return ['id' => $this->id, 'name' => $this->name, 'createdAt' => $this->createdAt, 'lastUsedAt' => $lastUsedAt, 'revokedAt' => $this->revokedAt];
    }
}
