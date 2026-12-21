<?php

declare(strict_types=1);

namespace Leporello\Users;

/** What an account proves itself with besides its password. The TOTP secret never leaves the account's file. */
final readonly class SecondFactors
{
    /** @param list<Passkey> $passkeys */
    public function __construct(
        public bool $totp,
        public array $passkeys,
    ) {}

    /**
     * The stage a correct password reaches. An admin always needs a second factor, and enrolls one
     * first when there is none. Anyone with TOTP is asked for a code; an editor's passkey is a way to
     * log in without the password, not a step after it.
     */
    public function afterPassword(Account $account): Stage
    {
        return match (true) {
            $this->totp || ($account->role === 'admin' && $this->passkeys !== []) => Stage::SecondFactor,
            $account->role === 'admin' => Stage::Enrol,
            default => Stage::Full,
        };
    }

    /** @return list<'totp'|'passkey'> how the account can finish a login its password started */
    public function methods(): array
    {
        return [...($this->totp ? ['totp'] : []), ...($this->passkeys === [] ? [] : ['passkey'])];
    }

    /** @return array{totp: bool, passkeys: list<array{id: string, host: string, createdAt: string, lastUsedAt: ?string}>} */
    public function toJson(): array
    {
        return ['totp' => $this->totp, 'passkeys' => array_map(static fn (Passkey $passkey): array => $passkey->toJson(), $this->passkeys)];
    }
}
