<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Assert;

/** Creates editor accounts through the panel's API, as an admin does. Needs Webspace. */
trait Editors
{
    /**
     * An admin creates the account, and the editor sets their password with the one-time link.
     *
     * @param array{cookie: string, csrf: string} $admin
     * @return string the account's ID
     */
    private function createEditor(array $admin, string $email, string $password): string
    {
        $created = $this->request('POST', '/panel/api/accounts', [
            'Cookie' => $admin['cookie'],
            'X-Leporello-Csrf' => $admin['csrf'],
            'Content-Type' => 'application/json',
        ], (string) json_encode(['email' => $email]));
        Assert::assertSame(201, $created['status'], $created['body']);
        $body = self::decode($created['body']);
        [$account, $link] = [$body['account'] ?? null, $body['link'] ?? null];
        Assert::assertIsArray($account);
        Assert::assertIsArray($link);
        [$id, $token] = [$account['id'] ?? null, $link['token'] ?? null];
        Assert::assertIsString($id);
        Assert::assertIsString($token);

        $set = $this->request('POST', '/panel/api/password', ['Content-Type' => 'application/json'], (string) json_encode(['token' => $token, 'password' => $password]));
        Assert::assertSame(200, $set['status'], $set['body']);

        return $id;
    }
}
