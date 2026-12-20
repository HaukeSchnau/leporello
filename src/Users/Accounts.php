<?php

declare(strict_types=1);

namespace Leporello\Users;

use Leporello\AtomicFiles;
use Leporello\Content\Ids;
use Leporello\Json;
use Leporello\SiteFiles;

/**
 * The accounts in `storage/accounts/`, one file per account named by its `us_` ID, never by an
 * address. The first admin needs the one-time setup secret, which `storage/setup.json` keeps as a
 * hash until it is used.
 */
final readonly class Accounts
{
    private const int MIN_PASSWORD_BYTES = 12;

    /** bcrypt reads no further, so a longer password would match on its first 72 bytes alone. */
    private const int MAX_PASSWORD_BYTES = 72;

    /**
     * Hashes of random passwords, made with the same algorithm and cost as real ones. An unknown
     * address is checked against one, so it takes as long as a wrong password.
     */
    private const string DUMMY_ARGON2ID = '$argon2id$v=19$m=19456,t=2,p=1$YVhZZWFoejlvcmYwV1BCYw$7AacA15qDO63urJeLkf79xiJ7PKI5B4e7mCkQ6eF2es';
    private const string DUMMY_BCRYPT = '$2y$12$2ZXDYkn3MvgZvWt4Qu51IuqrIM.zq8KizWMakxU8JrFwL.pY6cQvW';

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
        $email = self::normalize($email);
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new AccountError('The address is not an email address.');
        }
        if (strlen($password) < self::MIN_PASSWORD_BYTES || strlen($password) > self::MAX_PASSWORD_BYTES) {
            throw new AccountError(sprintf('The password must be %d to %d bytes long.', self::MIN_PASSWORD_BYTES, self::MAX_PASSWORD_BYTES));
        }

        return $this->locked(function () use ($secret, $email, $password): Account {
            $stored = @file_get_contents($this->setupFile);
            $setup = is_string($stored) ? Json::decode($stored) : null;
            $hash = $setup instanceof \stdClass ? ($setup->secretHash ?? null) : null;
            if (!is_string($hash) || !hash_equals($hash, hash('sha256', $secret))) {
                throw new AccountError('The setup secret is wrong. Mint one with leporello setup:secret.');
            }
            $account = new Account(Ids::new('us'), $email, 'admin');
            $this->files->replace($this->file($account->id), Json::encode([
                ...$account->toJson(),
                'passwordHash' => password_hash($password, ...self::algorithm()),
                'createdAt' => gmdate('Y-m-d\TH:i:s\Z'),
            ]));
            unlink($this->setupFile);

            return $account;
        });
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

        return $verified && $found !== null ? self::account($found) : null;
    }

    public function find(string $id): ?Account
    {
        if (!Ids::isAccount($id)) {
            return null;
        }
        $bytes = @file_get_contents($this->file($id));

        return is_string($bytes) ? self::account(Json::decode($bytes)) : null;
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
            || !in_array($record->role ?? null, ['admin', 'editor'], true)
        ) {
            throw new \RuntimeException('An account file is broken.');
        }

        return new Account($record->id, $record->email, $record->role);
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
