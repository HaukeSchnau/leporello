<?php

declare(strict_types=1);

namespace Leporello\Backup;

use Leporello\Changes\Migrate;
use Leporello\Content\Ids;
use Leporello\ContentError;
use Leporello\Deploy\DeployToken;
use Leporello\Mail\Mailer;
use Leporello\SiteFiles;

/**
 * What a complete backup takes from `storage/`: who may log in and how, what visitors sent, and the settings
 * that live only there. It travels and rests as `private.sealed`, a zip closed for the backup key.
 *
 * Everything else in `storage/` is left out on purpose, and LEFT_OUT says why. Whatever is in neither list
 * is new and nobody decided about it, so each backup names it until somebody does.
 */
final class PrivateFiles
{
    private const string ENTRIES = '~\A(?:accounts/us_' . Ids::ULID . '\.json'
        . '|forms/[a-z0-9]+(?:-[a-z0-9]+)*/(?:fs_' . Ids::ULID . '|\.retention|\.schema-retention)\.json'
        // The history names an Assistant by its token's record. The records of all three hold hashes, no token.
        . '|(?:tokens|snapshot-tokens|backup-tokens)/[0-9a-f]{64}\.json'
        . '|smtp\.json)\z~';

    private const array FOLDERS = ['accounts', 'forms', 'tokens', 'snapshot-tokens', 'backup-tokens'];

    private const array LEFT_OUT = [
        // Whoever was logged in logs in again, and an Assistant connects again: a used refresh token that
        // comes back ends its whole connection, and a restored one may have been used since.
        'sessions', 'challenges', 'oauth-codes', 'oauth-refresh', 'oauth-clients', 'preview-links',
        // One-time or per-Deploy secrets.
        'setup.json', DeployToken::SECRET_FILE, Migrate::ROLLBACK_FILE,
        // Counters, locks and what the Site works out again.
        'throttle', 'mail', 'tick', 'token-use', 'doctor', 'search', 'indexnow', 'state', 'tmp', 'accounts.lock', 'tokens.lock',
        // Copies of the Content for a rollback here, and the nightly job's own folder.
        'snapshots', 'backup', 'restored',
    ];

    /**
     * @return array{array<string, string>, list<string>} each file's bytes by its path in `storage/`, sorted,
     *     and what is in `storage/` that nobody decided about
     */
    public static function read(SiteFiles $site): array
    {
        $root = $site->storagePath('');
        $paths = [Mailer::PASSWORD_FILE];
        foreach (self::FOLDERS as $folder) {
            foreach (self::below($root, $folder) as $path) {
                $paths[] = $path;
            }
        }
        $files = [];
        foreach ($paths as $path) {
            // A submission may be deleted while we read.
            $bytes = preg_match(self::ENTRIES, $path) === 1 ? @file_get_contents($root . $path) : false;
            if ($bytes !== false) {
                $files[$path] = $bytes;
            }
        }
        ksort($files, SORT_STRING);
        $unknown = array_diff(@scandir($root) ?: [], ['.', '..', Mailer::PASSWORD_FILE], self::FOLDERS, self::LEFT_OUT);

        return [$files, array_values(array_map(static fn (string $name): string => "storage/$name", $unknown))];
    }

    /**
     * The files of `private.sealed`, opened to the zip $zip. Anyone who knows the public key can seal, so each
     * name is checked again.
     *
     * @return array<string, string> each file's bytes by its path in `storage/`
     */
    public static function entries(string $zip): array
    {
        $files = [];
        foreach (Snapshot::unzip($zip) as $path => $bytes) {
            $files[$path] = preg_match(self::ENTRIES, $path) === 1 ? $bytes : throw new ContentError(json_encode($path, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . ' does not belong to the accounts and submissions of a backup, so none are restored.');
        }

        return $files;
    }

    /**
     * How many of each a person would miss, which the nightly job says since it can't look inside.
     *
     * @param array<string, string> $files
     * @return array{accounts: int, submissions: int}
     */
    public static function count(array $files): array
    {
        $count = static fn (string $pattern): int => count(preg_grep($pattern, array_keys($files)) ?: []);

        return ['accounts' => $count('~\Aaccounts/~'), 'submissions' => $count('~/fs_~')];
    }

    /** @return list<string> */
    private static function below(string $root, string $folder): array
    {
        $paths = [];
        foreach (array_diff(@scandir($root . $folder) ?: [], ['.', '..']) as $entry) {
            array_push($paths, ...is_dir("$root$folder/$entry") ? self::below($root, "$folder/$entry") : ["$folder/$entry"]);
        }

        return $paths;
    }
}
