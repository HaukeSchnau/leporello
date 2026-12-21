<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Assert;

/**
 * Calls to `/mcp` as an Assistant with a personal header token, which the first admin creates
 * through the panel's API. Needs Webspace and FirstAdmin.
 */
trait McpCalls
{
    /** The Assistant token the calls send. */
    private string $token;

    /** The token's `tk_` ID, which the Change sets it writes name as `mcp:<tk_>`. */
    private string $tokenId;

    private function connectAssistant(string $email, string $password): void
    {
        $this->createFirstAdmin($email, $password);
        $login = $this->request('POST', '/panel/api/login', ['Content-Type' => 'application/json'], (string) json_encode(['email' => $email, 'password' => $password]));
        Assert::assertSame(200, $login['status'], $login['body']);
        if (preg_match('/\Aleporello_session=([^;]*)/', $login['headers']['set-cookie'], $cookie) !== 1) {
            Assert::fail('The login sets no session cookie.');
        }
        $session = self::decode($login['body']);
        $account = $session['account'] ?? null;
        Assert::assertIsArray($account);
        $created = $this->request('POST', "/panel/api/accounts/" . self::str($account['id'] ?? null) . "/tokens", [
            'Cookie' => "leporello_session=$cookie[1]",
            'X-Leporello-Csrf' => self::str($session['csrf'] ?? null),
            'Content-Type' => 'application/json',
        ], '{"name":"Claude"}');
        Assert::assertSame(201, $created['status'], $created['body']);
        $body = self::decode($created['body']);
        $this->token = self::str($body['secret'] ?? null);
        $token = $body['token'] ?? null;
        Assert::assertIsArray($token);
        $this->tokenId = self::str($token['id'] ?? null);
    }

    /**
     * A modern `tools/call` with the headers 2026-07-28 asks for.
     *
     * @return array<mixed> the tool result
     */
    private function callTool(string $name, mixed $arguments): array
    {
        $response = $this->request('POST', '/mcp', [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json, text/event-stream',
            'Authorization' => "Bearer $this->token",
            'MCP-Protocol-Version' => '2026-07-28',
            'Mcp-Method' => 'tools/call',
            'Mcp-Name' => $name,
        ], (string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [
            'name' => $name,
            'arguments' => $arguments,
            '_meta' => ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => new \stdClass()],
        ]], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        Assert::assertSame(200, $response['status'], $response['body'] . $this->serverLog());
        $result = self::decode($response['body'])['result'] ?? null;
        Assert::assertIsArray($result, $response['body']);

        return $result;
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
