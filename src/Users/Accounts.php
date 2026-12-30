<?php

declare(strict_types=1);

namespace Leporello\Users;

use Leporello\AtomicFiles;
use Leporello\Content\Ids;
use Leporello\Json;
use Leporello\Mail\Message;
use Leporello\SiteFiles;
use Leporello\TestHooks;

/**
 * The accounts in `storage/accounts/`, one file per account named by its `us_` ID, never by an
 * address. The first admin needs the one-time setup secret, which `storage/setup.json` keeps as a
 * hash until it is used. Every later account starts without a password: an admin creates it and
 * hands its person a one-time password link, whose hash the account's file keeps until it is used.
 *
 * An account is `invited` until its person sets a password, then `active`, and `disabled` from the
 * moment an admin disables it until an admin enables it again. One an admin recovered is `invited` again.
 */
final readonly class Accounts
{
    public const int NAME_LENGTH = 80;

    private const int MIN_PASSWORD_BYTES = 12;

    /** bcrypt reads no further, so a longer password would match on its first 72 bytes alone. */
    private const int MAX_PASSWORD_BYTES = 72;

    /** An invitation waits in a pigeonhole over the holidays, and opens an account that is still empty. */
    public const int INVITE_SECONDS = 30 * 86400;

    /** A new password for an account in use: over a break of two weeks, and no longer than that. */
    public const int PASSWORD_SECONDS = 14 * 86400;

    /** Whoever lost their phone waits for the link, and it opens an account in use without anything else. */
    public const int RECOVER_SECONDS = 72 * 3600;

    /** A console keeps the link it printed where others may read it. */
    public const int CONSOLE_SECONDS = 72 * 3600;

    /** A reset link waits in a mailbox that someone else may read later, so it lasts only for the reset. */
    public const int RESET_SECONDS = 30 * 60;

    /**
     * Hashes of random passwords, made with the same algorithm and cost as real ones. An unknown
     * address is checked against one, so it takes as long as a wrong password.
     */
    private const string DUMMY_ARGON2ID = '$argon2id$v=19$m=19456,t=2,p=1$YVhZZWFoejlvcmYwV1BCYw$7AacA15qDO63urJeLkf79xiJ7PKI5B4e7mCkQ6eF2es';
    private const string DUMMY_BCRYPT = '$2y$12$2ZXDYkn3MvgZvWt4Qu51IuqrIM.zq8KizWMakxU8JrFwL.pY6cQvW';

    private const array WITHOUT_FACTORS = ['totp' => null, 'passkeys' => []];

    private string $setupFile;

    private function __construct(
        private string $folder,
        private AtomicFiles $files,
    ) {
        $this->setupFile = dirname($folder) . '/setup.json';
    }

    public static function of(SiteFiles $site): self
    {
        return new self($site->storage('accounts'), new AtomicFiles($site->storage('tmp')));
    }

    /** The form an address is stored, looked up and counted in. */
    public static function normalize(string $email): string
    {
        return strtolower(trim($email));
    }

    /**
     * A fresh setup secret, which replaces one that was never used. Only its hash is kept.
     *
     * @throws AccountError once the first admin exists
     */
    public function mintSetupSecret(): string
    {
        return $this->locked(function (): string {
            $this->refuseOnceAnAdminExists();
            $secret = self::randomToken();
            $this->files->replace($this->setupFile, Json::encode(['secretHash' => hash('sha256', $secret)]));

            return $secret;
        });
    }

    /**
     * Uses up the setup secret: its hash is deleted with the account's creation.
     *
     * @throws AccountError for bad input or a wrong or used-up secret
     */
    public function createFirstAdmin(string $secret, string $email, string $password): Account
    {
        $email = self::address($email);
        self::refuseBadPassword($password);

        return $this->locked(function () use ($secret, $email, $password): Account {
            $stored = @file_get_contents($this->setupFile);
            $setup = is_string($stored) ? Json::decode($stored) : null;
            $hash = $setup instanceof \stdClass ? ($setup->secretHash ?? null) : null;
            if (!is_string($hash) || !hash_equals($hash, hash('sha256', $secret))) {
                throw new AccountError('The setup secret is wrong. Mint one with leporello setup:secret.');
            }
            $account = new Account(Ids::new('us'), $email, 'admin');
            $this->write((object) [
                'id' => $account->id,
                'email' => $email,
                'role' => $account->role,
                'passwordHash' => password_hash($password, ...self::algorithm()),
                'createdAt' => TestHooks::now(),
                'disabledAt' => null,
                'passwordLink' => null,
            ]);
            unlink($this->setupFile);

            return $account;
        });
    }

    /**
     * A new account, without a password until its person uses the link.
     *
     * @param 'admin'|'editor'|'areas' $role
     * @param ?string $name what the admin calls the person, until they say it themselves
     * @param int $seconds how long the link lasts
     * @return array{AccountEntry, PasswordLink}
     * @throws AccountError when the address is no address or already has an account
     */
    public function invite(string $email, string $role, ?string $name = null, int $seconds = self::INVITE_SECONDS): array
    {
        $email = self::address($email);

        return $this->locked(function () use ($email, $role, $name, $seconds): array {
            foreach ($this->all() as $record) {
                if ($record->email === $email) {
                    throw new AccountTaken('This address already has an account.');
                }
            }
            $link = PasswordLink::mint($seconds);
            $record = (object) [
                'id' => Ids::new('us'),
                'email' => $email,
                'role' => $role,
                'name' => $name,
                'passwordHash' => null,
                'createdAt' => TestHooks::now(),
                'disabledAt' => null,
                'passwordLink' => $link->stored(),
            ];
            $this->write($record);

            return [self::entry($record), $link];
        });
    }

    /** @return list<AccountEntry> every account, oldest first */
    public function list(): array
    {
        $entries = array_map(self::entry(...), iterator_to_array($this->all(), false));
        usort($entries, static fn (AccountEntry $a, AccountEntry $b): int => strcmp($a->account->id, $b->account->id));

        return $entries;
    }

    /**
     * Disables the account and voids its open password links. Its sessions are the caller's to end.
     *
     * @return ?AccountEntry null when there is no such account
     * @throws AccountError when nobody else is left to look after the accounts
     */
    public function disable(string $id): ?AccountEntry
    {
        return $this->change($id, function (\stdClass $record): \stdClass {
            $this->refuseWithoutAdmin($record);

            return (object) [...(array) $record, 'disabledAt' => $record->disabledAt ?? TestHooks::now(), 'passwordLink' => null, 'resetLink' => null];
        });
    }

    /** @return ?AccountEntry null when there is no such account */
    public function enable(string $id): ?AccountEntry
    {
        return $this->change($id, static fn (\stdClass $record): \stdClass => (object) [...(array) $record, 'disabledAt' => null]);
    }

    /**
     * @param 'admin'|'editor'|'areas' $role
     * @return ?AccountEntry null when there is no such account
     * @throws AccountError when nobody else is left to look after the accounts
     */
    public function changeRole(string $id, string $role): ?AccountEntry
    {
        return $this->change($id, function (\stdClass $record) use ($role): \stdClass {
            if ($role !== 'admin') {
                $this->refuseWithoutAdmin($record);
            }

            return (object) [...(array) $record, 'role' => $role];
        });
    }

    /**
     * A new password link for the account, which voids the ones before. Until it is used, the old
     * password keeps working.
     *
     * @param ?int $seconds how long it lasts, null for as long as what it opens allows
     * @return ?array{AccountEntry, PasswordLink} null when there is no such account
     * @throws AccountError for a disabled account
     */
    public function newLink(string $id, ?int $seconds = null): ?array
    {
        $link = null;
        $entry = $this->change($id, static function (\stdClass $record) use (&$link, $seconds): \stdClass {
            $link = PasswordLink::mint($seconds ?? match (self::status($record)) {
                'disabled' => throw new AccountError('A disabled account gets no password link. Enable it first.'),
                'active' => self::PASSWORD_SECONDS,
                'invited' => isset($record->recovered) ? self::RECOVER_SECONDS : self::INVITE_SECONDS,
            });

            return (object) [...(array) $record, 'passwordLink' => $link->stored(), 'resetLink' => null];
        });

        return $entry === null || $link === null ? null : [$entry, $link];
    }

    /**
     * Voids the password link an admin made. What the account has stays as it is.
     *
     * @return ?AccountEntry null when there is no such account
     */
    public function endLink(string $id): ?AccountEntry
    {
        return $this->change($id, static fn (\stdClass $record): \stdClass => (object) [...(array) $record, 'passwordLink' => null]);
    }

    /**
     * Takes from the active account everything it logs in with, its password and its second factors, and
     * gives it a new password link, for a person whose phone is gone. From here on the link is the only way in.
     * Both go at once: with the factors gone and the password still good, whoever knows the password could
     * set up a second factor of their own. Its sessions are the caller's to end.
     *
     * @param string $by the ID of the admin who does it, which the account keeps for the others to see
     * @return ?array{AccountEntry, PasswordLink} null when there is no such account
     * @throws AccountError for an account that is not active, or when nobody else is left to look after the accounts
     */
    public function recover(string $id, string $by): ?array
    {
        $link = PasswordLink::mint(self::RECOVER_SECONDS);
        $entry = $this->change($id, function (\stdClass $record) use ($link, $by): \stdClass {
            if (self::status($record) !== 'active') {
                throw new AccountError('Only an active account has something to recover.');
            }
            $this->refuseWithoutAdmin($record);

            return (object) [...(array) $record, ...self::WITHOUT_FACTORS, 'passwordHash' => null, 'passwordLink' => $link->stored(), 'resetLink' => null, 'recovered' => (object) ['at' => TestHooks::now(), 'by' => $by]];
        });

        return $entry === null ? null : [$entry, $link];
    }

    /**
     * A reset link for the active account with the address $email, which voids the reset link before.
     * Anyone may ask for one, so it leaves a link an admin made open. A disabled or invited account
     * and an unknown address get none, and the caller answers the same either way.
     *
     * @return ?array{Account, PasswordLink}
     */
    public function resetLink(string $email): ?array
    {
        $email = self::normalize($email);

        return $this->locked(function () use ($email): ?array {
            foreach ($this->all() as $record) {
                if ($record->email === $email && self::status($record) === 'active') {
                    $link = PasswordLink::mint(self::RESET_SECONDS);
                    $this->write((object) [...(array) $record, 'resetLink' => $link->stored()]);

                    return [self::account($record), $link];
                }
            }

            return null;
        });
    }

    /**
     * Sets the active account's password to $password when $current is its password, and voids its
     * open links. Its sessions are the caller's to end.
     *
     * @return ?Account null when $current is not the password
     * @throws AccountError for a new password outside the rules
     */
    public function changePassword(string $id, string $current, string $password): ?Account
    {
        self::refuseBadPassword($password);

        return $this->locked(function () use ($id, $current, $password): ?Account {
            $record = $this->record($id);
            if ($record === null || self::status($record) !== 'active' || !is_string($record->passwordHash) || strlen($current) > self::MAX_PASSWORD_BYTES || !password_verify($current, $record->passwordHash)) {
                return null;
            }
            $record = (object) [...(array) $record, 'passwordHash' => password_hash($password, ...self::algorithm()), 'passwordLink' => null, 'resetLink' => null];
            $this->write($record);

            return self::account($record);
        });
    }

    /** $name as an account holds it, null when it is empty, or false when it is no name: too long, or with a line break in it. */
    public static function readName(string $name): string|false|null
    {
        $name = trim($name);

        return $name === '' ? null : (mb_strlen($name) <= self::NAME_LENGTH && preg_match('/\A[^\p{C}]+\z/u', $name) === 1 ? $name : false);
    }

    /** Gives the active account another name, null for none. */
    public function rename(string $id, ?string $name): ?AccountEntry
    {
        return $this->change($id, static fn (\stdClass $record): \stdClass => (object) [...(array) $record, 'name' => $name]);
    }

    /** The account whose open link $token is, or null when no open link is: unknown, used, expired or voided. */
    public function linked(string $token): ?Account
    {
        $record = $this->recordOfLink($token);

        return $record === null ? null : self::account($record);
    }

    /**
     * Sets the password of the account whose open link $token is, and voids its links. An account without a
     * password has no second factor either: one that a request still under way added while an admin
     * recovered the account goes here.
     *
     * @param ?string $name what its person wants to be called, null to leave that as it is
     * @throws AccountError for a password outside the rules
     * @throws LinkInvalid when no open link is $token: unknown, used, expired or voided
     */
    public function setPassword(string $token, string $password, ?string $name = null): Account
    {
        self::refuseBadPassword($password);

        return $this->locked(function () use ($token, $password, $name): Account {
            $record = $this->recordOfLink($token) ?? throw new LinkInvalid('No open password link has this token.');
            $record = (object) [
                ...(array) $record,
                ...(self::status($record) === 'invited' ? self::WITHOUT_FACTORS : []),
                'passwordHash' => password_hash($password, ...self::algorithm()),
                'passwordLink' => null,
                'resetLink' => null,
                ...($name === null ? [] : ['name' => $name]),
            ];
            $this->write($record);

            return self::account($record);
        });
    }

    private function recordOfLink(string $token): ?\stdClass
    {
        $hash = PasswordLink::hash($token);
        foreach ($this->all() as $record) {
            if ((PasswordLink::opens($record->passwordLink ?? null, $hash) || PasswordLink::opens($record->resetLink ?? null, $hash)) && !is_string($record->disabledAt ?? null)) {
                return $record;
            }
        }

        return null;
    }

    /**
     * The account when $password is its password. Every failure takes one password check, so a
     * wrong password, an unknown address and an over-long password take the same time.
     */
    public function logIn(string $email, string $password): ?Account
    {
        $email = self::normalize($email);
        $found = null;
        foreach ($this->all() as $record) {
            if ($record->email === $email) {
                $found = $record;
            }
        }
        $hash = $found !== null && is_string($found->passwordHash ?? null) ? $found->passwordHash : self::dummyHash();
        // An over-long password is checked as the empty string, which never matches but costs the same.
        $verified = password_verify(strlen($password) <= self::MAX_PASSWORD_BYTES ? $password : '', $hash);

        return $verified && $found !== null && self::status($found) === 'active' ? self::account($found) : null;
    }

    /** The account by its ID whatever its status, as an admin manages it. */
    public function entryOf(string $id): ?AccountEntry
    {
        $record = $this->record($id);

        return $record === null ? null : self::entry($record);
    }

    /** The account by its ID while it is active; an invited or disabled account acts on nothing. */
    public function find(string $id): ?Account
    {
        $record = $this->record($id);

        return $record !== null && self::status($record) === 'active' ? self::account($record) : null;
    }

    /**
     * Whose session $session is, while the account is active and has the password it had as the session began. A login
     * with the old password may still be on its way as a new one ends every session there is.
     */
    public function behind(Session $session): ?Account
    {
        $account = $this->find($session->accountId);

        return $account !== null && in_array($session->passwordMark, [null, $account->passwordMark], true) ? $account : null;
    }

    public function secondFactors(string $id): SecondFactors
    {
        $record = $this->record($id);

        return $record === null ? new SecondFactors(false, []) : self::factorsOf($record);
    }

    /**
     * A new TOTP secret for the account, which counts once a code from it confirms it. A secret not
     * confirmed yet is replaced; a confirmed one stays until it is removed.
     *
     * @return ?string null when there is no such account
     * @throws AccountError when the account has a confirmed secret
     */
    public function startTotp(string $id): ?string
    {
        $secret = Totp::mintSecret();
        $started = $this->change($id, static function (\stdClass $record) use ($secret): \stdClass {
            if (self::factorsOf($record)->totp) {
                throw new AccountError('The account has TOTP already.');
            }

            return (object) [...(array) $record, 'totp' => ['secret' => $secret, 'confirmed' => false, 'lastStep' => null]];
        });

        return $started === null ? null : $secret;
    }

    /**
     * Whether $code is the account's TOTP code at $time, and uses it up: no code of that step or an
     * earlier one counts again. With $confirm, the code must come from a secret that is not confirmed
     * yet, and confirms it; without, from a confirmed one.
     */
    public function useTotp(string $id, string $code, int $time, bool $confirm): bool
    {
        return $this->locked(function () use ($id, $code, $time, $confirm): bool {
            $record = $this->record($id);
            $totp = $record->totp ?? null;
            if ($record === null || !$totp instanceof \stdClass || !is_string($totp->secret ?? null) || ($totp->confirmed ?? null) !== !$confirm) {
                return false;
            }
            $step = Totp::match($totp->secret, $code, $time, is_int($totp->lastStep ?? null) ? $totp->lastStep : null);
            if ($step === null) {
                return false;
            }
            $this->write((object) [...(array) $record, 'totp' => ['secret' => $totp->secret, 'confirmed' => true, 'lastStep' => $step]]);

            return true;
        });
    }

    /**
     * @return bool whether the account had TOTP
     * @throws AccountError when it is an admin's last second factor
     */
    public function removeTotp(string $id): bool
    {
        $had = false;
        $this->change($id, static function (\stdClass $record) use (&$had): \stdClass {
            $had = self::factorsOf($record)->totp;
            $changed = (object) [...(array) $record, 'totp' => null];
            self::refuseAdminWithoutFactor($record, $changed);

            return $changed;
        });

        return $had;
    }

    public function addPasskey(string $id, Passkey $passkey): void
    {
        $this->change($id, static fn (\stdClass $record): \stdClass => (object) [
            ...(array) $record,
            'passkeys' => [...array_map(static fn (Passkey $kept): array => $kept->stored(), self::factorsOf($record)->passkeys), $passkey->stored()],
        ]);
    }

    /** @return ?array{Account, Passkey} the active account that registered the passkey $credentialId, and the passkey */
    public function passkey(string $credentialId): ?array
    {
        foreach ($this->all() as $record) {
            foreach (self::factorsOf($record)->passkeys as $passkey) {
                if (hash_equals($passkey->id, $credentialId)) {
                    return self::status($record) === 'active' ? [self::account($record), $passkey] : null;
                }
            }
        }

        return null;
    }

    /** Records a login with the passkey, and the authenticator's new signature counter. */
    public function passkeyUsed(string $id, string $credentialId, int $signCount): void
    {
        $this->change($id, static fn (\stdClass $record): \stdClass => (object) [
            ...(array) $record,
            'passkeys' => array_map(
                static fn (Passkey $passkey): array => $passkey->id === $credentialId
                    ? [...$passkey->stored(), 'signCount' => $signCount, 'lastUsedAt' => TestHooks::now()]
                    : $passkey->stored(),
                self::factorsOf($record)->passkeys,
            ),
        ]);
    }

    /**
     * @return bool whether the account had the passkey
     * @throws AccountError when it is an admin's last second factor
     */
    public function removePasskey(string $id, string $credentialId): bool
    {
        $had = false;
        $this->change($id, static function (\stdClass $record) use ($credentialId, &$had): \stdClass {
            $passkeys = self::factorsOf($record)->passkeys;
            $kept = array_values(array_filter($passkeys, static fn (Passkey $passkey): bool => $passkey->id !== $credentialId));
            $had = count($kept) < count($passkeys);
            $changed = (object) [...(array) $record, 'passkeys' => array_map(static fn (Passkey $passkey): array => $passkey->stored(), $kept)];
            self::refuseAdminWithoutFactor($record, $changed);

            return $changed;
        });

        return $had;
    }

    private static function factorsOf(\stdClass $record): SecondFactors
    {
        $totp = $record->totp ?? null;
        $passkeys = is_array($record->passkeys ?? null) ? $record->passkeys : [];

        return new SecondFactors(
            $totp instanceof \stdClass && ($totp->confirmed ?? null) === true,
            array_values(array_filter(array_map(Passkey::fromStored(...), $passkeys))),
        );
    }

    /**
     * Before $record stops being an active admin. Asked under the accounts' lock, so of two admins who do it to each
     * other at once, the second is refused.
     *
     * @throws AccountError
     */
    private function refuseWithoutAdmin(\stdClass $record): void
    {
        $isAdmin = static fn (\stdClass $account): bool => $account->role === 'admin' && self::status($account) === 'active';
        if ($isAdmin($record) && array_filter(iterator_to_array($this->all(), false), static fn (\stdClass $other): bool => $other->id !== $record->id && $isAdmin($other)) === []) {
            throw new AccountError('The last admin stays one.');
        }
    }

    /**
     * An admin who had a second factor keeps one; one who never had one is still enrolling.
     *
     * @throws AccountError
     */
    private static function refuseAdminWithoutFactor(\stdClass $before, \stdClass $after): void
    {
        $was = self::factorsOf($before);
        $is = self::factorsOf($after);
        if ($before->role === 'admin' && ($was->totp || $was->passkeys !== []) && !$is->totp && $is->passkeys === []) {
            throw new AccountError('An admin keeps at least one second factor.');
        }
    }

    private function record(string $id): ?\stdClass
    {
        if (!Ids::isAccount($id)) {
            return null;
        }
        $bytes = @file_get_contents($this->file($id));
        $record = is_string($bytes) ? Json::decode($bytes) : null;

        return $record instanceof \stdClass ? $record : null;
    }

    /**
     * @param \Closure(\stdClass): \stdClass $change
     */
    private function change(string $id, \Closure $change): ?AccountEntry
    {
        return $this->locked(function () use ($id, $change): ?AccountEntry {
            $record = $this->record($id);
            if ($record === null) {
                return null;
            }
            $record = $change($record);
            $this->write($record);

            return self::entry($record);
        });
    }

    private function write(\stdClass $record): void
    {
        $id = $record->id ?? null;
        if (!is_string($id) || !Ids::isAccount($id)) {
            throw new \LogicException('An account needs its ID.');
        }
        $this->files->replace($this->file($id), Json::encode($record));
    }

    /** @return 'invited'|'active'|'disabled' */
    private static function status(\stdClass $record): string
    {
        return match (true) {
            is_string($record->disabledAt ?? null) => 'disabled',
            is_string($record->passwordHash ?? null) => 'active',
            default => 'invited',
        };
    }

    private static function entry(\stdClass $record): AccountEntry
    {
        $recovered = $record->recovered ?? null;
        $factors = self::factorsOf($record);

        return new AccountEntry(
            self::account($record),
            self::status($record),
            is_string($record->createdAt ?? null) ? $record->createdAt : null,
            PasswordLink::expiry($record->passwordLink ?? null),
            self::status($record) === 'active' && $record->role === 'admin' && !$factors->totp && $factors->passkeys === [],
            $recovered instanceof \stdClass && is_string($recovered->at ?? null) && is_string($recovered->by ?? null) ? ['at' => $recovered->at, 'by' => $recovered->by] : null,
            // Recovering takes the password away.
            is_string($record->passwordHash ?? null) || $recovered instanceof \stdClass,
        );
    }

    /** @throws AccountError */
    private static function address(string $email): string
    {
        $email = self::normalize($email);
        if (!Message::isAddress($email)) {
            throw new AccountError('The address is not an email address.');
        }

        return $email;
    }

    /** @throws AccountError */
    private static function refuseBadPassword(string $password): void
    {
        if (strlen($password) < self::MIN_PASSWORD_BYTES || strlen($password) > self::MAX_PASSWORD_BYTES) {
            throw new AccountError(sprintf('The password must be %d to %d bytes long.', self::MIN_PASSWORD_BYTES, self::MAX_PASSWORD_BYTES));
        }
    }

    private function refuseOnceAnAdminExists(): void
    {
        foreach ($this->all() as $record) {
            if ($record->role === 'admin') {
                throw new AccountError('The first admin exists, so the setup secret no longer works.');
            }
        }
    }

    /** @return iterable<\stdClass> every account file, decoded */
    private function all(): iterable
    {
        foreach (scandir($this->folder) ?: [] as $name) {
            if (str_ends_with($name, '.json') && Ids::isAccount(substr($name, 0, -5))) {
                $record = Json::decode((string) file_get_contents("$this->folder/$name"));
                if ($record instanceof \stdClass) {
                    yield $record;
                }
            }
        }
    }

    private static function account(mixed $record): Account
    {
        if (
            !$record instanceof \stdClass || !is_string($record->id ?? null) || !is_string($record->email ?? null)
            || !in_array($record->role ?? null, ['admin', 'editor', 'areas'], true)
        ) {
            throw new \RuntimeException('An account file is broken.');
        }

        return new Account(
            $record->id,
            $record->email,
            $record->role,
            is_string($record->name ?? null) ? $record->name : null,
            is_string($record->passwordHash ?? null) ? hash('sha256', $record->passwordHash) : '',
        );
    }

    private function file(string $id): string
    {
        return "$this->folder/$id.json";
    }

    /**
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    private function locked(\Closure $work): mixed
    {
        $lock = fopen(dirname($this->folder) . '/accounts.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new \RuntimeException('Could not lock the accounts.');
        }
        try {
            return $work();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Argon2id where PHP has it, at OWASP's 19 MiB and two passes, and bcrypt at cost 12 otherwise.
     * The dummy hashes use the same settings.
     *
     * @return array{string, array<string, int>}
     */
    private static function algorithm(): array
    {
        return defined('PASSWORD_ARGON2ID')
            ? [PASSWORD_ARGON2ID, ['memory_cost' => 19456, 'time_cost' => 2, 'threads' => 1]]
            : [PASSWORD_BCRYPT, ['cost' => 12]];
    }

    private static function dummyHash(): string
    {
        return defined('PASSWORD_ARGON2ID') ? self::DUMMY_ARGON2ID : self::DUMMY_BCRYPT;
    }

    /** 256 random bits in URL-safe base64, 43 characters. */
    private static function randomToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }
}
