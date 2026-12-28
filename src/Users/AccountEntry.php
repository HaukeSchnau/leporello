<?php

declare(strict_types=1);

namespace Leporello\Users;

/** An account as an admin manages it: with its status, whatever that is. */
final readonly class AccountEntry
{
    /**
     * @param 'invited'|'active'|'disabled' $status
     * @param ?array{at: string, by: string} $recovered when an admin last recovered it, and that admin's ID
     */
    public function __construct(
        public Account $account,
        public string $status,
        public ?string $createdAt,
        public ?array $recovered = null,
    ) {}

    /** @return array{id: string, email: string, role: string, name: ?string, displayName: string, status: string, createdAt: ?string} never a hash or a link */
    public function toJson(): array
    {
        return [...$this->account->toJson(), 'status' => $this->status, 'createdAt' => $this->createdAt];
    }
}
