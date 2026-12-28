<?php

declare(strict_types=1);

namespace Leporello\Backup;

use Leporello\ContentError;

/**
 * The pair of keys that keeps a Site's accounts and submissions closed wherever its backup goes. The
 * webspace knows the public half and seals for it. Only the private half opens that again, and it lives
 * where neither the webspace nor the nightly job is: with the person who would restore the Site.
 *
 * It is libsodium's sealed box: X25519 with a key of its own for each sealing, and XSalsa20-Poly1305, so
 * a changed byte doesn't open.
 */
final class BackupKey
{
    private const string PRIVATE = 'leporello-backup-private-';
    private const string PUBLIC = 'leporello-backup-public-';

    /** @return array{string, string} a new private key and its public key, as text */
    public static function pair(): array
    {
        self::requireSodium();
        $secret = sodium_crypto_box_secretkey(sodium_crypto_box_keypair());

        return [self::PRIVATE . self::encode($secret), self::PUBLIC . self::encode(sodium_crypto_box_publickey_from_secretkey($secret))];
    }

    /** Refuses what is no public key, so a slip shows when the token is made and not at the restore. */
    public static function requirePublic(string $key): void
    {
        if (str_starts_with($key, self::PRIVATE)) {
            throw new ContentError('That is the private key, which must never be on the server. Give the public key, which backup:key printed, and make a new pair, since a shell may keep this one.');
        }
        self::requireSodium();
        self::bytes($key, self::PUBLIC);
    }

    public static function seal(string $bytes, string $publicKey): string
    {
        self::requireSodium();

        return sodium_crypto_box_seal($bytes, self::bytes($publicKey, self::PUBLIC));
    }

    /** @throws ContentError when $privateKey is not the one $sealed was sealed for, or a byte of it changed */
    public static function open(string $sealed, string $privateKey): string
    {
        self::requireSodium();
        $secret = self::bytes($privateKey, self::PRIVATE);
        $pair = sodium_crypto_box_keypair_from_secretkey_and_publickey($secret, sodium_crypto_box_publickey_from_secretkey($secret));
        $bytes = sodium_crypto_box_seal_open($sealed, $pair);

        return $bytes === false ? throw new ContentError('The accounts and submissions in the backup do not open with this private key: they are sealed for another one, or damaged.') : $bytes;
    }

    /** @return non-empty-string */
    private static function bytes(string $key, string $prefix): string
    {
        $bytes = str_starts_with($key, $prefix) ? base64_decode(strtr(substr($key, strlen($prefix)), '-_', '+/'), true) : false;

        return is_string($bytes) && strlen($bytes) === SODIUM_CRYPTO_BOX_PUBLICKEYBYTES
            ? $bytes
            : throw new ContentError('This is no ' . ($prefix === self::PUBLIC ? 'public' : 'private') . " backup key. One starts with $prefix, and leporello backup:key makes a pair.");
    }

    private static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function requireSodium(): void
    {
        if (!extension_loaded('sodium')) {
            throw new ContentError('PHP has no sodium extension here, which seals the accounts and submissions of a backup.');
        }
    }
}
