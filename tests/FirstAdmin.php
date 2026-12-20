<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Assert;

/** Creates the first admin through the CLI, as an agency does on a new Site. Needs FixtureSite or Webspace. */
trait FirstAdmin
{
    private function setupSecret(): string
    {
        [$exitCode, $stdout] = $this->leporello(['setup:secret']);
        Assert::assertSame(0, $exitCode, $stdout);
        $secret = self::decode($stdout)['setupSecret'] ?? null;
        Assert::assertIsString($secret);
        Assert::assertMatchesRegularExpression('/\A[A-Za-z0-9_-]{43}\z/', $secret, '256 random bits');

        return $secret;
    }

    /** @return string the account's ID */
    private function createFirstAdmin(string $email, string $password): string
    {
        [$exitCode, $stdout] = $this->leporello(
            ['user:create', '--admin', $email],
            env: ['LEPORELLO_SETUP_SECRET' => $this->setupSecret(), 'LEPORELLO_PASSWORD' => $password],
        );
        Assert::assertSame(0, $exitCode, $stdout);

        return self::accountId($stdout);
    }

    private static function accountId(string $stdout): string
    {
        $account = self::decode($stdout)['account'] ?? null;
        Assert::assertIsArray($account);
        Assert::assertIsString($account['id'] ?? null);

        return $account['id'];
    }
}
