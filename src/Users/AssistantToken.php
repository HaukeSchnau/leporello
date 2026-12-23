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

    /** Whether OAuth issued it, to a client such as Claude or ChatGPT. Only such a token expires. */
    public function isConnection(): bool
    {
        return $this->expiresAt !== null;
    }

    /**
     * What the panel shows; never the hash. A `blocked` token works again once its account is enabled,
     * an `expired` or `revoked` one never does.
     *
     * @param ?string $runsOutAt when a connection ends unless its client renews it first; null for a personal token
     * @param bool $blocked whether the token's account is disabled
     * @return array{id: string, name: string, kind: 'connection'|'personal', state: 'active'|'blocked'|'expired'|'revoked', publish: bool, createdAt: string, expiresAt: ?string, lastUsedAt: ?string, revokedAt: ?string}
     */
    public function toJson(?string $lastUsedAt, ?string $runsOutAt, bool $blocked): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'kind' => $this->isConnection() ? 'connection' : 'personal',
            'state' => match (true) {
                $this->revokedAt !== null => 'revoked',
                // Both sides are UTC in one format, so they compare as text.
                $runsOutAt !== null && $runsOutAt <= gmdate('Y-m-d\TH:i:s\Z') => 'expired',
                $blocked => 'blocked',
                default => 'active',
            },
            'publish' => $this->publish,
            'createdAt' => $this->createdAt,
            'expiresAt' => $runsOutAt,
            'lastUsedAt' => $lastUsedAt,
            'revokedAt' => $this->revokedAt,
        ];
    }
}
