<?php

declare(strict_types=1);

namespace Leporello\Users;

use Leporello\SiteFiles;
use Leporello\TestHooks;

/**
 * The one second-factor gate. The panel's login and the OAuth consent screen both ask it where a
 * correct password leads, and both check codes through it, so neither grants anything the other
 * would refuse.
 */
final readonly class SecondFactor
{
    private function __construct(
        private SiteFiles $site,
        private Accounts $accounts,
    ) {}

    public static function of(SiteFiles $site): self
    {
        return new self($site, Accounts::of($site));
    }

    public function afterPassword(Account $account): Stage
    {
        return $this->accounts->secondFactors($account->id)->afterPassword($account);
    }

    /** @return list<'totp'|'passkey'> */
    public function methods(Account $account): array
    {
        return $this->accounts->secondFactors($account->id)->methods();
    }

    /**
     * Whether $code is the account's TOTP code now, on counters of the account's own: a wrong code
     * counts there, and only a right code clears them.
     *
     * @param bool $confirm whether the code confirms a secret being enrolled, rather than one in use
     * @throws TooManyFailures
     */
    public function code(Account $account, string $code, string $address, bool $confirm = false): bool
    {
        $accounts = $this->accounts;

        return Throttle::secondFactors($this->site)->attempt(
            $account->id,
            $address,
            static fn (): ?Account => $accounts->useTotp($account->id, $code, TestHooks::time(), $confirm) ? $account : null,
        ) !== null;
    }
}
