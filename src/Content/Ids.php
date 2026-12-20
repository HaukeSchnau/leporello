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

    /** A Change set, or the scheduled revert of one. */
    public static function isChangeSet(string $id): bool
    {
        return preg_match('/\A(cs|rv)_' . self::ULID . '\z/', $id) === 1;
    }
}
