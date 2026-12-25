<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Seam 2: the MCP endpoint at `/mcp` over HTTP, with personal Assistant tokens that the panel's API
 * creates. The status codes and JSON-RPC error codes are the MCP spike's HTTP checks.
 */
final class McpTest extends TestCase
{
    use SecondFactorLogin;
    use Editors;
    use FirstAdmin;
    use Webspace {
        setUp as private setUpWebspace;
    }

    private const string EMAIL = 'anna@backstube-moewe.test';
    private const string PASSWORD = 'Sauerteig seit 1987';
    private const string VERSION = '2026-07-28';
    private const string BACKSTUBE = 'pg_01JFQ9ABSCHN1TTE0000000000';
    private const string HOME = 'pg_01JFQ9H0ME0000000000000000';

    private string $accountId;

    /** @var array{cookie: string, csrf: string} */
    private array $anna;

    /** Anna's Assistant token. */
    private string $token;

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->accountId = $this->createFirstAdmin(self::EMAIL, self::PASSWORD);
        $this->anna = $this->logIn(self::EMAIL, self::PASSWORD);
        $this->token = $this->createToken($this->accountId)['secret'];
    }

    public function testAnAdminCreatesATokenThatIsShownOnceAndStoredHashed(): void
    {
        $response = $this->panel('POST', "accounts/$this->accountId/tokens", ['name' => 'Claude auf dem Laptop']);

        self::assertSame(201, $response['status'], $response['body']);
        self::assertSame('no-store', $response['headers']['cache-control']);
        $body = self::decode($response['body']);
        $secret = self::string(self::at($body, 'secret'));
        self::assertMatchesRegularExpression('/\Alep_[A-Za-z0-9_-]{43}\z/', $secret, 'lep_ and 256 random bits in base64url');
        $token = self::at($body, 'token');
        self::assertIsArray($token);
        self::assertSame(['id', 'name', 'kind', 'state', 'publish', 'createdAt', 'expiresAt', 'lastUsedAt', 'revokedAt'], array_keys($token));
        self::assertMatchesRegularExpression('/\Atk_[0-9A-Z]{26}\z/', self::string($token['id']));
        self::assertSame(['Claude auf dem Laptop', false, null, null], [$token['name'], $token['publish'], $token['lastUsedAt'], $token['revokedAt']], 'Propose-only unless switched on.');

        $stored = $this->storageBytes();
        self::assertStringNotContainsString($secret, $stored, 'Only the hash is stored.');
        self::assertStringContainsString(hash('sha256', $secret), $stored);
        self::assertStringNotContainsString(hash('sha256', $secret), $response['body'], 'The API never returns the hash.');

        $listed = $this->panel('GET', "accounts/$this->accountId/tokens");
        self::assertSame(200, $listed['status'], $listed['body']);
        self::assertStringNotContainsString($secret, $listed['body'], 'The secret is shown once.');
        self::assertStringNotContainsString(hash('sha256', $secret), $listed['body']);
        self::assertContains($token, self::array(self::at(self::decode($listed['body']), 'tokens')));
    }

    public function testATokenCanBePublishEnabled(): void
    {
        $token = $this->createToken($this->accountId, publish: true)['token'];

        self::assertTrue($token['publish']);
    }

    public function testTokenCreationNeedsTheCsrfTokenAndAValidName(): void
    {
        $noCsrf = $this->panel('POST', "accounts/$this->accountId/tokens", ['name' => 'Claude'], headers: ['X-Leporello-Csrf' => '']);
        $noName = $this->panel('POST', "accounts/$this->accountId/tokens", ['name' => '']);
        $badSwitch = $this->panel('POST', "accounts/$this->accountId/tokens", ['name' => 'Claude', 'publish' => 'ja']);
        $loggedOut = $this->request('POST', "/panel/api/accounts/$this->accountId/tokens", ['Content-Type' => 'application/json'], '{"name":"Claude"}');

        self::assertSame([403, 400, 400, 401], [$noCsrf['status'], $noName['status'], $badSwitch['status'], $loggedOut['status']]);
    }

    public function testAnEditorCreatesTokensForThemselvesButNotForOthers(): void
    {
        $editor = $this->createEditor($this->anna, 'ben@backstube-moewe.test', 'Roggen und Dinkel 42');
        $ben = $this->logIn('ben@backstube-moewe.test', 'Roggen und Dinkel 42', from: '127.0.0.2');

        $own = $this->panel('POST', "accounts/$editor/tokens", ['name' => 'Bens Claude'], as: $ben);
        $annas = $this->panel('POST', "accounts/$this->accountId/tokens", ['name' => 'Fremd'], as: $ben);
        $listAnnas = $this->panel('GET', "accounts/$this->accountId/tokens", as: $ben);
        $byAdmin = $this->panel('POST', "accounts/$editor/tokens", ['name' => 'Von Anna für Ben']);

        self::assertSame(201, $own['status'], $own['body']);
        self::assertSame(403, $annas['status'], $annas['body']);
        self::assertSame(403, $listAnnas['status'], $listAnnas['body']);
        self::assertSame(201, $byAdmin['status'], 'An admin creates tokens for anyone.');
        self::assertSame(404, $this->panel('POST', 'accounts/us_01JFQ9N0B0DY00000000000000/tokens', ['name' => 'Niemand'])['status']);
    }

    public function testATokenAuthenticatesAsBearerOrXApiKey(): void
    {
        $bearer = $this->call('tools/list');
        $apiKey = $this->call('tools/list', headers: ['Authorization' => null, 'X-Api-Key' => $this->token]);

        self::assertSame(200, $bearer['status'], $bearer['body']);
        self::assertSame(200, $apiKey['status'], $apiKey['body']);
        self::assertSame(self::at(self::decode($bearer['body']), 'result'), self::at(self::decode($apiKey['body']), 'result'));
    }

    public function testMissingUnknownAndRevokedTokensGet401(): void
    {
        $created = $this->createToken($this->accountId);
        $revoked = $this->panel('DELETE', "accounts/$this->accountId/tokens/" . self::string($created['token']['id']));
        self::assertSame(200, $revoked['status'], $revoked['body']);
        self::assertIsString(self::at(self::decode($revoked['body']), 'token', 'revokedAt'));

        $none = $this->call('tools/list', headers: ['Authorization' => null]);
        $unknown = $this->call('tools/list', token: 'lep_' . str_repeat('A', 43));
        $garbage = $this->call('tools/list', token: 'nicht ein Token');
        $unknownKey = $this->call('tools/list', headers: ['Authorization' => null, 'X-Api-Key' => 'lep_' . str_repeat('B', 43)]);
        $wasRevoked = $this->call('tools/list', token: $created['secret']);

        self::assertSame(401, $none['status']);
        $port = substr($this->address, strrpos($this->address, ':') + 1);
        $metadata = 'resource_metadata="http://' . self::HOST . ":$port/.well-known/oauth-protected-resource/mcp\", scope=\"propose\"";
        self::assertSame("Bearer realm=\"leporello\", $metadata", $none['headers']['www-authenticate']);
        foreach (['unknown' => $unknown, 'garbage' => $garbage, 'unknown key' => $unknownKey, 'revoked' => $wasRevoked] as $case => $response) {
            self::assertSame(401, $response['status'], $case);
            self::assertSame("Bearer realm=\"leporello\", error=\"invalid_token\", $metadata", $response['headers']['www-authenticate'], $case);
            self::assertSame(-32600, self::at(self::decode($response['body']), 'error', 'code'), $case);
        }
        self::assertSame(200, $this->call('tools/list')['status'], 'Revoking one token leaves the others.');
    }

    public function testATokenInTheQueryStringGets400(): void
    {
        foreach (['token', 'access_token', 'api_key'] as $name) {
            $response = $this->call('tools/list', query: "$name=" . $this->token);

            self::assertSame(400, $response['status'], $name);
            self::assertSame(-32600, self::at(self::decode($response['body']), 'error', 'code'));
        }
    }

    public function testAForeignOriginGets403AndTheSitesOwnPasses(): void
    {
        $foreign = $this->call('tools/list', headers: ['Origin' => 'https://evil.example']);
        $http = $this->call('tools/list', headers: ['Origin' => 'http://backstube-moewe.test']);
        $own = $this->call('tools/list', headers: ['Origin' => 'https://backstube-moewe.test']);

        self::assertSame(403, $foreign['status']);
        self::assertSame(403, $http['status']);
        self::assertSame(200, $own['status'], $own['body']);
    }

    public function testNoResponseCarriesCorsHeaders(): void
    {
        $responses = [
            $this->call('tools/list', headers: ['Origin' => 'https://backstube-moewe.test']),
            $this->call('tools/list', headers: ['Origin' => 'https://evil.example']),
            $this->request('OPTIONS', '/mcp', ['Origin' => 'https://backstube-moewe.test', 'Access-Control-Request-Method' => 'POST']),
            $this->call('tools/list', headers: ['Authorization' => null]),
        ];

        foreach ($responses as $i => $response) {
            self::assertSame([], array_filter(array_keys($response['headers']), static fn (string $name): bool => str_starts_with($name, 'access-control-')), "response $i");
        }
    }

    public function testGetAndDeleteGet405WithAllowPost(): void
    {
        foreach (['GET', 'DELETE', 'OPTIONS'] as $method) {
            $response = $this->request($method, '/mcp', ['Authorization' => "Bearer $this->token", 'Accept' => 'text/event-stream']);

            self::assertSame(405, $response['status'], $method);
            self::assertSame('POST', $response['headers']['allow'], $method);
            self::assertSame('', $response['body']);
        }
    }

    /** @return iterable<string, array{array<string, ?string>, string}> */
    public static function headerMismatches(): iterable
    {
        yield 'no Mcp-Method' => [['Mcp-Method' => null], 'tools/list'];
        yield 'another Mcp-Method' => [['Mcp-Method' => 'tools/call'], 'tools/list'];
        yield 'no MCP-Protocol-Version' => [['MCP-Protocol-Version' => null], 'tools/list'];
        yield 'MCP-Protocol-Version differs from _meta' => [['MCP-Protocol-Version' => '2025-11-25'], 'tools/list'];
        yield 'no Mcp-Name' => [['Mcp-Name' => null], 'tools/call'];
        yield 'another Mcp-Name' => [['Mcp-Name' => 'get_page'], 'tools/call'];
        yield 'another Mcp-Name in Base64' => [['Mcp-Name' => '=?base64?' . base64_encode('get_page') . '?='], 'tools/call'];
    }

    /** @param array<string, ?string> $headers */
    #[DataProvider('headerMismatches')]
    public function testAHeaderMismatchGets400AndHeaderMismatch(array $headers, string $method): void
    {
        $response = $this->call($method, $method === 'tools/call' ? ['name' => 'get_site', 'arguments' => new \stdClass()] : [], headers: $headers);

        self::assertSame(400, $response['status'], $response['body']);
        $body = self::decode($response['body']);
        self::assertSame(-32020, self::at($body, 'error', 'code'));
        self::assertSame(1, self::at($body, 'id'));
    }

    public function testABase64McpNameIsDecoded(): void
    {
        $response = $this->call('tools/call', ['name' => 'get_site', 'arguments' => new \stdClass()], headers: ['Mcp-Name' => '=?base64?' . base64_encode('get_site') . '?=']);

        self::assertSame(200, $response['status'], $response['body']);
        self::assertFalse(self::at(self::decode($response['body']), 'result', 'isError'));
    }

    public function testAnUnsupportedVersionGets400WithTheSupportedOnes(): void
    {
        $response = $this->call('tools/list', version: '2027-01-01');

        self::assertSame(400, $response['status'], $response['body']);
        $error = self::at(self::decode($response['body']), 'error');
        self::assertSame(-32022, self::at($error, 'code'));
        self::assertSame(['supported' => ['2026-07-28', '2025-11-25', '2025-06-18', '2025-03-26'], 'requested' => '2027-01-01'], self::at($error, 'data'));

        $legacyHeader = $this->rpc(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'], ['MCP-Protocol-Version' => '2024-11-05']);
        self::assertSame([400, -32022], [$legacyHeader['status'], self::at(self::decode($legacyHeader['body']), 'error', 'code')], 'A legacy version the server never offered.');
    }

    public function testAModernRequestWithoutClientCapabilitiesGets400(): void
    {
        $response = $this->call('tools/list', meta: ['io.modelcontextprotocol/clientCapabilities' => null]);

        self::assertSame(400, $response['status'], $response['body']);
        self::assertSame(-32602, self::at(self::decode($response['body']), 'error', 'code'));
    }

    public function testServerDiscoverIsPublicForAnHour(): void
    {
        $response = $this->call('server/discover');

        self::assertSame(200, $response['status'], $response['body']);
        self::assertSame('application/json', $response['headers']['content-type']);
        $result = self::at(self::decode($response['body']), 'result');
        self::assertSame('complete', self::at($result, 'resultType'));
        self::assertSame(['2026-07-28', '2025-11-25', '2025-06-18', '2025-03-26'], self::at($result, 'supportedVersions'));
        self::assertSame(['tools' => []], self::at($result, 'capabilities'), 'No listChanged and no subscriptions.');
        self::assertSame([3_600_000, 'public'], [self::at($result, 'ttlMs'), self::at($result, 'cacheScope')]);
        self::assertIsString(self::at($result, 'instructions'));
        self::assertSame('leporello', self::at($result, '_meta', 'io.modelcontextprotocol/serverInfo', 'name'));
    }

    public function testToolsListIsPrivateForFiveMinutes(): void
    {
        $response = $this->call('tools/list');

        self::assertSame(200, $response['status'], $response['body']);
        $result = self::at(self::decode($response['body']), 'result');
        self::assertSame([300_000, 'private'], [self::at($result, 'ttlMs'), self::at($result, 'cacheScope')]);
        self::assertSame(['get_site', 'get_page', 'search_content', 'get_schema', 'propose_change', 'get_proposal'], array_column(self::array(self::at($result, 'tools')), 'name'));
        foreach (self::array(self::at($result, 'tools')) as $tool) {
            self::assertSame(self::at($tool, 'name') === 'propose_change'
                ? ['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false]
                : ['readOnlyHint' => true, 'openWorldHint' => false], self::at($tool, 'annotations'));
            self::assertSame('object', self::at($tool, 'outputSchema', 'type'));
            self::assertSame('object', self::at($tool, 'inputSchema', 'type'));
        }
    }

    public function testSubscriptionsListenAndUnknownMethodsGet404(): void
    {
        foreach (['subscriptions/listen', 'resources/list', 'initialize'] as $method) {
            $response = $this->call($method);

            self::assertSame(404, $response['status'], $method);
            self::assertSame(-32601, self::at(self::decode($response['body']), 'error', 'code'), $method);
        }
    }

    public function testAnUnknownToolGetsInvalidParams(): void
    {
        $response = $this->call('tools/call', ['name' => 'publish_proposal', 'arguments' => ['id' => 'cs_01JFQC011EGE00000000000000']]);

        self::assertSame(200, $response['status'], $response['body']);
        self::assertSame(-32602, self::at(self::decode($response['body']), 'error', 'code'));
    }

    public function testTheLegacyHandshakeWorksWithoutASession(): void
    {
        $init = $this->rpc(['jsonrpc' => '2.0', 'id' => 0, 'method' => 'initialize', 'params' => [
            'protocolVersion' => '2025-06-18',
            'capabilities' => new \stdClass(),
            'clientInfo' => ['name' => 'test', 'version' => '1'],
        ]]);
        $initialized = $this->rpc(['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], ['MCP-Protocol-Version' => '2025-06-18']);
        $list = $this->rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'], ['MCP-Protocol-Version' => '2025-06-18']);
        $ping = $this->rpc(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'ping'], ['MCP-Protocol-Version' => '2025-06-18']);
        $newer = $this->rpc(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'initialize', 'params' => ['protocolVersion' => '2099-01-01', 'capabilities' => new \stdClass()]]);

        self::assertSame(200, $init['status'], $init['body']);
        self::assertArrayNotHasKey('mcp-session-id', $init['headers']);
        $result = self::at(self::decode($init['body']), 'result');
        self::assertSame(['2025-06-18', ['tools' => []], 'leporello'], [self::at($result, 'protocolVersion'), self::at($result, 'capabilities'), self::at($result, 'serverInfo', 'name')]);
        self::assertArrayNotHasKey('resultType', self::array($result), 'Legacy results carry no 2026 fields.');
        self::assertSame([202, ''], [$initialized['status'], $initialized['body']]);
        self::assertArrayNotHasKey('content-type', $initialized['headers']);
        self::assertSame(['get_site', 'get_page', 'search_content', 'get_schema', 'propose_change', 'get_proposal'], array_column(self::array(self::at(self::decode($list['body']), 'result', 'tools')), 'name'));
        self::assertArrayNotHasKey('ttlMs', self::array(self::at(self::decode($list['body']), 'result')));
        self::assertSame([], self::at(self::decode($ping['body']), 'result'));
        self::assertSame('2025-11-25', self::at(self::decode($newer['body']), 'result', 'protocolVersion'), 'A version it does not know gets the newest legacy one.');
    }

    public function testABatchAndBrokenJsonGet400(): void
    {
        $batch = $this->request('POST', '/mcp', $this->headers('tools/list'), '[{"jsonrpc":"2.0","id":1,"method":"tools/list"}]');
        $broken = $this->request('POST', '/mcp', $this->headers('tools/list'), '{"jsonrpc":');
        $plain = $this->request('POST', '/mcp', ['Content-Type' => 'text/plain'] + $this->headers('tools/list'), (string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']));

        self::assertSame([400, -32600], [$batch['status'], self::at(self::decode($batch['body']), 'error', 'code')]);
        self::assertSame([400, -32700], [$broken['status'], self::at(self::decode($broken['body']), 'error', 'code')]);
        self::assertSame(415, $plain['status']);
    }

    public function testCallsOverSixtyAMinutePerTokenAreRefused(): void
    {
        $other = $this->createToken($this->accountId)['secret'];
        for ($i = 1; $i <= 60; $i++) {
            self::assertSame(200, $this->call('tools/list')['status'], "call $i");
        }

        $refused = $this->call('tools/list');
        $otherToken = $this->call('tools/list', token: $other);

        [$status, $headers, $body] = [$refused['status'], $refused['headers'], $refused['body']];
        self::assertSame(429, $status, $body);
        self::assertMatchesRegularExpression('/\A[1-9]\d?\z/', $headers['retry-after'] ?? '');
        self::assertSame(-32600, self::at(self::decode($body), 'error', 'code'));
        self::assertSame(200, $otherToken['status'], 'Each token has its own limit.');
    }

    public function testATokensUseIsTracked(): void
    {
        $id = self::string($this->tokens()[0]['id']);
        self::assertNull($this->tokens()[0]['lastUsedAt']);

        $this->call('tools/list');

        $used = $this->tokens()[0];
        self::assertSame($id, $used['id']);
        self::assertMatchesRegularExpression('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ\z/', self::string($used['lastUsedAt']));
    }

    public function testGetSiteReturnsTheSiteOverview(): void
    {
        // English on the Backstube page: the title current, the hero's title stale, five values missing.
        $this->translate('backstube', [
            'title' => ['About the bakery', 'Über die Backstube'],
            'inhalt/se_01JFQA0HER0000000000000000/titel' => ['Bread from the harbour', 'Brot vom alten Hafen'],
        ]);

        $site = $this->getSite();

        self::assertSame(['url' => 'https://backstube-moewe.test', 'sourceLanguage' => 'de', 'languages' => ['de', 'en']], self::at($site, 'site'));
        self::assertSame([
            ['id' => self::HOME, 'path' => 'home', 'url' => 'https://backstube-moewe.test/', 'template' => 'seite', 'status' => 'listed', 'title' => 'Backstube Möwe – Brot & Kuchen', 'translations' => ['en' => ['current' => 0, 'stale' => 0, 'missing' => 1]]],
            ['id' => self::BACKSTUBE, 'path' => 'backstube', 'url' => 'https://backstube-moewe.test/backstube/', 'template' => 'abschnitte', 'status' => 'listed', 'title' => 'Über die Backstube', 'translations' => ['en' => ['current' => 1, 'stale' => 1, 'missing' => 5]]],
            ['id' => 'pg_01JFQ9K0NTAKT0000000000000', 'path' => 'kontakt', 'url' => 'https://backstube-moewe.test/kontakt/', 'template' => 'seite', 'status' => 'listed', 'title' => 'Kontakt', 'translations' => ['en' => ['current' => 0, 'stale' => 0, 'missing' => 1]]],
            ['id' => 'pg_01JFQ9TERM0000000000000000', 'path' => 'termine', 'url' => 'https://backstube-moewe.test/termine/', 'template' => 'seite', 'status' => 'listed', 'title' => 'Termine', 'translations' => ['en' => ['current' => 0, 'stale' => 0, 'missing' => 1]]],
            // title, untertitel, teaser: raum opted out of translation.
            ['id' => 'pg_01JFQ9BR0T0000000000000000', 'path' => 'termine/brotbackkurs', 'url' => 'https://backstube-moewe.test/termine/brotbackkurs/', 'template' => 'termin', 'status' => 'listed', 'title' => 'Brotbackkurs', 'translations' => ['en' => ['current' => 0, 'stale' => 0, 'missing' => 3]]],
        ], self::at($site, 'pages'));

        self::assertSame(['seite', 'termin', 'abschnitte', 'angebot', 'artikel'], array_column(self::array(self::at($site, 'templates')), 'name'));
        self::assertSame(['name' => 'seite', 'label' => 'Seite', 'fields' => [['name' => 'title', 'label' => 'Titel', 'type' => 'text', 'required' => true, 'translatable' => true]]], self::at($site, 'templates', 0));
        self::assertContains(['name' => 'raum', 'label' => 'Raum', 'type' => 'text', 'required' => false, 'translatable' => false], self::array(self::at($site, 'templates', 1, 'fields')));

        self::assertSame(['hero', 'oeffnungszeiten', 'text', 'zitat'], array_column(self::array(self::at($site, 'sectionTypes')), 'name'));
        self::assertSame([
            'name' => 'hero',
            'label' => 'Titelbild',
            'description' => 'Begrüßung mit Bild',
            'variants' => [['name' => 'geteilt', 'label' => 'Bild daneben'], ['name' => 'schlicht', 'label' => 'Nur Text']],
            'tones' => [['name' => 'hell', 'label' => 'Hell'], ['name' => 'dunkel', 'label' => 'Dunkel']],
            'fields' => [
                ['name' => 'titel', 'label' => 'Überschrift', 'type' => 'text', 'required' => true, 'translatable' => true],
                ['name' => 'bild', 'label' => 'Bild', 'type' => 'image', 'required' => false, 'translatable' => false],
            ],
        ], self::at($site, 'sectionTypes', 0));
        self::assertNull(self::at($site, 'sectionTypes', 1, 'description'));

        // The fixture's one image, which the Backstube's hero and the course show. A PDF is no image.
        $this->importPdf();
        self::assertSame([[
            'id' => 'md_01JFQB00000000000000000000',
            'url' => 'https://backstube-moewe.test/media/md_01JFQB00000000000000000000/06d0819da0373ed5.jpg',
            'width' => 12,
            'height' => 8,
            'title' => null,
            'alt' => 'Ein Laib Brot',
            'caption' => null,
            'credit' => null,
            'usedOn' => [self::BACKSTUBE, 'pg_01JFQ9BR0T0000000000000000'],
        ]], self::at($this->getSite(), 'images'));
        self::assertSame([], self::at($site, 'openProposals'));
        self::assertArrayNotHasKey('nextCursor', $site);
        [$exitCode, $stdout] = $this->leporello(['media:import', __DIR__ . '/fixtures/media/film.mp4']);
        self::assertSame(0, $exitCode, $stdout);
        $film = self::decode($stdout)['media'];
        self::assertIsString($film);
        $files = self::array(self::at($this->getSite(), 'files'));
        self::assertSame(['pdf', 'pdf', 'video'], array_column($files, 'kind'));
        self::assertIsArray($files[2]);
        self::assertSame(['id' => $film, 'kind' => 'video', 'bytes' => 42394, 'title' => 'film', 'caption' => null, 'credit' => null, 'usedOn' => []], array_diff_key($files[2], ['url' => true]));
    }

    private function importPdf(): void
    {
        // The fixture's library has the flyer as it is.
        file_put_contents("$this->site.pdf", file_get_contents(__DIR__ . '/fixtures/media/flyer.pdf') . "\n");
        [$exitCode, $stdout] = $this->leporello(['media:import', "$this->site.pdf"]);
        unlink("$this->site.pdf");
        self::assertSame(0, $exitCode, $stdout);
    }

    public function testGetSiteListsOnlyTheCallersOwnOpenProposals(): void
    {
        $sameAccount = $this->createToken($this->accountId);
        $editor = $this->createEditor($this->anna, 'ben@backstube-moewe.test', 'Roggen und Dinkel 42');
        $bens = $this->createToken($editor);
        $mine = self::string($this->tokens()[0]['id']);
        $this->plantChangeSet('cs_01JFQC0M1NE00000000000000A', 'proposed', "mcp:$mine", 'Neuer Titel für die Backstube');
        $this->plantChangeSet('cs_01JFQC0M1NE00000000000000B', 'conflicted', 'mcp:' . self::string($sameAccount['token']['id']), 'Andere Öffnungszeiten');
        $this->plantChangeSet('cs_01JFQC0M1NE00000000000000C', 'rejected', "mcp:$mine", 'Abgelehnt');
        $this->plantChangeSet('cs_01JFQC0BENS00000000000000D', 'proposed', 'mcp:' . self::string($bens['token']['id']), 'Von Ben');
        $this->plantChangeSet('cs_01JFQC0ANNA00000000000000E', 'editing', "user:$this->accountId", null);

        $proposals = $this->getSite()['openProposals'];

        self::assertSame([
            ['id' => 'cs_01JFQC0M1NE00000000000000A', 'status' => 'proposed', 'note' => 'Neuer Titel für die Backstube', 'createdAt' => '2026-12-20T10:00:00Z', 'reviewUrl' => 'https://backstube-moewe.test/panel/vorschlaege/cs_01JFQC0M1NE00000000000000A'],
            ['id' => 'cs_01JFQC0M1NE00000000000000B', 'status' => 'conflicted', 'note' => 'Andere Öffnungszeiten', 'createdAt' => '2026-12-20T10:00:00Z', 'reviewUrl' => 'https://backstube-moewe.test/panel/vorschlaege/cs_01JFQC0M1NE00000000000000B'],
        ], $proposals, "One person's Assistants see each other's Proposals, and no one else's.");
    }

    public function testGetSiteIsPagedForLargeSites(): void
    {
        for ($i = 0; $i < 130; $i++) {
            $id = sprintf('pg_01JFQ9M00000000000000%05d', $i);
            mkdir(sprintf('%s/content/termine/kurs-%03d', $this->site, $i));
            file_put_contents(sprintf('%s/content/termine/kurs-%03d/page.json', $this->site, $i), (string) json_encode(['format' => 2, 'id' => $id, 'template' => 'seite', 'status' => 'listed', 'fields' => ['title' => "Kurs $i"]]));
        }

        $first = $this->getSite();
        $cursor = self::string(self::at($first, 'nextCursor'));
        $second = $this->getSite(['cursor' => $cursor]);
        $broken = $this->callTool('get_site', ['cursor' => 'nicht von hier']);

        self::assertCount(100, self::array(self::at($first, 'pages')));
        self::assertCount(35, self::array(self::at($second, 'pages')));
        self::assertArrayNotHasKey('nextCursor', $second);
        $paths = [...array_column(self::array(self::at($first, 'pages')), 'path'), ...array_column(self::array(self::at($second, 'pages')), 'path')];
        self::assertCount(135, array_unique(array_map(self::string(...), $paths)));
        self::assertSame(self::at($first, 'templates'), self::at($second, 'templates'));
        self::assertTrue(self::at($broken, 'isError'));
        self::assertStringContainsString('cursor', self::string(self::at($broken, 'content', 0, 'text')));
    }

    public function testGetSiteAnswersStructuredContentAndTheSameJsonAsText(): void
    {
        $result = $this->callTool('get_site', []);

        self::assertFalse(self::at($result, 'isError'));
        self::assertSame([['type' => 'text', 'text' => json_encode(self::at($result, 'structuredContent'), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)]], self::at($result, 'content'));
    }

    public function testGetSiteRefusesUnknownArguments(): void
    {
        $result = $this->callTool('get_site', ['seiten' => 10]);

        self::assertTrue(self::at($result, 'isError'));
        self::assertArrayNotHasKey('structuredContent', $result);
    }

    public function testNothingAnAssistantSeesCarriesASecret(): void
    {
        $this->createEditor($this->anna, 'ben@backstube-moewe.test', 'Roggen und Dinkel 42');
        $stored = $this->storageBytes();
        $response = $this->call('tools/call', ['name' => 'get_site', 'arguments' => new \stdClass()]);

        self::assertSame(200, $response['status']);
        foreach (['passwordHash', 'csrf', hash('sha256', $this->token), self::EMAIL, 'ben@backstube-moewe.test'] as $secret) {
            self::assertStringContainsString($secret, $stored, 'storage/ holds it');
            self::assertStringNotContainsString($secret, $response['body']);
        }
    }

    public function testGetPageReturnsEveryFieldWithItsPathLabelRulesValueAndTranslationState(): void
    {
        $this->translate('backstube', [
            'title' => ['About the bakery', 'Über die Backstube'],
            'inhalt/se_01JFQA0HER0000000000000000/titel' => ['Bread from the harbour', 'Brot vom alten Hafen'],
            'inhalt/se_01JFQA0ZTS0000000000000000/zeiten/it_01JFQA0Z1T0000000000000000/tage' => ['Mon–Fri', 'Mo–Fr'],
        ]);

        $page = $this->tool('get_page', ['page' => 'backstube']);

        self::assertSame([self::BACKSTUBE, 'backstube', 'https://backstube-moewe.test/backstube/', 'abschnitte', 'listed'], [$page['id'], $page['path'], $page['url'], $page['template'], $page['status']]);
        $text = 'text, at most 70 characters, one line, required, translatable';
        $hero = 'inhalt/se_01JFQA0HER0000000000000000';
        $hours = 'inhalt/se_01JFQA0ZTS0000000000000000';
        $monday = "$hours/zeiten/it_01JFQA0Z1T0000000000000000";
        $sunday = "$hours/zeiten/it_01JFQA0Z2T0000000000000000";
        self::assertSame([
            ['path' => 'title', 'label' => 'Titel', 'type' => 'text', 'rules' => $text, 'value' => 'Über die Backstube', 'translations' => ['en' => ['state' => 'current', 'value' => 'About the bakery']]],
            ['path' => 'inhalt', 'label' => 'Inhalt', 'type' => 'sections', 'rules' => 'sections of the types hero, oeffnungszeiten, text, required', 'value' => ['se_01JFQA0HER0000000000000000', 'se_01JFQA0ZTS0000000000000000', 'se_01JFQA0TXT0000000000000000']],
            ['path' => "$hero/titel", 'label' => 'Überschrift', 'type' => 'text', 'rules' => $text, 'value' => 'Brot vom Hafen', 'translations' => ['en' => ['state' => 'stale', 'value' => 'Bread from the harbour']]],
            ['path' => "$hero/bild", 'label' => 'Bild', 'type' => 'image', 'rules' => 'image: a media ID, md_…', 'value' => 'md_01JFQB00000000000000000000'],
            ['path' => "$hours/titel", 'label' => 'Überschrift', 'type' => 'text', 'rules' => 'text, one line, translatable', 'value' => 'Öffnungszeiten', 'translations' => ['en' => ['state' => 'missing']]],
            ['path' => "$hours/zeiten", 'label' => 'Zeiten', 'type' => 'list', 'rules' => "list of items {id, fields: {tage, zeit}}, set as one value; keep each item's id, and leave it out for a new item", 'value' => [
                ['id' => 'it_01JFQA0Z1T0000000000000000', 'fields' => ['tage' => 'Mo–Fr', 'zeit' => '7–18 Uhr']],
                ['id' => 'it_01JFQA0Z2T0000000000000000', 'fields' => ['tage' => 'So', 'zeit' => null]],
            ]],
            ['path' => "$monday/tage", 'label' => 'Tage', 'type' => 'text', 'rules' => 'text, one line, required, translatable', 'value' => 'Mo–Fr', 'translations' => ['en' => ['state' => 'current', 'value' => 'Mon–Fri']]],
            ['path' => "$monday/zeit", 'label' => 'Uhrzeit', 'type' => 'text', 'rules' => 'text, one line, translatable. Leer heißt geschlossen.', 'value' => '7–18 Uhr', 'translations' => ['en' => ['state' => 'missing']]],
            ['path' => "$sunday/tage", 'label' => 'Tage', 'type' => 'text', 'rules' => 'text, one line, required, translatable', 'value' => 'So', 'translations' => ['en' => ['state' => 'missing']]],
            // Empty, so there is nothing to translate.
            ['path' => "$sunday/zeit", 'label' => 'Uhrzeit', 'type' => 'text', 'rules' => 'text, one line, translatable. Leer heißt geschlossen.', 'value' => null, 'translations' => []],
            [
                'path' => 'inhalt/se_01JFQA0TXT0000000000000000/text',
                'label' => 'Text',
                'type' => 'richtext',
                'rules' => 'rich text as Markdown with paragraphs, ## ### headings; **bold**, [links](url); the Embeds hinweis as ```embed blocks of JSON {"type", "id", "fields"}; write \ before a literal * [ ] or \, required, translatable',
                'value' => "## Unser Brot\n\n```embed\n{\"type\":\"hinweis\",\"id\":\"em_01JFQA0H1NWE1S000000000000\",\"fields\":{\"text\":\"Montags backen wir nur Brot.\",\"ziel\":null}}\n```\n\nMit **Sauerteig**",
                'translations' => ['en' => ['state' => 'missing']],
            ],
        ], $page['fields']);

        $tones = [['name' => 'hell', 'label' => 'Hell'], ['name' => 'dunkel', 'label' => 'Dunkel']];
        self::assertSame([
            ['path' => $hero, 'id' => 'se_01JFQA0HER0000000000000000', 'type' => 'hero', 'label' => 'Titelbild', 'variant' => 'geteilt', 'tone' => 'dunkel', 'hidden' => false, 'variants' => [['name' => 'geteilt', 'label' => 'Bild daneben'], ['name' => 'schlicht', 'label' => 'Nur Text']], 'tones' => $tones],
            ['path' => $hours, 'id' => 'se_01JFQA0ZTS0000000000000000', 'type' => 'oeffnungszeiten', 'label' => 'Öffnungszeiten', 'variant' => 'tabelle', 'tone' => 'hell', 'hidden' => false, 'variants' => [['name' => 'tabelle', 'label' => 'Tabelle']], 'tones' => $tones],
            ['path' => 'inhalt/se_01JFQA0TXT0000000000000000', 'id' => 'se_01JFQA0TXT0000000000000000', 'type' => 'text', 'label' => 'Text', 'variant' => 'normal', 'tone' => 'hell', 'hidden' => false, 'variants' => [['name' => 'normal', 'label' => 'Normal'], ['name' => 'zentriert', 'label' => 'Zentriert']], 'tones' => [['name' => 'hell', 'label' => 'Hell']]],
        ], $page['sections']);
        self::assertSame([], $page['pendingProposals']);
    }

    public function testGetPageShowsEveryCoreFieldTypeByIdOrPath(): void
    {
        $byPath = $this->tool('get_page', ['page' => 'termine/brotbackkurs']);
        $byId = $this->tool('get_page', ['page' => 'pg_01JFQ9BR0T0000000000000000']);

        self::assertSame($byPath, $byId);
        $fields = array_column(self::array($byPath['fields']), null, 'path');
        $show = static fn (string $path): array => [self::at($fields, $path, 'type'), self::at($fields, $path, 'rules'), self::at($fields, $path, 'value')];
        self::assertSame(['text', 'text, at most 200 characters, may hold line breaks, translatable. Steht unter dem Titel.', "Sauerteig von Grund auf\nmit Anna aus der Backstube"], $show('untertitel'));
        self::assertSame(['text', 'text, one line', 'Backstube'], $show('raum'));
        self::assertArrayNotHasKey('translations', self::array($fields['raum']), 'raum opted out of translation.');
        self::assertSame(['richtext', 'rich text as Markdown with paragraphs, ## ### headings, "- " lists; **bold**, *italic*, [links](url); write \ before a literal * [ ] or \, at most 280 characters of text, translatable', "## Brot wie früher\n\nDrei Stunden **Sauerteig**, dann [Rezepte](https://example.org/rezepte)\n\n- Schürze mitbringen"], $show('teaser'));
        self::assertSame(['link', 'link: an https, http, mailto or tel URL, or a page or media ID (pg_…, md_…) with an optional #fragment; pg_…#se_… leads to that Section', 'mailto:kurse@example.org'], $show('anmeldung'));
        self::assertSame(['date', 'date and time as YYYY-MM-DDTHH:MM, required', '2027-02-14T10:00'], $show('start'));
        self::assertSame(['date', 'date as YYYY-MM-DD', null], $show('ende'));
        self::assertSame(['time', 'time as HH:MM', '09:45'], $show('einlass'));
        self::assertSame(['number', 'number with at most 2 decimals, in €', 49.5], $show('preis'));
        self::assertSame(['number', 'whole number', 12], $show('plaetze'));
        self::assertSame(['select', 'one of kurs (Kurs), fest (Fest), markt (Markt)', 'kurs'], $show('kategorie'));
        self::assertSame(['toggle', 'true or false', false], $show('ausgebucht'));
        self::assertSame(['tel', 'phone number', '+49 4298 123456'], $show('telefon'));
        self::assertSame(['email', 'email address', 'kurse@example.org'], $show('email'));
        self::assertSame([], $byPath['sections']);
    }

    public function testGetPageListsThePendingProposalsThatTouchThePage(): void
    {
        $mine = 'mcp:' . self::string($this->tokens()[0]['id']);
        $bens = 'mcp:' . self::string($this->createToken($this->createEditor($this->anna, 'ben@backstube-moewe.test', 'Roggen und Dinkel 42'))['token']['id']);
        $this->plantChangeSet('cs_01JFQC0M1NE00000000000000A', 'proposed', $mine, 'Neuer Titel', self::BACKSTUBE);
        $this->plantChangeSet('cs_01JFQC0BENS00000000000000B', 'conflicted', $bens, 'Von Ben', self::BACKSTUBE);
        $this->plantChangeSet('cs_01JFQC0M1NE00000000000000C', 'rejected', $mine, 'Abgelehnt', self::BACKSTUBE);
        $this->plantChangeSet('cs_01JFQC0M1NE00000000000000D', 'proposed', $mine, 'Andere Seite');
        $this->plantChangeSet('cs_01JFQC0ANNA00000000000000E', 'editing', "user:$this->accountId", null, self::BACKSTUBE);
        $this->plantChangeSet('cs_01JFQC0ANNA00000000000000F', 'approved', "user:$this->accountId", 'Geplant', self::BACKSTUBE);

        $page = $this->tool('get_page', ['page' => self::BACKSTUBE]);

        self::assertSame(['cs_01JFQC0BENS00000000000000B', 'cs_01JFQC0M1NE00000000000000A'], $page['pendingProposals'], "Every Assistant's open Proposals on this Page, and none of a person's Change sets.");
    }

    public function testGetPageNamesAnUnknownPage(): void
    {
        foreach ([['page' => 'gibt-es-nicht'], ['page' => 'pg_01JFQ9N1CHT0000000000000000'], [], ['page' => 'home', 'lang' => 'en']] as $arguments) {
            $result = $this->callTool('get_page', $arguments);

            self::assertTrue(self::at($result, 'isError'), (string) json_encode($arguments));
            self::assertArrayNotHasKey('structuredContent', $result);
        }
        self::assertStringContainsString('get_site', self::string(self::at($this->callTool('get_page', ['page' => 'gibt-es-nicht']), 'content', 0, 'text')));
    }

    public function testGetSchemaListsTemplatesAndSectionTypesAsEnums(): void
    {
        $tools = array_column(self::array(self::at(self::decode($this->call('tools/list')['body']), 'result', 'tools')), null, 'name');

        self::assertSame(['seite', 'termin', 'abschnitte', 'angebot', 'artikel'], self::at($tools, 'get_schema', 'inputSchema', 'properties', 'template', 'enum'));
        self::assertSame(['hero', 'oeffnungszeiten', 'text', 'zitat'], self::at($tools, 'get_schema', 'inputSchema', 'properties', 'sectionType', 'enum'));
    }

    public function testGetSchemaReturnsJsonSchemaForATemplate(): void
    {
        $termin = $this->tool('get_schema', ['template' => 'termin']);

        self::assertSame(['template', 'termin', 'Termin', null, [], []], [$termin['kind'], $termin['name'], $termin['label'], $termin['description'], $termin['variants'], $termin['tones']]);
        $schema = self::array($termin['schema']);
        self::assertSame(['https://json-schema.org/draft/2020-12/schema', 'object', false], [$schema['$schema'], $schema['type'], $schema['additionalProperties']]);
        self::assertSame(['title', 'untertitel', 'raum', 'teaser', 'bild', 'anmeldung', 'start', 'ende', 'einlass', 'preis', 'plaetze', 'kategorie', 'ausgebucht', 'telefon', 'email'], $schema['required'], 'Every key is there; an empty one holds null.');
        $properties = self::array($schema['properties']);
        self::assertSame(['title' => 'Titel', 'description' => 'text, at most 70 characters, one line, required, translatable', 'type' => 'string', 'minLength' => 1, 'maxLength' => 70, 'pattern' => '^[^\r\n]*$'], $properties['title']);
        self::assertSame(['type' => 'string', 'minLength' => 1], self::at($properties, 'teaser', 'anyOf', 0), 'Rich text is Markdown.');
        self::assertSame(['type' => 'null'], self::at($properties, 'teaser', 'anyOf', 1));
        self::assertSame(['type' => 'string', 'enum' => ['kurs', 'fest', 'markt']], self::at($properties, 'kategorie', 'anyOf', 0));
        self::assertSame(['number', 'integer', 'boolean'], [self::at($properties, 'preis', 'anyOf', 0, 'type'), self::at($properties, 'plaetze', 'anyOf', 0, 'type'), self::at($properties, 'ausgebucht', 'anyOf', 0, 'type')]);
        self::assertSame('^md_[0-9A-HJKMNP-TV-Z]{26}$', self::at($properties, 'bild', 'pattern'));
        self::assertSame('^\d{4}-\d{2}-\d{2}T([01]\d|2[0-3]):[0-5]\d$', self::at($properties, 'start', 'pattern'));

        $angebot = self::array($this->tool('get_schema', ['template' => 'angebot'])['schema']);
        self::assertSame(['von', 'bis'], self::at($angebot, 'properties', 'gilt', 'required'), "A custom Field is its type's value shape.");
    }

    public function testGetSchemaListsTheSectionTypesASectionsFieldAllows(): void
    {
        $inhalt = self::at($this->tool('get_schema', ['template' => 'abschnitte']), 'schema', 'properties', 'inhalt');
        $sections = self::array(self::at($inhalt, 'items', 'oneOf'));

        self::assertSame([['const' => 'hero'], ['const' => 'oeffnungszeiten'], ['const' => 'text']], array_map(static fn (mixed $section): mixed => self::at($section, 'properties', 'type'), $sections));
        self::assertSame(['type' => 'string', 'enum' => ['geteilt', 'schlicht']], self::at($sections, 0, 'properties', 'variant'));
        self::assertSame(['type' => 'string', 'enum' => ['hell', 'dunkel']], self::at($sections, 0, 'properties', 'tone'));
        self::assertSame(['type', 'variant', 'tone', 'fields'], self::at($sections, 0, 'required'), 'A new Section leaves out its id.');
    }

    public function testGetSchemaReturnsASectionTypeWithItsVariantsAndTones(): void
    {
        $hero = $this->tool('get_schema', ['sectionType' => 'hero']);

        self::assertSame(['sectionType', 'hero', 'Titelbild', 'Begrüßung mit Bild'], [$hero['kind'], $hero['name'], $hero['label'], $hero['description']]);
        self::assertSame([['name' => 'geteilt', 'label' => 'Bild daneben'], ['name' => 'schlicht', 'label' => 'Nur Text']], $hero['variants']);
        self::assertSame([['name' => 'hell', 'label' => 'Hell'], ['name' => 'dunkel', 'label' => 'Dunkel']], $hero['tones']);
        self::assertSame(['geteilt', 'schlicht'], self::at($hero, 'schema', 'properties', 'variant', 'enum'));
        self::assertSame(['hell', 'dunkel'], self::at($hero, 'schema', 'properties', 'tone', 'enum'));
        self::assertSame(['titel', 'bild'], array_keys(self::array(self::at($hero, 'schema', 'properties', 'fields', 'properties'))));
        self::assertSame(['type' => 'string', 'pattern' => '^it_[0-9A-HJKMNP-TV-Z]{26}$'], self::at($this->tool('get_schema', ['sectionType' => 'oeffnungszeiten']), 'schema', 'properties', 'fields', 'properties', 'zeiten', 'anyOf', 0, 'items', 'properties', 'id'));
    }

    public function testGetSchemaTakesOneTemplateOrSectionType(): void
    {
        foreach ([[], ['template' => 'termin', 'sectionType' => 'hero'], ['template' => 'hero'], ['name' => 'termin']] as $arguments) {
            self::assertTrue(self::at($this->callTool('get_schema', $arguments), 'isError'), (string) json_encode($arguments));
        }
    }

    /** @return iterable<string, array{string, array<string, string>}> */
    public static function toolCalls(): iterable
    {
        yield 'get_site' => ['get_site', []];
        yield 'get_page' => ['get_page', ['page' => 'backstube']];
        yield 'get_schema' => ['get_schema', ['template' => 'abschnitte']];
    }

    /** @param array<string, string> $arguments */
    #[DataProvider('toolCalls')]
    public function testEveryToolAnswersStructuredContentAndTheSameJsonAsText(string $tool, array $arguments): void
    {
        $response = $this->call('tools/call', ['name' => $tool, 'arguments' => (object) $arguments]);

        $body = json_decode($response['body'], false, flags: JSON_THROW_ON_ERROR);
        self::assertInstanceOf(\stdClass::class, $body);
        $result = $body->result;
        self::assertInstanceOf(\stdClass::class, $result);
        self::assertFalse($result->isError);
        self::assertEquals([(object) ['type' => 'text', 'text' => json_encode($result->structuredContent, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION)]], $result->content);
    }

    public function testRichTextComesBackAsMarkdown(): void
    {
        $this->plantPage('aktuelles', (string) file_get_contents(__DIR__ . '/fixtures/artikel.page.json'));

        $text = self::at(array_column(self::array($this->tool('get_page', ['page' => 'aktuelles'])['fields']), 'value', 'path'), 'text');

        self::assertSame(<<<'MD'
            ## Dinkelbrot

            Ab Montag **frisch** und *warm*, ***jeden Tag***. [Mehr](https://example.org/dinkel?sorte=1&gross=ja)

            ### Sorten

            - Dinkel
            - Roggen

            3. Teig
            4. Ofen

            ```embed
            {"type":"hinweis","id":"em_01JFQC00000000000000000001","fields":{"text":"Montags geschlossen","ziel":"pg_01JFQ9H0ME0000000000000000"}}
            ```

            ```embed
            {"type":"bild","id":"em_01JFQC00000000000000000002","fields":{"bild":"md_01JFQB00000000000000000000","alt":"Dinkelbrot & Roggenbrot"}}
            ```

            [Anrufen](tel:+49-4298-123456), [zum Kurs](pg_01JFQ9BR0T0000000000000000#anmeldung) oder die [Preisliste](md_01JFQD00000000000000000000).

            ```embed
            {"type":"knopf","id":"em_01JFQC00000000000000000003","fields":{"text":"Jetzt anmelden","ziel":"pg_01JFQ9BR0T0000000000000000"}}
            ```

            ```embed
            {"type":"download","id":"em_01JFQC00000000000000000004","fields":{"text":"Preisliste (PDF)","datei":"md_01JFQD00000000000000000000"}}
            ```
            MD, $text);
    }

    /**
     * #73's propose_change writes Markdown back, so what get_page shows must read back as the stored
     * document: every node and mark, in every combination of marks, and text that looks like Markdown.
     */
    public function testRichTextMarkdownReadsBackAsTheSameDocument(): void
    {
        $document = ['type' => 'doc', 'content' => [...self::everyNode(), ...self::everyMarkCombination()]];
        $page = self::array(json_decode((string) file_get_contents(__DIR__ . '/fixtures/artikel.page.json'), true));
        $page['fields'] = ['title' => 'Neu in der Backstube', 'text' => $document];
        $this->plantPage('aktuelles', (string) json_encode($page, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));

        $markdown = self::string(self::at(array_column(self::array($this->tool('get_page', ['page' => 'aktuelles'])['fields']), 'value', 'path'), 'text'));
        file_put_contents("$this->site.md", $markdown);
        [$exitCode, $stdout] = $this->leporello(['richtext:from-markdown', "$this->site.md"]);
        unlink("$this->site.md");

        self::assertSame(0, $exitCode, $stdout);
        self::assertSame($document, self::at(self::decode($stdout), 'doc'));
    }

    public function testMarkdownAssistantsWriteReadsAsRichText(): void
    {
        $markdown = "# Titel\n\nEin *kursiver **und fetter** Satz* mit\n[Link](https://de.wikipedia.org/wiki/Brot_(Begriffsklärung)).\n\n* eins\n* zwei\n  weiter\n\n1) erstens\n\n2) zweitens";
        file_put_contents("$this->site.md", $markdown);
        [$exitCode, $stdout] = $this->leporello(['richtext:from-markdown', "$this->site.md"]);
        unlink("$this->site.md");

        self::assertSame(0, $exitCode, $stdout);
        $text = static fn (string $text, string ...$marks): array => ['type' => 'text', ...($marks === [] ? [] : ['marks' => array_map(static fn (string $mark): array => str_starts_with($mark, 'http') ? ['type' => 'link', 'attrs' => ['href' => $mark]] : ['type' => $mark], $marks)]), 'text' => $text];
        $item = static fn (string $text): array => ['type' => 'listItem', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]]];
        self::assertSame(['type' => 'doc', 'content' => [
            ['type' => 'heading', 'attrs' => ['level' => 1], 'content' => [$text('Titel')]],
            ['type' => 'paragraph', 'content' => [
                $text('Ein '),
                $text('kursiver ', 'italic'),
                $text('und fetter', 'bold', 'italic'),
                $text(' Satz', 'italic'),
                $text(' mit '),
                $text('Link', 'https://de.wikipedia.org/wiki/Brot_(Begriffsklärung)'),
                $text('.'),
            ]],
            ['type' => 'bulletList', 'content' => [$item('eins'), $item('zwei weiter')]],
            ['type' => 'orderedList', 'content' => [$item('erstens'), $item('zweitens')]],
        ]], self::at(self::decode($stdout), 'doc'));
    }

    public function testMarkdownThatIsNotRichTextIsRefusedWithTheReason(): void
    {
        foreach (['**offen' => 'not closed', '[Text] dahinter' => '[text](url)', 'a ] b' => 'No [', "```php\necho 1;\n```" => 'embed', "```embed\n{\"fields\": {}}\n```" => '"type"', '[**fett](x)**' => 'Close **'] as $markdown => $reason) {
            file_put_contents("$this->site.md", $markdown);
            [$exitCode, $stdout] = $this->leporello(['richtext:from-markdown', "$this->site.md"]);

            self::assertSame(1, $exitCode, $markdown);
            self::assertStringContainsString($reason, self::string(self::at(self::decode($stdout), 'error')), $markdown);
        }
        unlink("$this->site.md");
    }

    /**
     * Every node a rich text Field may hold, and text that would read as Markdown unless escaped.
     *
     * @return list<array<string, mixed>>
     */
    private static function everyNode(): array
    {
        $text = static fn (string $text, array ...$marks): array => ['type' => 'text', ...($marks === [] ? [] : ['marks' => $marks]), 'text' => $text];
        $paragraph = static fn (array ...$content): array => ['type' => 'paragraph', 'content' => $content];
        $item = static fn (array ...$content): array => ['type' => 'listItem', 'content' => $content];
        $bold = ['type' => 'bold'];
        $italic = ['type' => 'italic'];
        $embed = static fn (string $type, string $id, array $fields): array => ['type' => 'embed', 'attrs' => ['id' => $id, 'type' => $type, 'fields' => $fields]];

        return [
            ...array_map(static fn (int $level): array => ['type' => 'heading', 'attrs' => ['level' => $level], 'content' => [$text("Ebene $level")]], range(1, 6)),
            ['type' => 'heading', 'attrs' => ['level' => 2]],
            ['type' => 'heading', 'attrs' => ['level' => 3], 'content' => [$text(' # mit *Sternen* '), $text('fett', $bold)]],
            ['type' => 'paragraph'],
            ...array_map(static fn (string $line): array => $paragraph($text($line)), [
                '# keine Überschrift', '#', '###### auch nicht', '- kein Punkt', '-', '+ kein Punkt', '* kein Punkt', '1. kein Schritt', '3) auch keiner',
                '```embed', '\\', '<br>', '<BR />', ' führendes Leerzeichen', "\tTab", "Zeile\numbrochen\n\nmit Leerzeile\r\nund CRLF", 'Sterne * und ** und [Klammern] und \\ Schrägstriche',
                '_unterstrichen_ und `Code` und <b>HTML</b> & &amp; Entities', 'endet mit Leerzeichen ', 'endet mit \\', '+49 4298 123456', 'Möwe – Brot & Kuchen 🥖',
            ]),
            $paragraph($text(' kursiv mit Leerzeichen', $italic), $text(' danach')),
            $paragraph($text('Drei '), $text('Sauerteig ', $bold), $text('und '), $text(' warm ', $italic)),
            $paragraph(
                $text('Klammern', ['type' => 'link', 'attrs' => ['href' => 'https://de.wikipedia.org/wiki/Brot_(Begriffsklärung)']]),
                $text(', '),
                $text('Mail', ['type' => 'link', 'attrs' => ['href' => 'mailto:kurse@example.org']]),
                $text(' und '),
                $text('Seite', ['type' => 'link', 'attrs' => ['href' => 'pg_01JFQ9BR0T0000000000000000#anmeldung']]),
                $text(' mit [eckigen] Klammern', $bold, ['type' => 'link', 'attrs' => ['href' => 'md_01JFQD00000000000000000000']]),
            ),
            ['type' => 'bulletList', 'content' => [
                $item($paragraph($text('Dinkel'))),
                $item($paragraph($text('Roggen')), ['type' => 'bulletList', 'content' => [$item($paragraph($text('hell'))), $item($paragraph($text('dunkel')), ['type' => 'orderedList', 'content' => [$item($paragraph($text('tief')))]])]]),
                $item($paragraph($text('zwei')), $paragraph($text('Absätze'))),
                $item(['type' => 'paragraph']),
                $item($paragraph($text('- sieht aus wie ein Punkt'))),
                $item(),
            ]],
            ['type' => 'bulletList', 'content' => [$item($paragraph($text('gleich danach eine zweite Liste')))]],
            ['type' => 'bulletList', 'content' => [$item($paragraph($text('und eine dritte')))]],
            ['type' => 'orderedList', 'content' => [$item($paragraph($text('eins')))]],
            ['type' => 'orderedList', 'attrs' => ['start' => 3], 'content' => [$item($paragraph($text('drei'))), $item($paragraph($text('vier')))]],
            ['type' => 'orderedList', 'attrs' => ['start' => 0], 'content' => [$item($paragraph($text('null')))]],
            ['type' => 'orderedList', 'attrs' => ['start' => 9], 'content' => [$item($paragraph($text('neun'))), $item($paragraph($text('zehn')), $paragraph($text("breiter\nMarker")))]],
            $embed('hinweis', 'em_01JFQC00000000000000000001', ['text' => "Achtung:\n```\n\"zitiert\" \\ \u{2028}", 'ziel' => null]),
            $embed('bild', 'em_01JFQC00000000000000000002', ['bild' => 'md_01JFQB00000000000000000000', 'alt' => 'Dinkelbrot & Roggenbrot', 'zahl' => 1.0, 'leer' => []]),
            $embed('knopf', 'em_01JFQC00000000000000000003', ['text' => 'Jetzt anmelden', 'ziel' => 'pg_01JFQ9BR0T0000000000000000']),
            $embed('download', 'em_01JFQC00000000000000000004', ['text' => 'Preisliste (PDF)', 'datei' => 'md_01JFQD00000000000000000000']),
            $paragraph($text('nach den Embeds')),
        ];
    }

    /**
     * One paragraph for each run of three text nodes whose marks differ from their neighbour's.
     *
     * @return list<array<string, mixed>>
     */
    private static function everyMarkCombination(): array
    {
        $link = static fn (string $href): array => ['type' => 'link', 'attrs' => ['href' => $href]];
        $sets = [[], [['type' => 'bold']], [['type' => 'italic']], [['type' => 'bold'], ['type' => 'italic']]];
        foreach ([[], [['type' => 'bold']], [['type' => 'italic']], [['type' => 'bold'], ['type' => 'italic']]] as $marks) {
            $sets[] = [...$marks, $link('https://example.org/a')];
        }
        $sets[] = [$link('https://example.org/b')];
        $sets[] = [['type' => 'italic'], $link('https://example.org/b')];
        $paragraphs = [];
        foreach ($sets as $first) {
            foreach ($sets as $second) {
                foreach ($sets as $third) {
                    if ($first === $second || $second === $third) {
                        continue;
                    }
                    $paragraphs[] = ['type' => 'paragraph', 'content' => array_map(
                        static fn (array $marks, string $text): array => ['type' => 'text', ...($marks === [] ? [] : ['marks' => $marks]), 'text' => $text],
                        [$first, $second, $third],
                        ['eins', 'zwei', 'drei'],
                    )];
                }
            }
        }

        return $paragraphs;
    }

    /**
     * The structured result of a tool call that must succeed.
     *
     * @param array<string, mixed> $arguments
     * @return array<mixed>
     */
    private function tool(string $name, array $arguments): array
    {
        $result = $this->callTool($name, $arguments);
        self::assertFalse(self::at($result, 'isError'), self::string(self::at($result, 'content', 0, 'text')));

        return self::array(self::at($result, 'structuredContent'));
    }

    private function plantPage(string $path, string $json): void
    {
        mkdir("$this->site/content/$path");
        file_put_contents("$this->site/content/$path/page.json", $json);
    }

    /**
     * The fields of a get_site result.
     *
     * @param array<string, mixed> $arguments
     * @return array<mixed>
     */
    private function getSite(array $arguments = []): array
    {
        $result = $this->callTool('get_site', $arguments);
        self::assertFalse(self::at($result, 'isError'), self::string(self::at($result, 'content', 0, 'text')));
        return self::array(self::at($result, 'structuredContent'));
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<mixed> the tool result
     */
    private function callTool(string $name, array $arguments): array
    {
        $response = $this->call('tools/call', ['name' => $name, 'arguments' => (object) $arguments]);
        self::assertSame(200, $response['status'], $response['body']);
        $result = self::at(self::decode($response['body']), 'result');
        self::assertIsArray($result, $response['body']);

        return $result;
    }

    /**
     * A modern request: `_meta` and the headers 2026-07-28 asks for, with Anna's token.
     *
     * @param array<string, mixed> $params
     * @param array<string, ?string> $headers added to the defaults; null drops one
     * @param array<string, mixed> $meta added to the defaults; null drops one
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function call(string $method, array $params = [], ?string $token = null, array $headers = [], array $meta = [], string $version = self::VERSION, string $query = ''): array
    {
        $params['_meta'] = array_filter([
            'io.modelcontextprotocol/protocolVersion' => $version,
            'io.modelcontextprotocol/clientCapabilities' => new \stdClass(),
            ...$meta,
        ], static fn (mixed $value): bool => $value !== null);
        $headers = [
            'MCP-Protocol-Version' => $version,
            'Mcp-Method' => $method,
            ...(is_string($params['name'] ?? null) ? ['Mcp-Name' => $params['name']] : []),
            ...$headers,
        ];

        return $this->rpc(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params], $headers, $token, $query);
    }

    /**
     * @param array<string, mixed> $message
     * @param array<string, ?string> $headers
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function rpc(array $message, array $headers = [], ?string $token = null, string $query = ''): array
    {
        $headers = array_filter([...$this->headers(null, $token), ...$headers], static fn (?string $value): bool => $value !== null);

        return $this->request('POST', '/mcp' . ($query === '' ? '' : "?$query"), $headers, (string) json_encode($message, JSON_UNESCAPED_UNICODE));
    }

    /** @return array<string, string> */
    private function headers(?string $method, ?string $token = null): array
    {
        return [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json, text/event-stream',
            'Authorization' => 'Bearer ' . ($token ?? $this->token),
            ...($method === null ? [] : ['MCP-Protocol-Version' => self::VERSION, 'Mcp-Method' => $method]),
        ];
    }

    /**
     * @return array{token: array<mixed>, secret: string}
     */
    private function createToken(string $account, bool $publish = false): array
    {
        $proof = $publish ? ['password' => self::PASSWORD, 'code' => $this->nextCode(self::EMAIL)] : [];
        $response = $this->panel('POST', "accounts/$account/tokens", ['name' => 'Claude', 'publish' => $publish] + $proof);
        self::assertSame(201, $response['status'], $response['body']);
        $body = self::decode($response['body']);
        self::assertIsArray(self::at($body, 'token'));

        return ['token' => self::at($body, 'token'), 'secret' => self::string(self::at($body, 'secret'))];
    }

    /** @return list<array<mixed>> Anna's tokens as the panel lists them */
    private function tokens(): array
    {
        $response = $this->panel('GET', "accounts/$this->accountId/tokens");
        self::assertSame(200, $response['status'], $response['body']);
        $tokens = self::at(self::decode($response['body']), 'tokens');
        self::assertIsArray($tokens);

        return array_values(array_filter($tokens, 'is_array'));
    }

    private function plantChangeSet(string $id, string $status, string $author, ?string $note, string $page = self::HOME): void
    {
        if (!is_dir("$this->site/content/.changes/pending")) {
            mkdir("$this->site/content/.changes/pending", 0777, true);
        }
        file_put_contents("$this->site/content/.changes/pending/$id.json", (string) json_encode(array_filter([
            'id' => $id,
            'status' => $status,
            ...($status === 'editing' ? ['rev' => 1, 'baseSeq' => 0] : []),
            'format' => 2,
            'author' => $author,
            'createdAt' => '2026-12-20T10:00:00Z',
            'changes' => [['page' => $page, 'field' => 'title', 'before' => 'Backstube Möwe – Brot & Kuchen', 'after' => 'Backstube Möwe']],
            'note' => $note,
        ], static fn (mixed $value): bool => $value !== null)));
    }

    /**
     * Writes a Page's English Translations, which the fixture has none of.
     *
     * @param array<string, array{string, string}> $translations path => [English value, the German value it was made from]
     */
    private function translate(string $path, array $translations): void
    {
        $file = "$this->site/content/$path/page.json";
        $page = self::array(json_decode((string) file_get_contents($file), true));
        $english = [];
        foreach ($translations as $field => [$value, $from]) {
            $english[$field] = ['value' => $value, 'source' => substr(hash('sha256', (string) json_encode($from, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)), 0, 16)];
        }
        $page['translations'] = ['en' => $english];
        file_put_contents($file, (string) json_encode($page, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /** Every file in `storage/`, each its path and its bytes, concatenated. */
    private function storageBytes(): string
    {
        $bytes = '';
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$this->site/storage", \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            $bytes .= $file->getPathname() . "\n" . (string) file_get_contents($file->getPathname());
        }

        return $bytes;
    }

    /** @return array{cookie: string, csrf: string} */
    private function logIn(string $email, string $password, string $from = '127.0.0.1'): array
    {
        $login = $this->finishLogin($this->request('POST', '/panel/api/login', ['Content-Type' => 'application/json'], (string) json_encode(['email' => $email, 'password' => $password]), $from), $email, $from);
        self::assertSame(200, $login['status'], $login['body']);
        if (preg_match('/\Aleporello_session=([^;]*)/', $login['headers']['set-cookie'], $match) !== 1) {
            self::fail('The login sets no session cookie.');
        }

        return ['cookie' => 'leporello_session=' . $match[1], 'csrf' => self::string(self::at(self::decode($login['body']), 'csrf'))];
    }

    /**
     * A request to the panel's API, as Anna unless $as says otherwise.
     *
     * @param array<string, string> $headers
     * @param ?array{cookie: string, csrf: string} $as
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function panel(string $method, string $path, mixed $body = null, array $headers = [], ?array $as = null): array
    {
        $as ??= $this->anna;
        $headers = ['Cookie' => $as['cookie'], ...($method === 'GET' ? [] : ['X-Leporello-Csrf' => $as['csrf'], 'Content-Type' => 'application/json']), ...$headers];

        return $this->request($method, "/panel/api/$path", $headers, $body === null ? '' : (string) json_encode($body, JSON_UNESCAPED_UNICODE));
    }

    private static function string(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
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
}
