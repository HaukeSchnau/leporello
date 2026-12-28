<?php

declare(strict_types=1);

namespace Leporello\Users;

/** Someone who logs in to the panel: an `admin` of the agency, an `editor` of the client, or someone who works in the Site's `areas` alone. Access says what each may change. */
final readonly class Account
{
    /**
     * @param 'admin'|'editor'|'areas' $role
     * @param ?string $name what the person calls themselves, null while they never said
     */
    public function __construct(
        public string $id,
        public string $email,
        public string $role,
        public ?string $name = null,
    ) {}

    /** What colleagues see of the person: their name, or else the part of the address before the @. */
    public function displayName(): string
    {
        return $this->name ?? explode('@', $this->email, 2)[0];
    }

    /** @return array{id: string, email: string, role: string, name: ?string, displayName: string} what the API and the CLI show; never the hash */
    public function toJson(): array
    {
        return ['id' => $this->id, 'email' => $this->email, 'role' => $this->role, 'name' => $this->name, 'displayName' => $this->displayName()];
    }
}
