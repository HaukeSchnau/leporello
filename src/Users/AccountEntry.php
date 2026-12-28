<?php

declare(strict_types=1);

namespace Leporello\Users;

/** An account as an admin manages it: with its status, whatever that is. */
final readonly class AccountEntry
{
    /**
     * @param 'invited'|'active'|'disabled' $status
     * @param ?string $linkExpiresAt until when the link an admin made is or was open, null once it is used or voided
     * @param bool $enrolling whether it has a password and still needs the second factor an admin must have
     * @param ?array{at: string, by: string} $recovered when an admin last recovered it, and that admin's ID
     * @param bool $wasIn whether its person ever set a password
     */
    public function __construct(
        public Account $account,
        public string $status,
        public ?string $createdAt,
        public ?string $linkExpiresAt,
        public bool $enrolling,
        public ?array $recovered,
        public bool $wasIn,
    ) {}

    /** @return array{id: string, email: string, role: string, name: ?string, displayName: string, status: string, createdAt: ?string, linkExpiresAt: ?string, enrolling: bool, wasIn: bool} never a hash or a link */
    public function toJson(): array
    {
        return [...$this->account->toJson(), 'status' => $this->status, 'createdAt' => $this->createdAt, 'linkExpiresAt' => $this->linkExpiresAt, 'enrolling' => $this->enrolling, 'wasIn' => $this->wasIn];
    }
}
