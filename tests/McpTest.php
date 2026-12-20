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
        self::assertSame(['id', 'name', 'publish', 'createdAt', 'lastUsedAt', 'revokedAt'], array_keys($token));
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
        $editor = $this->plantEditor('ben@backstube-moewe.test', 'Roggen und Dinkel 42');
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
        self::assertSame('Bearer realm="leporello"', $none['headers']['www-authenticate']);
        foreach (['unknown' => $unknown, 'garbage' => $garbage, 'unknown key' => $unknownKey, 'revoked' => $wasRevoked] as $case => $response) {
            self::assertSame(401, $response['status'], $case);
            self::assertSame('Bearer realm="leporello", error="invalid_token"', $response['headers']['www-authenticate'], $case);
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
        self::assertSame(['get_site'], array_column(self::array(self::at($result, 'tools')), 'name'));
        $tool = self::at($result, 'tools', 0);
        self::assertSame(['readOnlyHint' => true, 'openWorldHint' => false], self::at($tool, 'annotations'));
        self::assertSame('object', self::at($tool, 'outputSchema', 'type'));
        self::assertSame('object', self::at($tool, 'inputSchema', 'type'));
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
        self::assertSame(['get_site'], array_column(self::array(self::at(self::decode($list['body']), 'result', 'tools')), 'name'));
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
            ['id' => self::BACKSTUBE, 'path' => 'backstube', 'url' => 'https://backstube-moewe.test/backstube/', 'template' => 'abschnitte', 'status' => 'listed', 'title' => 'Über die Backstube', 'translations' => ['en' => ['current' => 1, 'stale' => 1, 'missing' => 5]]],
            ['id' => self::HOME, 'path' => 'home', 'url' => 'https://backstube-moewe.test/', 'template' => 'seite', 'status' => 'listed', 'title' => 'Backstube Möwe – Brot & Kuchen', 'translations' => ['en' => ['current' => 0, 'stale' => 0, 'missing' => 1]]],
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
    }

    private function importPdf(): void
    {
        [$exitCode, $stdout] = $this->leporello(['media:import', __DIR__ . '/fixtures/media/flyer.pdf']);
        self::assertSame(0, $exitCode, $stdout);
    }

    public function testGetSiteListsOnlyTheCallersOwnOpenProposals(): void
    {
        $sameAccount = $this->createToken($this->accountId);
        $editor = $this->plantEditor('ben@backstube-moewe.test', 'Roggen und Dinkel 42');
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
            file_put_contents(sprintf('%s/content/termine/kurs-%03d/page.json', $this->site, $i), (string) json_encode(['format' => 1, 'id' => $id, 'template' => 'seite', 'status' => 'listed', 'fields' => ['title' => "Kurs $i"]]));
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
        $this->plantEditor('ben@backstube-moewe.test', 'Roggen und Dinkel 42');
        $stored = $this->storageBytes();
        $response = $this->call('tools/call', ['name' => 'get_site', 'arguments' => new \stdClass()]);

        self::assertSame(200, $response['status']);
        foreach (['passwordHash', 'csrf', hash('sha256', $this->token), self::EMAIL, 'ben@backstube-moewe.test'] as $secret) {
            self::assertStringContainsString($secret, $stored, 'storage/ holds it');
            self::assertStringNotContainsString($secret, $response['body']);
        }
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
        $response = $this->panel('POST', "accounts/$account/tokens", ['name' => 'Claude', 'publish' => $publish]);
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

    /**
     * An editor's account file, as user management (#40) will write it.
     *
     * @return string the account's ID
     */
    private function plantEditor(string $email, string $password): string
    {
        $id = 'us_01JFQ9BEN0000000000000000' . (string) random_int(0, 9);
        file_put_contents("$this->site/storage/accounts/$id.json", (string) json_encode([
            'id' => $id,
            'email' => $email,
            'role' => 'editor',
            'passwordHash' => password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]),
            'createdAt' => '2026-12-20T09:00:00Z',
        ]));

        return $id;
    }

    private function plantChangeSet(string $id, string $status, string $author, ?string $note): void
    {
        if (!is_dir("$this->site/content/.changes/pending")) {
            mkdir("$this->site/content/.changes/pending", 0777, true);
        }
        file_put_contents("$this->site/content/.changes/pending/$id.json", (string) json_encode(array_filter([
            'id' => $id,
            'status' => $status,
            ...($status === 'editing' ? ['rev' => 1, 'baseSeq' => 0] : []),
            'format' => 1,
            'author' => $author,
            'createdAt' => '2026-12-20T10:00:00Z',
            'changes' => [['page' => self::HOME, 'field' => 'title', 'before' => 'Backstube Möwe – Brot & Kuchen', 'after' => 'Backstube Möwe']],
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
        $login = $this->request('POST', '/panel/api/login', ['Content-Type' => 'application/json'], (string) json_encode(['email' => $email, 'password' => $password]), $from);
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
