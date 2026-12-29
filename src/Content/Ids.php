<?php

declare(strict_types=1);

namespace Leporello\Content;

/** IDs are a kind prefix plus a ULID in Crockford base32. */
final class Ids
{
    public const string ULID = '[0-9A-HJKMNP-TV-Z]{26}';

    public static function isPage(string $id): bool
    {
        return preg_match('/\Apg_' . self::ULID . '\z/', $id) === 1;
    }

    public static function isAccount(string $id): bool
    {
        return preg_match('/\Aus_' . self::ULID . '\z/', $id) === 1;
    }

    public static function isToken(string $id): bool
    {
        return preg_match('/\Atk_' . self::ULID . '\z/', $id) === 1;
    }

    public static function isSnapshotToken(string $id): bool
    {
        return preg_match('/\Asn_' . self::ULID . '\z/', $id) === 1;
    }

    public static function isBackupToken(string $id): bool
    {
        return preg_match('/\Abk_' . self::ULID . '\z/', $id) === 1;
    }

    public static function isMedia(string $id): bool
    {
        return preg_match('/\Amd_' . self::ULID . '\z/', $id) === 1;
    }

    /**
     * A Section (`se_`), an Embed (`em_`) or a list item (`it_`), by its prefix. A string can still fail.
     *
     * @phpstan-assert-if-true =string $id
     */
    public static function is(string $prefix, mixed $id): bool
    {
        return is_string($id) && preg_match('/\A' . $prefix . '_' . self::ULID . '\z/', $id) === 1;
    }

    /** A Change set, the scheduled revert of one, or an adoption. */
    public static function isChangeSet(string $id): bool
    {
        return preg_match('/\A(cs|rv|ad)_' . self::ULID . '\z/', $id) === 1;
    }

    public static function newChangeSet(): string
    {
        return self::new('cs');
    }

    /**
     * The ID that follows from the Change set $id for $what, the same each time. A step that makes one set out of
     * another names it so, and finds it again when it is asked a second time.
     */
    public static function from(string $id, string $what): string
    {
        $alphabet = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
        $ulid = '';
        foreach (str_split(substr(hash('sha256', "$id $what", true), 0, 26)) as $i => $byte) {
            // A ULID's first character holds three bits.
            $ulid .= $alphabet[ord($byte) % ($i === 0 ? 8 : 32)];
        }

        return "cs_$ulid";
    }

    /** The Unix seconds at which $id says it was made, which is whatever the device that made it took for the time. */
    public static function madeAt(string $id): int
    {
        $ms = 0;
        foreach (str_split(substr($id, 3, 10)) as $digit) {
            $ms = $ms * 32 + (int) strpos('0123456789ABCDEFGHJKMNPQRSTVWXYZ', $digit);
        }

        return intdiv($ms, 1000);
    }

    /** A fresh ID of the kind $prefix: 48 bits of milliseconds, then 80 random bits. */
    public static function new(string $prefix): string
    {
        $alphabet = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
        $ulid = '';
        for ($ms = (int) (microtime(true) * 1000), $i = 0; $i < 10; $i++, $ms = intdiv($ms, 32)) {
            $ulid = $alphabet[$ms % 32] . $ulid;
        }
        foreach (str_split(random_bytes(16)) as $byte) {
            $ulid .= $alphabet[ord($byte) % 32];
        }

        return "{$prefix}_$ulid";
    }
}
