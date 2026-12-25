<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Assert;

/**
 * Serves the Site from a server whose every outbound connection goes to a local stand-in for the
 * hosts of OAuth Client ID Metadata Documents (`tests/fixtures/hosts/client-metadata-server.php`).
 * The stand-in serves Claude's and ChatGPT's documents as they were measured in the #68 spike, and
 * logs each connection, so a test can tell whether the Site fetched at all.
 */
trait ClientMetadataHosts
{
    use Webspace {
        tearDown as private tearDownWebspace;
    }

    private const string CLAUDE = 'https://claude.ai/oauth/mcp-oauth-client-metadata';
    private const string CLAUDE_CALLBACK = 'https://claude.ai/api/mcp/auth_callback';
    private const string CHATGPT = 'https://chatgpt.com/oauth/client.json';
    private const string CHATGPT_CALLBACK = 'https://chatgpt.com/connector_platform_oauth_redirect';

    /** @var resource|null */
    private $metadataHosts = null;

    /**
     * @param array<string, array<string, mixed>> $extra more documents by URL
     */
    private function serveClientMetadata(array $extra = []): void
    {
        $folder = $this->metadataFolder();
        mkdir($folder);
        file_put_contents("$folder/documents.json", json_encode([
            self::CLAUDE => [
                'client_id' => self::CLAUDE, 'client_name' => 'Claude', 'client_uri' => 'https://claude.ai',
                'redirect_uris' => [self::CLAUDE_CALLBACK],
                'grant_types' => ['authorization_code', 'refresh_token', 'urn:ietf:params:oauth:grant-type:jwt-bearer'],
                'response_types' => ['code'], 'token_endpoint_auth_method' => 'none',
            ],
            self::CHATGPT => [
                'client_id' => self::CHATGPT, 'client_uri' => 'https://chatgpt.com/', 'client_ip_ranges_uri' => 'https://openai.com/chatgpt-connectors-oauth.json',
                'redirect_uris' => [self::CHATGPT_CALLBACK], 'client_name' => 'ChatGPT',
                'logo_uri' => 'https://persistent.oaistatic.com/sonic/misc/openai-logo.png',
                'token_endpoint_auth_method' => 'private_key_jwt', 'token_endpoint_auth_methods_supported' => ['none', 'private_key_jwt'],
                'grant_types' => ['authorization_code', 'refresh_token', 'urn:ietf:params:oauth:grant-type:jwt-bearer'],
                'response_types' => ['code'], 'token_endpoint_auth_signing_alg' => 'RS256', 'jwks_uri' => 'https://chatgpt.com/oauth/jwks.json',
            ],
            ...$extra,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        $address = FreeAddress::next();
        $hosts = proc_open([PHP_BINARY, __DIR__ . '/fixtures/hosts/client-metadata-server.php', $address, $folder], [0 => ['file', '/dev/null', 'r'], 1 => ['file', "$folder/out", 'a'], 2 => ['file', "$folder/out", 'a']], $pipes);
        Assert::assertIsResource($hosts);
        $this->metadataHosts = $hosts;
        $deadline = microtime(true) + 10;
        while (!is_file("$folder/cert.pem")) {
            Assert::assertLessThan($deadline, microtime(true), 'The metadata hosts did not start: ' . @file_get_contents("$folder/out"));
            usleep(20_000);
        }

        $this->restartServer(['LEPORELLO_TEST_OUTBOUND_ADDRESS' => $address, 'LEPORELLO_TEST_OUTBOUND_CA' => "$folder/cert.pem"]);
    }

    /** How many connections the Site opened to any outside host. */
    private function outboundConnections(): int
    {
        return substr_count((string) @file_get_contents($this->metadataFolder() . '/connections.log'), "connection\n");
    }

    private function metadataFolder(): string
    {
        return "$this->site.metadata-hosts";
    }

    protected function tearDown(): void
    {
        if ($this->metadataHosts !== null) {
            proc_terminate($this->metadataHosts);
            proc_close($this->metadataHosts);
        }
        if (isset($this->site)) {
            foreach (glob($this->metadataFolder() . '/*') ?: [] as $file) {
                unlink($file);
            }
            @rmdir($this->metadataFolder());
        }
        $this->tearDownWebspace();
    }
}
