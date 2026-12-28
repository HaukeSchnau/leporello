<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Seam 2: the panel API behind the Assistenten screen. A person sees the Assistant tokens of their
 * account and what state each is in, switches publishing on after proving who they are, and revokes
 * them. An admin sees and revokes everyone's.
 */
final class AssistantTokensTest extends TestCase
{
    use SecondFactorLogin;
    use Editors;
    use FirstAdmin;
    use McpCalls;
    use Webspace {
        setUp as private setUpWebspace;
    }

    private const string EMAIL = 'anna@backstube-moewe.test';
    private const string PASSWORD = 'Sauerteig seit 1987';
    private const string BEN = 'ben@backstube-moewe.test';
    private const string BENS_PASSWORD = 'Roggen und Dinkel 42';

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->connectAssistant(self::EMAIL, self::PASSWORD);
    }

    public function testTurningPublishingOnTakesThePasswordAndTheSecondFactor(): void
    {
        $on = ['publish' => true, 'password' => self::PASSWORD];
        $wrongCode = self::totp($this->totpSecrets[self::EMAIL], intdiv(time(), 30) + 5);
        foreach ([
            'nothing' => ['publish' => true],
            'a wrong password' => ['publish' => true, 'password' => 'falsch und lang genug', 'code' => $wrongCode],
            'the password alone' => $on,
            'a wrong code' => $on + ['code' => $wrongCode],
            'a passkey that is none' => ['publish' => true, 'credential' => ['id' => 'x', 'type' => 'public-key', 'response' => []]],
        ] as $what => $body) {
            $refused = $this->api('PUT', $this->tokenRoute(), $body);
            self::assertSame(403, $refused['status'], "$what: {$refused['body']}");
        }
        self::assertNotContains('publish_proposal', $this->toolNames());

        $allowed = $this->api('PUT', $this->tokenRoute(), $on + ['code' => $this->nextCode(self::EMAIL)]);

        self::assertSame(200, $allowed['status'], $allowed['body']);
        self::assertTrue(self::arr(self::decode($allowed['body'])['token'] ?? null)['publish'] ?? null);
        self::assertContains('publish_proposal', $this->toolNames(), 'The same token may publish from its next call on.');
    }

    public function testTurningPublishingOffTakesNoPassword(): void
    {
        [$this->token, $this->tokenId] = $this->createToken(publish: true);
        self::assertContains('publish_proposal', $this->toolNames());

        $off = $this->api('PUT', $this->tokenRoute(), ['publish' => false]);

        self::assertSame(200, $off['status'], $off['body']);
        self::assertNotContains('publish_proposal', $this->toolNames());
        self::assertSame(400, $this->api('PUT', $this->tokenRoute(), ['publish' => 'ja'])['status']);
        self::assertSame(400, $this->api('PUT', $this->tokenRoute(), [])['status']);
    }

    public function testAnEditorWithoutASecondFactorConfirmsWithThePassword(): void
    {
        [$ben, $id] = $this->ben();

        self::assertSame(403, $this->api('PUT', "accounts/{$ben['account']}/tokens/$id", ['publish' => true, 'password' => self::PASSWORD], $ben)['status']);
        self::assertSame(200, $this->api('PUT', "accounts/{$ben['account']}/tokens/$id", ['publish' => true, 'password' => self::BENS_PASSWORD], $ben)['status']);
    }

    public function testANewTokenThatMayPublishTakesTheSameProof(): void
    {
        $route = "accounts/{$this->owner['account']}/tokens";

        self::assertSame(403, $this->api('POST', $route, ['name' => 'Claude', 'publish' => true])['status']);
        self::assertSame(403, $this->api('POST', $route, ['name' => 'Claude', 'publish' => true, 'password' => self::PASSWORD])['status']);
        self::assertCount(1, $this->listed($this->owner['account']), 'The refusals created nothing.');
    }

    public function testGuessingThePasswordAtTheSwitchIsThrottledLikeALogin(): void
    {
        [$ben, $id] = $this->ben();
        $statuses = [];
        for ($i = 0; $i < 12; $i++) {
            $statuses[] = $this->api('PUT', "accounts/{$ben['account']}/tokens/$id", ['publish' => true, 'password' => "geraten Nummer $i"], $ben)['status'];
        }

        self::assertSame(403, $statuses[0]);
        self::assertSame(429, $statuses[11]);
    }

    public function testAnAdminRevokesAndSwitchesOffAnyonesTokenButNeverLetsItPublish(): void
    {
        [$ben, $id, $secret] = $this->ben();
        $route = "accounts/{$ben['account']}/tokens";
        self::assertSame(200, $this->api('PUT', "$route/$id", ['publish' => true, 'password' => self::BENS_PASSWORD], $ben)['status']);
        self::assertSame([$id], array_column($this->listed($ben['account']), 'id'), 'The admin sees it.');

        self::assertSame(200, $this->api('PUT', "$route/$id", ['publish' => false])['status']);
        $proof = ['publish' => true, 'password' => self::PASSWORD, 'code' => $this->nextCode(self::EMAIL)];
        self::assertSame(403, $this->api('PUT', "$route/$id", $proof)['status'], 'Only the person whose name it publishes in allows that.');
        self::assertSame(403, $this->api('POST', $route, ['name' => 'Von Anna'] + $proof)['status']);
        self::assertFalse($this->listed($ben['account'])[0]['publish']);

        self::assertSame(200, $this->api('DELETE', "$route/$id")['status']);
        self::assertSame(401, $this->mcpStatus($secret));
        self::assertSame('revoked', $this->listed($ben['account'])[0]['state']);
    }

    public function testAnEditorCannotSwitchAnyoneElsesToken(): void
    {
        [$ben] = $this->ben();

        $refused = $this->api('PUT', $this->tokenRoute(), ['publish' => true, 'password' => self::BENS_PASSWORD], $ben);

        self::assertSame(403, $refused['status'], $refused['body']);
        self::assertFalse($this->listed($this->owner['account'])[0]['publish']);
        self::assertSame(404, $this->api('PUT', "accounts/{$ben['account']}/tokens/$this->tokenId", ['publish' => false], $ben)['status'], "Under Ben's own account the token does not exist.");
    }

    public function testADisabledAccountsTokensShowAsBlockedAndCanStillBeRevoked(): void
    {
        [$ben, $id, $secret] = $this->ben();
        self::assertSame(['active', 'personal'], [$this->listed($ben['account'])[0]['state'], $this->listed($ben['account'])[0]['kind']]);

        $this->api('POST', "accounts/{$ben['account']}/disable");
        self::assertSame(401, $this->mcpStatus($secret));
        $blocked = $this->listed($ben['account'])[0];
        self::assertSame(['blocked', null], [$blocked['state'], $blocked['revokedAt']]);
        self::assertSame(409, $this->api('POST', "accounts/{$ben['account']}/tokens", ['name' => 'Neu'])['status'], 'A disabled account gets no new token.');

        self::assertSame(200, $this->api('DELETE', "accounts/{$ben['account']}/tokens/$id")['status']);
        self::assertSame('revoked', $this->listed($ben['account'])[0]['state']);
        $this->api('POST', "accounts/{$ben['account']}/enable");
        self::assertSame(401, $this->mcpStatus($secret), 'Enabling the account does not bring a revoked token back.');
    }

    public function testARevokedTokenCannotBeSwitched(): void
    {
        self::assertSame(200, $this->api('DELETE', $this->tokenRoute())['status']);

        self::assertSame(404, $this->api('PUT', $this->tokenRoute(), ['publish' => false])['status']);
        self::assertSame(401, $this->mcpStatus($this->token));
    }

    public function testNoAnswerOfTheApiContainsATokensHash(): void
    {
        $account = $this->owner['account'];
        $created = $this->api('POST', "accounts/$account/tokens", ['name' => 'Laptop']);
        $id = self::str(self::arr(self::decode($created['body'])['token'] ?? null)['id'] ?? null);
        $this->mcpStatus($this->token);
        $answers = [
            $created,
            $this->api('GET', "accounts/$account/tokens"),
            $this->api('PUT', "accounts/$account/tokens/$id", ['publish' => true, 'password' => self::PASSWORD, 'code' => $this->nextCode(self::EMAIL)]),
            $this->api('PUT', "accounts/$account/tokens/$id", ['publish' => false]),
            $this->api('DELETE', "accounts/$account/tokens/$id"),
            $this->api('GET', "accounts/$account/tokens"),
            $this->api('GET', 'accounts'),
            $this->api('GET', 'session'),
            $this->api('GET', 'security'),
        ];

        $hashes = array_map(static fn (string $file): string => basename($file, '.json'), glob("$this->site/storage/tokens/*.json") ?: []);
        self::assertCount(2, $hashes);
        foreach ($answers as $answer) {
            self::assertContains($answer['status'], [200, 201], $answer['body']);
            foreach ($hashes as $hash) {
                self::assertStringNotContainsString($hash, $answer['body']);
                self::assertStringNotContainsString($hash, implode("\n", $answer['headers']));
            }
        }
    }

    /** @return array{array{account: string, cookie: string, csrf: string, email: string, password: string}, string, string} the session of Ben, an editor, and the ID and secret of his token */
    private function ben(): array
    {
        $this->createEditor($this->owner, self::BEN, self::BENS_PASSWORD);
        $ben = $this->panelSession(self::BEN, self::BENS_PASSWORD);
        [$secret, $id] = $this->createToken(as: $ben);

        return [$ben, $id, $secret];
    }

    private function tokenRoute(): string
    {
        return "accounts/{$this->owner['account']}/tokens/$this->tokenId";
    }

    /**
     * A request to the panel's API, as Anna unless $as says otherwise.
     *
     * @param ?array{account: string, cookie: string, csrf: string, email: string, password: string} $as
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function api(string $method, string $path, mixed $body = null, ?array $as = null): array
    {
        $as ??= $this->owner;
        $headers = ['Cookie' => $as['cookie'], ...($method === 'GET' ? [] : ['X-Leporello-Csrf' => $as['csrf'], 'Content-Type' => 'application/json'])];

        return $this->request($method, "/panel/api/$path", $headers, $body === null ? '' : (string) json_encode($body, JSON_UNESCAPED_UNICODE));
    }

    /** @return list<array<mixed>> the account's tokens as Anna, an admin, sees them */
    private function listed(string $account): array
    {
        $response = $this->api('GET', "accounts/$account/tokens");
        self::assertSame(200, $response['status'], $response['body']);

        return array_values(array_map(self::arr(...), self::arr(self::decode($response['body'])['tokens'] ?? null)));
    }

    /** What `/mcp` answers a call with $secret. */
    private function mcpStatus(string $secret): int
    {
        return $this->request('POST', '/mcp', ['Content-Type' => 'application/json', 'Authorization' => "Bearer $secret"], '{"jsonrpc":"2.0","id":1,"method":"tools/list"}')['status'];
    }

    /** @return list<mixed> the tools the token sees */
    private function toolNames(): array
    {
        return array_column(self::arr(self::arr($this->mcp('tools/list')['result'] ?? null)['tools'] ?? null), 'name');
    }

    /** @return array<mixed> */
    private static function arr(mixed $value): array
    {
        self::assertIsArray($value);

        return $value;
    }
}
