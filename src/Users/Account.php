<?php

declare(strict_types=1);

namespace Leporello\Users;

/** Someone who logs in to the panel: an `admin` of the agency or an `editor` of the client. */
final readonly class Account
{
    /** @param 'admin'|'editor' $role */
    public function __construct(
        public string $id,
        public string $email,
        public string $role,
    ) {}

    /** What colleagues see of the person: the part of the address before the @. */
    public function displayName(): string
    {
        return explode('@', $this->email, 2)[0];
    }

    /** @return array{id: string, email: string, role: string} what the API and the CLI show; never the hash */
    public function toJson(): array
    {
        return ['id' => $this->id, 'email' => $this->email, 'role' => $this->role];
    }
}
