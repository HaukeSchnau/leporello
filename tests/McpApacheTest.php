<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Seam 2 on Apache with PHP-FPM, which drops the Authorization header unless `.htaccess` passes it on:
 * an Assistant token reaches the MCP endpoint either way, and the token files are denied.
 */
#[Group('apache')]
final class McpApacheTest extends TestCase
{
    use SecondFactorLogin;
    use FirstAdmin;
    use ApacheWebspace {
        setUp as private setUpWebspace;
    }

    private string $token;

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $accountId = $this->createFirstAdmin('anna@backstube-moewe.test', 'Sauerteig seit 1987');
        $login = $this->finishLogin($this->request('POST', '/panel/api/login', ['Content-Type' => 'application/json'], '{"email":"anna@backstube-moewe.test","password":"Sauerteig seit 1987"}'), 'anna@backstube-moewe.test');
        self::assertSame(200, $login['status'], $login['body']);
        $csrf = self::decode($login['body'])['csrf'] ?? null;
        self::assertIsString($csrf);
        $created = $this->request('POST', "/panel/api/accounts/$accountId/tokens", [
            'Cookie' => explode(';', $login['headers']['set-cookie'])[0],
            'X-Leporello-Csrf' => $csrf,
            'Content-Type' => 'application/json',
        ], '{"name":"Claude"}');
        self::assertSame(201, $created['status'], $created['body']);
        $secret = self::decode($created['body'])['secret'] ?? null;
        self::assertIsString($secret);
        $this->token = $secret;
    }

    public function testATokenReachesTheEndpointAsBearerOrXApiKey(): void
    {
        foreach (['Authorization' => "Bearer $this->token", 'X-Api-Key' => $this->token] as $header => $value) {
            $response = $this->request('POST', '/mcp', [
                'Content-Type' => 'application/json',
                $header => $value,
                'MCP-Protocol-Version' => '2026-07-28',
                'Mcp-Method' => 'tools/list',
            ], '{"jsonrpc":"2.0","id":1,"method":"tools/list","params":{"_meta":{"io.modelcontextprotocol/protocolVersion":"2026-07-28","io.modelcontextprotocol/clientCapabilities":{}}}}');

            self::assertSame(200, $response['status'], "$header: {$response['body']}");
            self::assertSame('index.php', $this->lastServed());
            self::assertStringContainsString('"get_site"', $response['body']);
        }
        self::assertSame(401, $this->request('POST', '/mcp', ['Content-Type' => 'application/json'], '{}')['status']);
    }

    public function testTheTokenFilesAreDenied(): void
    {
        $this->request('POST', '/mcp', ['Content-Type' => 'application/json', 'Authorization' => "Bearer $this->token"], '{"jsonrpc":"2.0","method":"notifications/initialized"}');
        $files = array_map(fn (string $file): string => substr($file, strlen("$this->site/")), self::filesIn("$this->site/storage"));
        $tokenFiles = array_values(array_filter($files, static fn (string $file): bool => str_starts_with($file, 'storage/token')));
        self::assertCount(2, $tokenFiles, 'The token and its use counter.');

        foreach ($tokenFiles as $file) {
            foreach (["/$file", '/' . strtoupper($file), "/cache/../$file", '/' . dirname($file) . '/'] as $path) {
                $response = $this->get($path);
                self::assertContains($response['status'], [403, 404], $path);
                self::assertStringNotContainsString('tk_', $response['body'], $path);
            }
        }
    }

    /** @return list<string> every file below $folder */
    private static function filesIn(string $folder): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            $files[] = $file->getPathname();
        }

        return $files;
    }
}
