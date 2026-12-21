<?php

declare(strict_types=1);

namespace Leporello\Deploy;

use Leporello\SiteFiles;

/**
 * The token a Deploy sends to the deploy endpoints of the release it deploys: `<unix time>.<hex>`,
 * the HMAC-SHA256 of `<release ID>\n<unix time>` keyed with the Site's deploy secret. It opens one
 * release, and only within WINDOW seconds of its time, so a token from a log opens nothing later.
 *
 * The secret lives in the Site's CI as a file, `LEPORELLO_DEPLOY_SECRET_FILE`, and every Deploy
 * uploads it to `storage/deploy.json`, so a new secret in CI takes effect with the next Deploy.
 */
final readonly class DeployToken
{
    public const string HEADER = 'X-Leporello-Deploy';

    /** Where the webspace keeps the secret, in `storage/`. */
    public const string SECRET_FILE = 'deploy.json';

    /** How far a token's time may be from the host's clock, either way. */
    private const int WINDOW = 300;

    public static function mint(string $secret, string $release, int $at): string
    {
        return "$at." . hash_hmac('sha256', "$release\n$at", $secret);
    }

    public static function opens(SiteFiles $site, string $release, string $token, int $now): bool
    {
        $stored = @file_get_contents($site->storagePath(self::SECRET_FILE));
        $secret = is_string($stored) ? json_decode($stored, true) : null;
        $secret = is_array($secret) ? $secret['secret'] ?? null : null;
        if (!is_string($secret) || $secret === '' || preg_match('/\A(\d{1,12})\.[0-9a-f]{64}\z/', $token, $match) !== 1) {
            return false;
        }

        return abs($now - (int) $match[1]) <= self::WINDOW && hash_equals(self::mint($secret, $release, (int) $match[1]), $token);
    }
}
