<?php

declare(strict_types=1);

namespace Leporello\Users;

/**
 * A personal token an Assistant sends to the MCP endpoint on behalf of one account. It proposes
 * changes; only with `publish` switched on may it also publish its own Proposals. A token that
 * OAuth issued expires, and its refresh token renews it.
 */
final readonly class AssistantToken
{
    public function __construct(
        public string $id,
        public string $accountId,
        public string $name,
        public bool $publish,
        public string $createdAt,
        public ?string $revokedAt,
        public ?string $expiresAt = null,
    ) {}

    /** Who a Change set by this token names as its author, and who the log names as approving its own publish. */
    public function author(): string
    {
        return "mcp:$this->id";
    }

    /** @return array{id: string, name: string, publish: bool, createdAt: string, lastUsedAt: ?string, revokedAt: ?string} what the panel shows; never the hash */
    public function toJson(?string $lastUsedAt): array
    {
        return ['id' => $this->id, 'name' => $this->name, 'publish' => $this->publish, 'createdAt' => $this->createdAt, 'lastUsedAt' => $lastUsedAt, 'revokedAt' => $this->revokedAt];
    }
}
