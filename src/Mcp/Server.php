<?php

declare(strict_types=1);

namespace Leporello\Mcp;

use Leporello\Http\OAuth;
use Leporello\Http\Request;
use Leporello\Json;
use Leporello\SiteFiles;
use Leporello\Users\Access;
use Leporello\Users\Accounts;
use Leporello\Users\AssistantToken;
use Leporello\Users\AssistantTokens;
use Leporello\Users\NotYours;

/**
 * The MCP endpoint at `/mcp`: MCP 2026-07-28 over Streamable HTTP, one JSON response per POST, with
 * no sessions and no streams. The same URL answers the legacy `initialize` handshake of the 2025
 * versions, statelessly, because today's clients still open with it.
 *
 * Every request needs an Assistant token in `Authorization: Bearer` or, where a host drops that
 * header, in `X-Api-Key`. OAuth issues the same tokens, so it adds a way to get one, not another way
 * to check one.
 */
final readonly class Server
{
    public const string PATH = '/mcp';

    private const array MODERN = ['2026-07-28'];
    private const array LEGACY = ['2025-11-25', '2025-06-18', '2025-03-26'];
    private const array SERVER_INFO = ['name' => 'leporello', 'version' => '1.0.0'];

    /** Query parameters a client might put a token in. A token there is in logs and histories, so the request is refused unread. */
    private const array TOKEN_PARAMETERS = ['token', 'access_token', 'api_key', 'apikey', 'key'];

    public function __construct(private SiteFiles $site) {}

    /** @return array{int, string, array<string, string>} status, body and headers */
    public function answer(Request $request): array
    {
        if ($request->method !== 'POST') {
            // 2026-07-28 removed the GET stream and DELETE, and no browser may call here, so OPTIONS gets the same.
            return [405, '', ['Allow' => 'POST', 'Cache-Control' => 'no-store']];
        }
        $origin = $request->header('Origin');
        if ($origin !== '' && !in_array($origin, $this->ownOrigins(), true)) {
            return self::error(403, null, -32600, 'This origin may not call the MCP endpoint.');
        }
        parse_str($request->query, $query);
        if (array_intersect(array_map(static fn (int|string $name): string => strtolower((string) $name), array_keys($query)), self::TOKEN_PARAMETERS) !== []) {
            return self::error(400, null, -32600, 'Send the token in the Authorization header, never in the URL.');
        }

        $tokens = AssistantTokens::of($this->site);
        [$presented, $secret] = $request->credential();
        $token = $tokens->find($secret);
        // A disabled account's tokens stop with it, and work again once an admin enables it.
        $account = $token === null ? null : Accounts::of($this->site)->find($token->accountId);
        if ($token === null || $account === null) {
            return self::error(401, null, -32600, 'This needs a valid Assistant token in the Authorization header.', [
                'WWW-Authenticate' => self::challenge($request, invalid: $presented),
            ]);
        }
        $wait = $tokens->admit($token);
        if ($wait > 0) {
            return self::error(429, null, -32600, sprintf('More than %d calls a minute. Try again in %d seconds.', AssistantTokens::CALLS_PER_MINUTE, $wait), ['Retry-After' => (string) $wait]);
        }

        if (preg_match('~\Aapplication/json\s*(?:;|\z)~i', $request->header('Content-Type')) !== 1) {
            return self::error(415, null, -32600, 'Content-Type must be application/json.');
        }
        if ($request->body === null) {
            return self::error(413, null, -32600, 'The request is too large.');
        }
        try {
            $message = Json::decode($request->body);
        } catch (\JsonException) {
            return self::error(400, null, -32700, 'Parse error');
        }
        if (!$message instanceof \stdClass || ($message->jsonrpc ?? null) !== '2.0' || !is_string($message->method ?? null)) {
            return self::error(400, $message instanceof \stdClass ? $message->id ?? null : null, -32600, 'Send one JSON-RPC 2.0 request per POST.');
        }
        if (!property_exists($message, 'id')) {
            // A notification, such as a legacy client's notifications/initialized.
            return [202, '', ['Cache-Control' => 'no-store']];
        }

        // The Assistant may change what its person may change now, whatever that was when they connected it.
        $server = new self($this->site->actingAs(Access::of($this->site, $account)));

        return $server->respond($request, $message->method, $message->id, ($message->params ?? null) instanceof \stdClass ? $message->params : new \stdClass(), $token);
    }

    /** @return array{int, string, array<string, string>} */
    private function respond(Request $request, string $method, mixed $id, \stdClass $params, AssistantToken $token): array
    {
        $meta = ($params->_meta ?? null) instanceof \stdClass ? $params->_meta : new \stdClass();
        $version = $meta->{'io.modelcontextprotocol/protocolVersion'} ?? null;
        $modern = $version !== null;
        $supported = [...self::MODERN, ...self::LEGACY];
        $headerVersion = $request->header('MCP-Protocol-Version');

        if ($modern) {
            $mismatch = match (true) {
                $headerVersion !== $version => 'MCP-Protocol-Version does not match _meta',
                $request->header('Mcp-Method') !== $method => 'Mcp-Method is missing or does not match the body',
                $method === 'tools/call' && self::decodedHeader($request->header('Mcp-Name')) !== ($params->name ?? null) => 'Mcp-Name is missing or does not match the body',
                default => null,
            };
            if ($mismatch !== null) {
                return self::error(400, $id, -32020, "Header mismatch: $mismatch");
            }
            if (!in_array($version, self::MODERN, true)) {
                return self::error(400, $id, -32022, 'Unsupported protocol version', data: ['supported' => $supported, 'requested' => $version]);
            }
            if (!($meta->{'io.modelcontextprotocol/clientCapabilities'} ?? null) instanceof \stdClass) {
                return self::error(400, $id, -32602, 'Missing _meta io.modelcontextprotocol/clientCapabilities');
            }
        } elseif ($headerVersion !== '' && !in_array($headerVersion, self::LEGACY, true) && $method !== 'initialize') {
            return self::error(400, $id, -32022, 'Unsupported protocol version', data: ['supported' => $supported, 'requested' => $headerVersion]);
        }

        $result = static fn (array|\stdClass $result): array => self::json(200, ['jsonrpc' => '2.0', 'id' => $id, 'result' => $modern
            ? ['resultType' => 'complete', ...(array) $result, '_meta' => ['io.modelcontextprotocol/serverInfo' => self::SERVER_INFO]]
            : $result]);

        return match (true) {
            !$modern && $method === 'initialize' => $result([
                'protocolVersion' => in_array($params->protocolVersion ?? null, self::LEGACY, true) ? $params->protocolVersion : self::LEGACY[0],
                'capabilities' => ['tools' => new \stdClass()],
                'serverInfo' => self::SERVER_INFO,
                'instructions' => $this->instructions(),
            ]),
            !$modern && $method === 'ping' => $result(new \stdClass()),
            $modern && $method === 'server/discover' => $result([
                'supportedVersions' => $supported,
                'capabilities' => ['tools' => new \stdClass()],
                'instructions' => $this->instructions(),
                'ttlMs' => 3_600_000,
                'cacheScope' => 'public',
            ]),
            // The list depends on the token's publish switch, so no cache may share it.
            $method === 'tools/list' => $result(['tools' => array_values(array_map(static fn (Tool $tool): array => $tool->definition(), $this->tools($token)))]
                + ($modern ? ['ttlMs' => 300_000, 'cacheScope' => 'private'] : [])),
            $method === 'tools/call' => $this->callTool($params, $token, $id, $result),
            // Includes subscriptions/listen: with no listChanged, this server never needs a stream.
            default => self::error($modern ? 404 : 200, $id, -32601, "Method not found: $method"),
        };
    }

    /**
     * @param \Closure(array<string, mixed>): array{int, string, array<string, string>} $result answers with a result
     * @return array{int, string, array<string, string>}
     */
    private function callTool(\stdClass $params, AssistantToken $token, mixed $id, \Closure $result): array
    {
        $name = $params->name ?? null;
        $tool = is_string($name) ? $this->tools($token)[$name] ?? null : null;
        $arguments = $params->arguments ?? new \stdClass();
        if ($tool === null || !$arguments instanceof \stdClass) {
            // A protocol error, not a tool result: a propose-only token calling publish_proposal gets this too.
            return self::error(200, $id, -32602, $tool === null ? 'Unknown tool: ' . (is_string($name) ? $name : '') : 'arguments must be an object');
        }
        try {
            $structured = $tool->call($arguments, $token);
        } catch (ToolError $e) {
            return $result(['content' => [['type' => 'text', 'text' => $e->getMessage()]], 'isError' => true]);
        } catch (NotYours) {
            return $result(['content' => [['type' => 'text', 'text' => 'Nothing was changed. The person you work for may change only pages with these templates: ' . implode(', ', $this->site->schema()->areas()) . ', and files that no other page uses. ' . implode(' or ', array_slice(Access::whoMay($this->site), 0, 3)) . ' can change the rest.']], 'isError' => true]);
        }

        return $result(['content' => [['type' => 'text', 'text' => self::encode($structured)]], 'structuredContent' => $structured, 'isError' => false]);
    }

    /** @return array<string, Tool> the token's tools by name, in the order tools/list shows them */
    private function tools(AssistantToken $token): array
    {
        $proposals = new GetProposal($this->site);
        $tools = [new GetSite($this->site), new GetPage($this->site), new SearchContent($this->site), new GetSchema($this->site), new ProposeChange($this->site), $proposals];
        if ($token->publish) {
            $tools[] = new PublishProposal($this->site, $proposals);
        }

        return array_combine(array_map(static fn (Tool $tool): string => $tool->definition()['name'], $tools), $tools);
    }

    private function instructions(): string
    {
        $schema = $this->site->schema();
        $translations = $schema->translationLanguages();

        return 'Website at ' . $this->site->config()->origin() . '. Start with get_site: it lists the pages, the page templates and the section types. '
            . 'The source language is ' . $schema->sourceLanguage()
            . ($translations === [] ? '.' : '; ' . implode(', ', $translations) . ' are translations of it.');
    }

    /** @return list<string> the Site's own origins: each allowed host over HTTPS, with no port */
    private function ownOrigins(): array
    {
        return array_map(static fn (string $host): string => "https://$host", $this->site->config()->hosts);
    }

    /**
     * RFC 6750's challenge, with RFC 9728's `resource_metadata`, so an OAuth client finds the
     * authorization server, and the scope a new connection asks for.
     */
    private static function challenge(Request $request, bool $invalid): string
    {
        return 'Bearer realm="leporello"' . ($invalid ? ', error="invalid_token"' : '')
            . ', resource_metadata="' . $request->origin() . OAuth::RESOURCE_METADATA . self::PATH . '", scope="propose"';
    }

    /** A header value that may come Base64-wrapped as `=?base64?…?=`, as `Mcp-Name` may. */
    private static function decodedHeader(string $value): ?string
    {
        if (preg_match('/\A=\?base64\?(.*)\?=\z/', $value, $match) === 1) {
            $decoded = base64_decode($match[1], true);

            return $decoded === false ? null : $decoded;
        }

        return $value === '' ? null : $value;
    }

    /**
     * @param array<string, string> $headers
     * @return array{int, string, array<string, string>}
     */
    private static function error(int $status, mixed $id, int $code, string $message, array $headers = [], mixed $data = null): array
    {
        $error = ['code' => $code, 'message' => $message, ...($data === null ? [] : ['data' => $data])];

        return self::json($status, ['jsonrpc' => '2.0', ...($id === null ? [] : ['id' => $id]), 'error' => $error], $headers);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     * @return array{int, string, array<string, string>}
     */
    private static function json(int $status, array $body, array $headers = []): array
    {
        return [$status, self::encode($body), ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store', ...$headers]];
    }

    private static function encode(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }
}
