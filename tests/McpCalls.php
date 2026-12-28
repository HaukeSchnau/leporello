<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Assert;

/**
 * Calls to `/mcp` as an Assistant with a personal header token, which the first admin creates
 * through the panel's API. Needs Webspace, FirstAdmin and SecondFactorLogin.
 */
trait McpCalls
{
    /** The Assistant token the calls send. */
    private string $token;

    /** The token's `tk_` ID, which the Change sets it writes name as `mcp:<tk_>`. */
    private string $tokenId;

    /** @var array{account: string, cookie: string, csrf: string, email: string, password: string} the panel session of the token's account */
    private array $owner;

    private function connectAssistant(string $email, string $password): void
    {
        $this->createFirstAdmin($email, $password);
        $this->owner = $this->panelSession($email, $password);
        [$this->token, $this->tokenId] = $this->createToken();
    }

    /** @return array{account: string, cookie: string, csrf: string, email: string, password: string} the panel session of a login, and what it logged in with */
    private function panelSession(string $email, string $password): array
    {
        $login = $this->finishLogin($this->request('POST', '/panel/api/login', ['Content-Type' => 'application/json'], (string) json_encode(['email' => $email, 'password' => $password])), $email);
        Assert::assertSame(200, $login['status'], $login['body']);
        if (preg_match('/\Aleporello_session=([^;]*)/', $login['headers']['set-cookie'], $cookie) !== 1) {
            Assert::fail('The login sets no session cookie.');
        }
        $session = self::decode($login['body']);
        $account = $session['account'] ?? null;
        Assert::assertIsArray($account);

        return ['account' => self::str($account['id'] ?? null), 'cookie' => "leporello_session=$cookie[1]", 'csrf' => self::str($session['csrf'] ?? null), 'email' => $email, 'password' => $password];
    }

    /**
     * A token for the account of $as, the token's own account unless given, through the panel's API.
     * One that may publish takes the account's password again, and its code if it has an authenticator app.
     *
     * @param ?array{account: string, cookie: string, csrf: string, email: string, password: string} $as
     * @return array{string, string} the token and its `tk_` ID
     */
    private function createToken(bool $publish = false, ?array $as = null): array
    {
        $as ??= $this->owner;
        $proof = $publish ? ['password' => $as['password'], ...(isset($this->totpSecrets[$as['email']]) ? ['code' => $this->nextCode($as['email'])] : [])] : [];
        $created = $this->request('POST', "/panel/api/accounts/{$as['account']}/tokens", [
            'Cookie' => $as['cookie'],
            'X-Leporello-Csrf' => $as['csrf'],
            'Content-Type' => 'application/json',
        ], (string) json_encode(['name' => 'Claude', 'publish' => $publish] + $proof));
        Assert::assertSame(201, $created['status'], $created['body']);
        $body = self::decode($created['body']);
        $token = $body['token'] ?? null;
        Assert::assertIsArray($token);

        return [self::str($body['secret'] ?? null), self::str($token['id'] ?? null)];
    }

    /**
     * A modern `tools/call` with the headers 2026-07-28 asks for. A `propose_change` names the version of
     * each page as an Assistant that just read it does, unless the test names one.
     *
     * @return array<mixed> the tool result
     */
    private function callTool(string $name, mixed $arguments): array
    {
        if ($name === 'propose_change' && is_array($arguments) && is_array($arguments['changes'] ?? null)) {
            $versions = [];
            foreach ($arguments['changes'] as $i => $change) {
                $page = is_array($change) ? $change['page'] ?? null : null;
                if (is_array($change) && is_string($page) && !array_key_exists('version', $change)) {
                    $versions[$page] ??= $this->callTool('get_page', ['page' => $page])['structuredContent'] ?? [];
                    $arguments['changes'][$i] = $change + array_intersect_key((array) $versions[$page], ['version' => true]);
                }
            }
        }
        $response = $this->mcp('tools/call', ['name' => $name, 'arguments' => $arguments]);
        $result = $response['result'] ?? null;
        Assert::assertIsArray($result, (string) json_encode($response, JSON_UNESCAPED_UNICODE));

        return $result;
    }

    /**
     * One modern request to `/mcp` with the token, which answers 200.
     *
     * @param array<string, mixed> $params
     * @return array<mixed> the JSON-RPC response
     */
    private function mcp(string $method, array $params = []): array
    {
        $response = $this->request('POST', '/mcp', [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json, text/event-stream',
            'Authorization' => "Bearer $this->token",
            'MCP-Protocol-Version' => '2026-07-28',
            'Mcp-Method' => $method,
            ...(is_string($params['name'] ?? null) ? ['Mcp-Name' => $params['name']] : []),
        ], (string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params + [
            '_meta' => ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => new \stdClass()],
        ]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        Assert::assertSame(200, $response['status'], $response['body'] . $this->serverLog());

        return self::decode($response['body']);
    }

    /**
     * The structured result of a tool call that must succeed.
     *
     * @return array<mixed>
     */
    private function tool(string $name, mixed $arguments): array
    {
        $result = $this->callTool($name, $arguments);
        Assert::assertFalse($result['isError'] ?? null, $this->errorText($result));
        $structured = $result['structuredContent'] ?? null;
        Assert::assertIsArray($structured);

        return $structured;
    }

    /**
     * The text of a tool call that must fail with `isError`.
     */
    private function toolError(string $name, mixed $arguments): string
    {
        $result = $this->callTool($name, $arguments);
        Assert::assertTrue($result['isError'] ?? null, (string) json_encode($result, JSON_UNESCAPED_UNICODE));
        Assert::assertArrayNotHasKey('structuredContent', $result);

        return $this->errorText($result);
    }

    /** @param array<mixed> $result */
    private function errorText(array $result): string
    {
        $content = $result['content'] ?? null;

        return is_array($content) && is_array($content[0] ?? null) ? self::str($content[0]['text'] ?? null) : '';
    }

    private static function str(mixed $value): string
    {
        Assert::assertIsString($value);

        return $value;
    }
}
