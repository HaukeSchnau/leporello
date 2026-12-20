<?php

declare(strict_types=1);

namespace Leporello\Content;

/** IDs are a kind prefix plus a ULID in Crockford base32. */
final class Ids
{
    private const string ULID = '[0-9A-HJKMNP-TV-Z]{26}';

    public static function isPage(string $id): bool
    {
        return preg_match('/\Apg_' . self::ULID . '\z/', $id) === 1;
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

    /** A Change set, or the scheduled revert of one. */
    public static function isChangeSet(string $id): bool
    {
        return preg_match('/\A(cs|rv)_' . self::ULID . '\z/', $id) === 1;
    }

    /** A fresh `cs_` ID: 48 bits of milliseconds, then 80 random bits. */
    public static function newChangeSet(): string
    {
        $alphabet = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
        $ulid = '';
        for ($ms = (int) (microtime(true) * 1000), $i = 0; $i < 10; $i++, $ms = intdiv($ms, 32)) {
            $ulid = $alphabet[$ms % 32] . $ulid;
        }
        foreach (str_split(random_bytes(16)) as $byte) {
            $ulid .= $alphabet[ord($byte) % 32];
        }

        return 'cs_' . $ulid;
    }
}
