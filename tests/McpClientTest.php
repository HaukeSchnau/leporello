<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Seam 2 with the official MCP clients: the TypeScript SDK client connects in each of its modes, and
 * the MCP Inspector's strict check finds nothing in the tool list. Both are pinned in
 * `tests/mcp-clients/`, where the flake links the `node_modules/` it builds from the lock file and
 * sets `LEPORELLO_TEST_MCP_CLIENTS=required`, so a missing install fails there instead of skipping.
 */
final class McpClientTest extends TestCase
{
    use SecondFactorLogin;
    use FirstAdmin;
    use SiteConfig;
    use Webspace {
        setUp as private setUpWebspace;
    }

    private string $nodeModules;

    private string $token;

    protected function setUp(): void
    {
        $nodeModules = __DIR__ . '/mcp-clients/node_modules';
        if (!is_dir("$nodeModules/@modelcontextprotocol/client")) {
            $missing = 'The MCP clients are not installed: run bun install --frozen-lockfile in tests/mcp-clients.';
            getenv('LEPORELLO_TEST_MCP_CLIENTS') === 'required' ? self::fail($missing) : self::markTestSkipped($missing);
        }
        $this->nodeModules = $nodeModules;
        $this->setUpWebspace();
        // The clients call the test server by its address, so the Site answers on it too.
        $this->configure(['hosts' => ['backstube-moewe.test', '127.0.0.1']]);

        $accountId = $this->createFirstAdmin('anna@backstube-moewe.test', 'Sauerteig seit 1987');
        $login = $this->finishLogin($this->request('POST', '/panel/api/login', ['Content-Type' => 'application/json'], (string) json_encode(['email' => 'anna@backstube-moewe.test', 'password' => 'Sauerteig seit 1987'])), 'anna@backstube-moewe.test');
        self::assertSame(200, $login['status'], $login['body']);
        $created = $this->request('POST', "/panel/api/accounts/$accountId/tokens", [
            'Cookie' => explode(';', $login['headers']['set-cookie'])[0],
            'X-Leporello-Csrf' => self::string(self::at(self::decode($login['body']), 'csrf')),
            'Content-Type' => 'application/json',
        ], '{"name":"Claude"}');
        self::assertSame(201, $created['status'], $created['body']);
        $this->token = self::string(self::at(self::decode($created['body']), 'secret'));
    }

    /** @return iterable<string, array{string, string, string}> mode, era and protocol version */
    public static function modes(): iterable
    {
        yield 'modern' => ['modern', 'modern', '2026-07-28'];
        yield 'auto' => ['auto', 'modern', '2026-07-28'];
        yield 'legacy, the client default' => ['legacy', 'legacy', '2025-11-25'];
    }

    #[DataProvider('modes')]
    public function testTheOfficialClientConnectsAndReadsTheSite(string $mode, string $era, string $version): void
    {
        [$exitCode, $stdout, $stderr] = $this->node([__DIR__ . '/mcp-clients/connect.mjs', $this->url(), $mode]);

        self::assertSame(0, $exitCode, $stderr . $stdout);
        $run = self::decode($stdout);
        self::assertSame([$era, $version], [self::at($run, 'era'), self::at($run, 'protocolVersion')]);
        self::assertSame(['name' => 'leporello', 'version' => '1.0.0'], self::at($run, 'server'));
        self::assertSame(['get_site', 'get_page', 'search_content', 'get_schema', 'propose_change', 'get_proposal'], self::at($run, 'tools'));
        self::assertFalse(self::at($run, 'getSite', 'isError'));
        self::assertCount(5, self::array(self::at($run, 'getSite', 'structuredContent', 'pages')), 'The client checked it against the outputSchema.');
        $page = ['id', 'path', 'url', 'template', 'status', 'version', 'fields', 'sections', 'pendingProposals'];
        $schema = ['kind', 'name', 'label', 'description', 'variants', 'tones', 'schema'];
        self::assertSame([
            ['isError' => false, 'keys' => $page],
            ['isError' => false, 'keys' => $page],
            ['isError' => false, 'keys' => $schema],
            ['isError' => false, 'keys' => $schema],
        ], self::at($run, 'calls'), 'The client checked each against its outputSchema.');
        self::assertSame(['valid' => true, 'errors' => []], self::at($run, 'termin'), "get_page's values fit get_schema's JSON Schema.");

        $requests = self::at($run, 'requests');
        self::assertIsArray($requests);
        if ($era === 'modern') {
            foreach ($requests as $request) {
                self::assertIsArray($request);
                self::assertSame([200, $version, $request['method']], [$request['status'], $request['protocolVersion'], $request['mcpMethod']], (string) json_encode($request));
            }
            self::assertContains('server/discover', array_column($requests, 'method'));
        } else {
            self::assertSame(['initialize', 200], [self::at($requests, 0, 'method'), self::at($requests, 0, 'status')]);
            self::assertContains(['notifications/initialized', 202], array_map(static fn (mixed $request): array => [self::at($request, 'method'), self::at($request, 'status')], self::array($requests)));
        }
    }

    /** @return iterable<string, array{string}> */
    public static function eras(): iterable
    {
        yield 'modern' => ['modern'];
        yield 'auto' => ['auto'];
        yield 'legacy' => ['legacy'];
    }

    #[DataProvider('eras')]
    public function testTheInspectorsStrictCheckFindsNothing(string $era): void
    {
        [$exitCode, $stdout, $stderr] = $this->node([
            "$this->nodeModules/@modelcontextprotocol/inspector/clients/launcher/build/index.js",
            '--cli',
            '--transport', 'http',
            '--server-url', $this->url(),
            '--header', "Authorization: Bearer $this->token",
            '--protocol-era', $era,
            '--method', 'tools/list',
            '--strict',
            '--format', 'json',
        ]);

        self::assertSame(0, $exitCode, $stderr . $stdout);
        $envelope = self::decode($stdout);
        self::assertArrayNotHasKey('schemaFindings', $envelope, 'Not even a warning.');
        self::assertSame(['get_site', 'get_page', 'search_content', 'get_schema', 'propose_change', 'get_proposal'], array_column(self::array(self::at($envelope, 'result', 'tools')), 'name'));
        self::assertStringNotContainsString('Schema portability', $stderr);
    }

    private function url(): string
    {
        return "http://$this->address/mcp";
    }

    /**
     * @param list<string> $arguments
     * @return array{int, string, string} exit code, stdout and stderr
     */
    private function node(array $arguments): array
    {
        $process = proc_open(
            ['node', ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            __DIR__ . '/mcp-clients',
            ['LEPORELLO_MCP_TOKEN' => $this->token, 'HOME' => sys_get_temp_dir(), 'NO_COLOR' => '1'] + getenv(),
        );
        self::assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);

        return [proc_close($process), $stdout, $stderr];
    }

    /** The value at $path inside decoded JSON, which must be there. */
    private static function at(mixed $value, int|string ...$path): mixed
    {
        foreach ($path as $key) {
            self::assertIsArray($value);
            self::assertArrayHasKey($key, $value);
            $value = $value[$key];
        }

        return $value;
    }

    /** @return array<mixed> */
    private static function array(mixed $value): array
    {
        self::assertIsArray($value);

        return $value;
    }

    private static function string(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }
}
