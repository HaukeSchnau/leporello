<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Seam 2: OAuth with Client ID Metadata Documents over HTTP. Claude and ChatGPT find the login
 * through the metadata documents, a person logs in and consents on the authorize page, and the token
 * endpoint issues an ordinary Assistant token with a rotating refresh token. Client documents come
 * from a local stand-in for the allowlisted hosts.
 */
final class OAuthTest extends TestCase
{
    use SecondFactorLogin;
    use Editors;
    use FirstAdmin;
    use ClientMetadataHosts {
        setUp as private setUpWebspace;
    }

    private const string EMAIL = 'anna@backstube-moewe.test';
    private const string PASSWORD = 'Sauerteig seit 1987';
    private const string VERIFIER = 'ein-pkce-verifier-der-lang-genug-ist-0123456789';
    private const string FORM = 'application/x-www-form-urlencoded';

    private string $accountId;

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->accountId = $this->createFirstAdmin(self::EMAIL, self::PASSWORD);
        $this->serveClientMetadata([
            'https://claude.ai/oauth/claude-code-client-metadata' => [
                'client_id' => 'https://claude.ai/oauth/claude-code-client-metadata', 'client_name' => 'Claude Code',
                'redirect_uris' => ['http://localhost/callback', 'http://127.0.0.1/callback'],
                'grant_types' => ['authorization_code', 'refresh_token'], 'response_types' => ['code'], 'token_endpoint_auth_method' => 'none',
            ],
            'https://chatgpt.com/oauth/7f3a9c/client.json' => [
                'client_id' => 'https://chatgpt.com/oauth/7f3a9c/client.json', 'client_name' => 'ChatGPT',
                'redirect_uris' => ['https://chatgpt.com/connector/oauth/7f3a9c'], 'token_endpoint_auth_method' => 'none',
            ],
            'https://claude.ai/oauth/needs-a-secret' => [
                'client_id' => 'https://claude.ai/oauth/needs-a-secret', 'client_name' => 'Claude',
                'redirect_uris' => [self::CLAUDE_CALLBACK], 'token_endpoint_auth_method' => 'private_key_jwt',
            ],
            'https://claude.ai/oauth/someone-elses-id' => [
                'client_id' => 'https://claude.ai/oauth/another-id', 'client_name' => 'Claude', 'redirect_uris' => [self::CLAUDE_CALLBACK],
                'token_endpoint_auth_method' => 'none',
            ],
        ]);
    }

    public function testAnUnauthenticatedMcpCallPointsAtTheMetadataDocuments(): void
    {
        $base = $this->base();

        $challenge = $this->mcp('');
        self::assertSame(401, $challenge['status']);
        self::assertSame(
            "Bearer realm=\"leporello\", resource_metadata=\"$base/.well-known/oauth-protected-resource/mcp\", scope=\"propose\"",
            $challenge['headers']['www-authenticate'],
        );

        $resource = $this->get('/.well-known/oauth-protected-resource/mcp');
        self::assertSame(200, $resource['status'], $resource['body']);
        self::assertSame('application/json', $resource['headers']['content-type']);
        self::assertSame([
            'resource' => "$base/mcp",
            'authorization_servers' => [$base],
            'scopes_supported' => ['propose'],
            'bearer_methods_supported' => ['header'],
            'resource_name' => 'backstube-moewe.test',
        ], self::decode($resource['body']));
        self::assertSame($resource['body'], $this->get('/.well-known/oauth-protected-resource')['body'], 'Clients that look at the root find the same document.');

        $server = $this->get('/.well-known/oauth-authorization-server');
        self::assertSame(200, $server['status'], $server['body']);
        self::assertSame([
            'issuer' => $base,
            'authorization_endpoint' => "$base/panel/oauth/authorize",
            'token_endpoint' => "$base/panel/oauth/token",
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'scopes_supported' => ['propose'],
            'client_id_metadata_document_supported' => true,
            'authorization_response_iss_parameter_supported' => true,
        ], self::decode($server['body']));
    }

    /** @return iterable<string, array{string}> */
    public static function clientsOffTheAllowlist(): iterable
    {
        yield 'another host' => ['https://evil.example/client.json'];
        yield 'a subdomain of an allowed host' => ['https://claude.ai.evil.example/oauth/client.json'];
        yield 'a host that ends like an allowed one' => ['https://notclaude.ai/oauth/client.json'];
        yield 'plain HTTP' => ['http://claude.ai/oauth/mcp-oauth-client-metadata'];
        yield 'a port' => ['https://claude.ai:8443/oauth/mcp-oauth-client-metadata'];
        yield 'userinfo' => ['https://user@claude.ai/oauth/mcp-oauth-client-metadata'];
        yield 'a fragment' => ['https://claude.ai/oauth/mcp-oauth-client-metadata#x'];
        yield 'no path' => ['https://claude.ai'];
        yield 'not a URL' => ['claude'];
        yield 'an IP address' => ['https://127.0.0.1/oauth/client.json'];
    }

    #[DataProvider('clientsOffTheAllowlist')]
    public function testAClientOffTheAllowlistIsRefusedWithoutAnyOutboundFetch(string $clientId): void
    {
        $page = $this->get('/panel/oauth/authorize?' . http_build_query(['client_id' => $clientId] + $this->authorization()));

        self::assertSame(0, $this->outboundConnections(), 'Nothing was fetched.');
        self::assertSame(400, $page['status'], $page['body']);
        self::assertArrayNotHasKey('location', $page['headers'], 'An unknown client gets no redirect.');
        self::assertStringContainsString('Diese Anwendung ist hier nicht zugelassen.', $page['body']);

        // The stand-in does see the fetch for a client on the allowlist.
        self::assertSame(200, $this->get('/panel/oauth/authorize?' . http_build_query($this->authorization()))['status']);
        self::assertSame(1, $this->outboundConnections());
    }

    public function testTheConsentScreenLeadsWithTheClientsHostAndSaysWhatItGrants(): void
    {
        $page = $this->get('/panel/oauth/authorize?' . http_build_query($this->authorization(['scope' => 'propose publish'])));

        self::assertSame(200, $page['status'], $page['body']);
        self::assertSame('no-store', $page['headers']['cache-control']);
        self::assertSame('DENY', $page['headers']['x-frame-options']);
        self::assertStringContainsString('text/html', $page['headers']['content-type']);
        $text = self::text($page['body']);
        self::assertStringContainsString('claude.ai möchte auf backstube-moewe.test zugreifen.', $text);
        self::assertStringContainsString('Es nennt sich „Claude“.', $text);
        self::assertStringContainsString('Es darf Seiten lesen und Änderungen vorschlagen. Jede Änderung gibst du selbst frei.', $text);
        self::assertStringContainsString('Veröffentlichen darf es nicht.', $text, 'Publish is never granted at consent.');
        self::assertStringContainsString('name="email"', $page['body']);
        self::assertStringContainsString('name="password"', $page['body']);
    }

    public function testAClientDocumentIsCachedForFiveMinutes(): void
    {
        $query = '/panel/oauth/authorize?' . http_build_query($this->authorization());
        $first = $this->get($query);
        $second = $this->get($query);
        $this->consent();

        self::assertSame([200, 200], [$first['status'], $second['status']]);

        self::assertSame(1, $this->outboundConnections());
    }

    public function testChatGptConnectsWithItsStableAndItsPerConnectionClientIds(): void
    {
        foreach ([self::CHATGPT => self::CHATGPT_CALLBACK, 'https://chatgpt.com/oauth/7f3a9c/client.json' => 'https://chatgpt.com/connector/oauth/7f3a9c'] as $client => $callback) {
            $tokens = $this->connect(['client_id' => $client, 'redirect_uri' => $callback]);
            self::assertSame(200, $this->mcp($tokens['access_token'])['status'], $client);
        }
        self::assertSame(
            ['chatgpt.com (ChatGPT)', 'chatgpt.com (ChatGPT)'],
            array_map(static fn (array $token): mixed => $token['name'], $this->tokens()),
        );
    }

    public function testALoopbackRedirectMatchesWhateverItsPort(): void
    {
        $tokens = $this->connect(['client_id' => 'https://claude.ai/oauth/claude-code-client-metadata', 'redirect_uri' => 'http://localhost:53682/callback']);

        self::assertSame(200, $this->mcp($tokens['access_token'])['status']);
        $other = $this->get('/panel/oauth/authorize?' . http_build_query($this->authorization([
            'client_id' => 'https://claude.ai/oauth/claude-code-client-metadata', 'redirect_uri' => 'http://localhost:53682/elsewhere',
        ])));
        self::assertSame(400, $other['status'], 'Only the port is free, not the path.');
    }

    public function testTheIssuedTokenIsAnOrdinaryProposeOnlyAssistantToken(): void
    {
        $tokens = $this->connect(['scope' => 'propose publish']);

        self::assertMatchesRegularExpression('/\Alep_[A-Za-z0-9_-]{43}\z/', $tokens['access_token']);
        self::assertSame('Bearer', $tokens['token_type']);
        self::assertSame(3600, $tokens['expires_in']);
        self::assertSame('propose', $tokens['scope'], 'Publish needs an admin to switch it on.');
        self::assertMatchesRegularExpression('/\Alrt_[A-Za-z0-9_-]{43}\z/', $tokens['refresh_token']);

        [$token] = $this->tokens();
        self::assertSame(['claude.ai (Claude)', false, null], [$token['name'], $token['publish'], $token['revokedAt']]);
        $tools = $this->mcp($tokens['access_token'], 'tools/list');
        self::assertSame(200, $tools['status'], $tools['body']);
        self::assertNotContains('publish_proposal', array_column(self::array(self::at(self::decode($tools['body']), 'result', 'tools')), 'name'));
        $site = $this->mcp($tokens['access_token'], 'tools/call', ['name' => 'get_site', 'arguments' => new \stdClass()]);
        self::assertFalse(self::at(self::decode($site['body']), 'result', 'isError'));
    }

    public function testRevokingTheTokenCutsTheClientOff(): void
    {
        $tokens = $this->connect();
        [$token] = $this->tokens();

        $revoked = $this->panel('DELETE', "accounts/$this->accountId/tokens/" . self::string($token['id']));
        self::assertSame(200, $revoked['status'], $revoked['body']);

        self::assertSame(401, $this->mcp($tokens['access_token'])['status']);
        $refresh = $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => self::CLAUDE]);
        self::assertSame(400, $refresh['status']);
        self::assertSame('invalid_grant', self::at(self::decode($refresh['body']), 'error'));
    }

    public function testTheListShowsAConnectionAndWhenItRunsOutUnused(): void
    {
        $this->connect();
        [$fresh] = $this->tokens();

        self::assertSame(['claude.ai (Claude)', 'connection', 'active'], [$fresh['name'], $fresh['kind'], $fresh['state']]);
        self::assertEqualsWithDelta(time() + 30 * 86400, strtotime(self::string($fresh['expiresAt'])), 60, 'Its refresh token lasts 30 days, not the hour of its access token.');

        $this->age(30 * 86400 + 60);
        [$idle] = $this->tokens();
        self::assertSame(['expired', null], [$idle['state'], $idle['revokedAt']], 'After 30 idle days nothing renews the connection.');
    }

    public function testAnHourOldConnectionIsStillActiveUntilAPasswordChangeEndsItsRefresh(): void
    {
        $tokens = $this->connect();
        $this->tokens();
        $this->age(2 * 3600);
        self::assertSame(401, $this->mcp($tokens['access_token'])['status']);
        self::assertSame('active', $this->tokens()[0]['state'], 'The client renews it with its refresh token.');

        $changed = $this->panel('POST', 'password/change', ['Content-Type' => 'application/json'], (string) json_encode(['current' => self::PASSWORD, 'password' => 'Dinkelbrot am Morgen']));
        self::assertSame(200, $changed['status'], $changed['body']);
        $this->anna = ['cookie' => explode(';', $changed['headers']['set-cookie'])[0], 'csrf' => self::string(self::at(self::decode($changed['body']), 'csrf'))];

        self::assertSame('expired', $this->tokens()[0]['state']);
    }

    public function testAConnectionThatMayPublishKeepsThatThroughARefresh(): void
    {
        $tokens = $this->connect();
        [$token] = $this->tokens();
        $allowed = $this->panel('PUT', "accounts/$this->accountId/tokens/" . self::string($token['id']), ['Content-Type' => 'application/json'], (string) json_encode(['publish' => true, 'password' => self::PASSWORD, 'code' => $this->nextCode(self::EMAIL)]));
        self::assertSame(200, $allowed['status'], $allowed['body']);

        $refreshed = self::decode($this->token(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => self::CLAUDE])['body']);

        self::assertSame('propose publish', $refreshed['scope']);
        self::assertSame([true, 'active'], [$this->tokens()[0]['publish'], $this->tokens()[0]['state']]);
    }

    public function testRefreshRotatesAndTheOldRefreshTokenIsRefused(): void
    {
        $first = $this->connect();

        $rotated = $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $first['refresh_token'], 'client_id' => self::CLAUDE]);
        self::assertSame(200, $rotated['status'], $rotated['body']);
        self::assertSame('no-store', $rotated['headers']['cache-control']);
        $second = self::decode($rotated['body']);
        self::assertNotSame($first['refresh_token'], $second['refresh_token']);
        self::assertNotSame($first['access_token'], $second['access_token']);
        self::assertSame(['Bearer', 3600, 'propose'], [$second['token_type'], $second['expires_in'], $second['scope']]);
        self::assertSame(401, $this->mcp($first['access_token'])['status'], 'The old access token is retired.');
        self::assertSame(200, $this->mcp(self::string($second['access_token']))['status']);
        self::assertCount(1, $this->tokens(), 'The connection stays one Assistant token.');

        $reused = $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $first['refresh_token'], 'client_id' => self::CLAUDE]);
        self::assertSame(400, $reused['status']);
        self::assertSame('invalid_grant', self::at(self::decode($reused['body']), 'error'));
        // A reused refresh token means a copy is out there, so the whole connection ends.
        self::assertSame(401, $this->mcp(self::string($second['access_token']))['status']);
        self::assertSame(400, $this->token(['grant_type' => 'refresh_token', 'refresh_token' => self::string($second['refresh_token']), 'client_id' => self::CLAUDE])['status']);
        self::assertIsString($this->tokens()[0]['revokedAt']);
    }

    public function testAPasswordChangeEndsEverythingTheOldPasswordGranted(): void
    {
        $tokens = $this->connect();
        $this->tokens();
        $request = $this->authorization();
        $code = $this->consent();
        [$file] = glob("$this->site/storage/oauth-codes/*.json") ?: [''];
        $consent = (string) file_get_contents($file);

        $changed = $this->panel('POST', 'password/change', ['Content-Type' => 'application/json'], (string) json_encode(['current' => self::PASSWORD, 'password' => 'Dinkelbrot am Morgen']));
        self::assertSame(200, $changed['status'], $changed['body']);

        $refresh = $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => self::CLAUDE]);
        self::assertSame(400, $refresh['status'], 'The connection was granted with the old password.');
        self::assertSame('invalid_grant', self::at(self::decode($refresh['body']), 'error'));
        self::assertSame(401, $this->mcp($tokens['access_token'])['status'], 'Its access token does not last out the hour.');
        $late = $this->token(['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $request['client_id'], 'redirect_uri' => $request['redirect_uri'], 'code_verifier' => self::VERIFIER, 'resource' => $this->base() . '/mcp']);
        self::assertSame([400, 'invalid_grant'], [$late['status'], self::at(self::decode($late['body']), 'error')], 'Nor does a consent on its way become a connection.');

        // One whose code is written only after the change, since both came at once.
        file_put_contents($file, $consent);
        $later = $this->token(['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $request['client_id'], 'redirect_uri' => $request['redirect_uri'], 'code_verifier' => self::VERIFIER, 'resource' => $this->base() . '/mcp']);
        self::assertSame([400, 'invalid_grant'], [$later['status'], self::at(self::decode($later['body']), 'error')]);
    }

    public function testADisabledAccountsConnectionRefreshesOnlyOnceItIsEnabledAgain(): void
    {
        $this->tokens();
        $ben = $this->createEditor($this->anna, 'ben@backstube-moewe.test', 'Roggen und Dinkel 42');
        $tokens = $this->connect(email: 'ben@backstube-moewe.test', password: 'Roggen und Dinkel 42');
        $refresh = ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => self::CLAUDE];

        self::assertSame(200, $this->panel('POST', "accounts/$ben/disable")['status']);
        $refused = $this->token($refresh);
        self::assertSame(400, $refused['status'], $refused['body']);
        self::assertSame('invalid_grant', self::at(self::decode($refused['body']), 'error'));

        self::assertSame(200, $this->panel('POST', "accounts/$ben/enable")['status']);
        self::assertSame(200, $this->token($refresh)['status'], 'Disabling blocks the connection; it does not spend the refresh token.');
    }

    public function testAConnectionOfSomeoneWhoMayLessNowMayLessToo(): void
    {
        $schema = $this->release() . '/site/schema.php';
        file_put_contents($schema, str_replace("Template::make('termin', 'Termin')", "Template::make('termin', 'Termin')->area('Termine', new: 'Neuer Termin')->newestFirst('start')", (string) file_get_contents($schema)));
        $this->tokens();
        $ben = $this->createEditor($this->anna, 'ben@backstube-moewe.test', 'Roggen und Dinkel 42');
        $tokens = $this->connect(email: 'ben@backstube-moewe.test', password: 'Roggen und Dinkel 42');
        $changed = $this->panel('PUT', "accounts/$ben/role", ['Content-Type' => 'application/json'], '{"role": "areas"}');
        self::assertSame(200, $changed['status'], $changed['body']);

        $renewed = $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => self::CLAUDE]);

        self::assertSame(200, $renewed['status'], $renewed['body']);
        $token = self::string(self::at(self::decode($renewed['body']), 'access_token'));
        $change = fn (string $page): string => $this->mcp($token, 'tools/call', ['name' => 'propose_change', 'arguments' => ['note' => 'Test', 'changes' => [['op' => 'set', 'page' => $page, 'version' => 'x', 'field' => 'title', 'value' => 'x']]]])['body'];
        self::assertStringContainsString('Nothing was changed', $change('kontakt'));
        self::assertStringContainsString('call get_page again', $change('termine/brotbackkurs'), 'An entry is still theirs.');
    }

    public function testAUsedRefreshTokenEndsTheConnectionEvenWhileItsAccountIsDisabled(): void
    {
        $this->tokens();
        $ben = $this->createEditor($this->anna, 'ben@backstube-moewe.test', 'Roggen und Dinkel 42');
        $tokens = $this->connect(email: 'ben@backstube-moewe.test', password: 'Roggen und Dinkel 42');
        $used = ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => self::CLAUDE];
        $renewed = self::decode($this->token($used)['body']);

        self::assertSame(200, $this->panel('POST', "accounts/$ben/disable")['status']);
        self::assertSame(400, $this->token($used)['status']);
        self::assertSame(200, $this->panel('POST', "accounts/$ben/enable")['status']);

        self::assertSame(401, $this->mcp(self::string($renewed['access_token']))['status'], 'Someone holds a stolen refresh token, so the connection stays ended.');
    }

    public function testARefreshNamesItsClient(): void
    {
        $tokens = $this->connect();

        foreach ([[], ['client_id' => self::CHATGPT]] as $client) {
            $refused = $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], ...$client]);
            self::assertSame(400, $refused['status'], $refused['body']);
            self::assertSame('invalid_grant', self::at(self::decode($refused['body']), 'error'));
        }
        self::assertSame(200, $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => self::CLAUDE])['status']);
    }

    public function testAGuessableCodeVerifierIsRefused(): void
    {
        $code = $this->consent(['code_challenge' => rtrim(strtr(base64_encode(hash('sha256', '', true)), '+/', '-_'), '=')]);

        self::assertSame(400, $this->exchange($code, ['code_verifier' => ''])['status'], 'RFC 7636 asks for 43 to 128 characters.');
    }

    public function testAWrongPasswordOrADenialIssuesNoCode(): void
    {
        $wrong = $this->request('POST', '/panel/oauth/authorize', ['Content-Type' => self::FORM], http_build_query($this->authorization() + ['email' => self::EMAIL, 'password' => 'falsch', 'decision' => 'allow']));
        self::assertSame(401, $wrong['status']);
        self::assertArrayNotHasKey('location', $wrong['headers']);
        self::assertStringContainsString('E-Mail-Adresse oder Passwort stimmt nicht.', $wrong['body']);
        self::assertStringNotContainsString('falsch', $wrong['body']);

        $denied = $this->request('POST', '/panel/oauth/authorize', ['Content-Type' => self::FORM], http_build_query($this->authorization() + ['decision' => 'deny']));
        self::assertSame(302, $denied['status']);
        self::assertSame(['error' => 'access_denied', 'state' => 'zustand-42', 'iss' => $this->base()], self::query($denied['headers']['location'], self::CLAUDE_CALLBACK));
    }

    public function testAnAdminConsentsOnlyWithTheSecondFactor(): void
    {
        $unenrolled = $this->allow($this->authorization() + ['email' => self::EMAIL, 'password' => self::PASSWORD]);
        self::assertSame(403, $unenrolled['status'], $unenrolled['body']);
        self::assertArrayNotHasKey('location', $unenrolled['headers']);
        self::assertStringContainsString('Melde dich dafür bitte zuerst auf eurer Website unter /panel an und richte den zweiten Nachweis ein.', $unenrolled['body']);

        $this->logInAnna();
        $password = $this->allow($this->authorization() + ['email' => self::EMAIL, 'password' => self::PASSWORD]);
        self::assertSame(200, $password['status'], $password['body']);
        self::assertArrayNotHasKey('location', $password['headers'], 'The password alone sends no code back.');
        self::assertStringContainsString('Code aus der App auf deinem Handy', $password['body']);
        self::assertStringNotContainsString(self::PASSWORD, $password['body'], 'The second step carries the login, never the password.');
        $login = self::loginOf($password['body']);
        $panel = $this->request('GET', '/panel/api/pages', ['Cookie' => "leporello_session=$login"]);
        self::assertSame(403, $panel['status'], 'The half-done login opens nothing in the panel either.');

        foreach (['' => 'no code', self::totp($this->totpSecrets[self::EMAIL], intdiv(time(), 30) + 5) => 'a wrong code'] as $code => $what) {
            $refused = $this->allow($this->authorization() + ['login' => $login, 'code' => (string) $code]);
            self::assertSame(401, $refused['status'], "$what: {$refused['body']}");
            self::assertArrayNotHasKey('location', $refused['headers'], $what);
            self::assertStringContainsString('Der Code stimmt nicht.', $refused['body'], $what);
        }
        $forged = $this->allow($this->authorization() + ['login' => str_repeat('A', 43), 'code' => self::totp($this->totpSecrets[self::EMAIL], intdiv(time(), 30))]);
        self::assertSame(401, $forged['status'], 'A login no first step started is no login.');

        $allowed = $this->allow($this->authorization() + ['login' => $login, 'code' => $this->nextCode(self::EMAIL)]);
        self::assertSame(302, $allowed['status'], $allowed['body']);
        self::assertArrayHasKey('code', self::query($allowed['headers']['location'], self::CLAUDE_CALLBACK));
        $again = $this->allow($this->authorization() + ['login' => $login, 'code' => self::totp($this->totpSecrets[self::EMAIL], intdiv(time(), 30) + 1)]);
        self::assertSame(401, $again['status'], 'The second step works once.');
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function badAuthorizations(): iterable
    {
        yield 'no PKCE' => [['code_challenge' => ''], 'invalid_request'];
        yield 'plain PKCE' => [['code_challenge_method' => 'plain'], 'invalid_request'];
        yield 'another response type' => [['response_type' => 'token'], 'unsupported_response_type'];
        yield 'another resource' => [['resource' => 'https://evil.example/mcp'], 'invalid_target'];
    }

    /** @param array<string, string> $change */
    #[DataProvider('badAuthorizations')]
    public function testABadAuthorizationRequestGoesBackWithAnError(array $change, string $error): void
    {
        $page = $this->get('/panel/oauth/authorize?' . http_build_query($this->authorization($change)));

        self::assertSame(302, $page['status'], $page['body']);
        $back = self::query($page['headers']['location'], self::CLAUDE_CALLBACK);
        self::assertSame([$error, 'zustand-42', $this->base()], [$back['error'], $back['state'], $back['iss']]);
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function badClients(): iterable
    {
        yield 'a redirect URI the document does not list' => [['redirect_uri' => 'https://evil.example/callback'], 'Diese Rückkehradresse gehört nicht zu dieser Anwendung.'];
        yield 'a client without public-client auth' => [['client_id' => 'https://claude.ai/oauth/needs-a-secret'], 'Die Angaben dieser Anwendung ließen sich nicht laden.'];
        yield 'a document for another client ID' => [['client_id' => 'https://claude.ai/oauth/someone-elses-id'], 'Die Angaben dieser Anwendung ließen sich nicht laden.'];
        yield 'a document that is not there' => [['client_id' => 'https://claude.ai/oauth/missing'], 'Die Angaben dieser Anwendung ließen sich nicht laden.'];
    }

    /** @param array<string, string> $change */
    #[DataProvider('badClients')]
    public function testAnUntrustedClientOrRedirectGetsAnErrorPageAndNoRedirect(array $change, string $message): void
    {
        $page = $this->get('/panel/oauth/authorize?' . http_build_query($this->authorization($change)));

        self::assertSame(400, $page['status'], $page['body']);
        self::assertArrayNotHasKey('location', $page['headers']);
        self::assertStringContainsString($message, $page['body']);
    }

    public function testACodeWorksOnceAndOnlyWithItsVerifierClientAndRedirect(): void
    {
        // An editor consents with the password alone, so five consents need no five TOTP codes.
        $this->tokens();
        $this->createEditor($this->anna, 'ben@backstube-moewe.test', 'Roggen und Dinkel 42');
        $consent = fn (): string => $this->consent(email: 'ben@backstube-moewe.test', password: 'Roggen und Dinkel 42');
        foreach ([['code_verifier' => 'ein-anderer-verifier-der-auch-lang-genug-ist-012'], ['client_id' => self::CHATGPT], ['redirect_uri' => self::CHATGPT_CALLBACK], ['code' => 'erfunden']] as $change) {
            $refused = $this->exchange($consent(), $change);
            self::assertSame(400, $refused['status'], (string) json_encode($change));
            self::assertSame('invalid_grant', self::at(self::decode($refused['body']), 'error'));
        }

        $code = $consent();
        $once = $this->exchange($code);
        $again = $this->exchange($code);
        self::assertSame([200, 400], [$once['status'], $again['status']]);
        self::assertSame('invalid_grant', self::at(self::decode($again['body']), 'error'));
    }

    public function testTheTokenEndpointRefusesWhatItDoesNotSupport(): void
    {
        $get = $this->get('/panel/oauth/token');
        self::assertSame(405, $get['status']);
        self::assertSame('POST', $get['headers']['allow']);

        $grant = $this->token(['grant_type' => 'client_credentials']);
        self::assertSame(400, $grant['status']);
        self::assertSame('unsupported_grant_type', self::at(self::decode($grant['body']), 'error'));
        self::assertSame('no-store', $grant['headers']['cache-control']);
    }

    public function testNoSecretReachesTheLogOrAnErrorBody(): void
    {
        $code = $this->consent();
        $tokens = self::decode($this->token(['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => self::CLAUDE, 'redirect_uri' => self::CLAUDE_CALLBACK, 'code_verifier' => self::VERIFIER])['body']);
        $refused = $this->token(['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => self::CLAUDE, 'redirect_uri' => self::CLAUDE_CALLBACK, 'code_verifier' => self::VERIFIER]);
        $refreshToken = self::string($tokens['refresh_token']);
        $refreshed = self::decode($this->token(['grant_type' => 'refresh_token', 'refresh_token' => $refreshToken, 'client_id' => self::CLAUDE])['body']);
        $reused = $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $refreshToken, 'client_id' => self::CLAUDE]);

        $secrets = [self::PASSWORD, $code, self::VERIFIER, self::string($tokens['access_token']), $refreshToken, self::string($refreshed['access_token']), self::string($refreshed['refresh_token'])];
        foreach ($secrets as $secret) {
            self::assertStringNotContainsString($secret, $this->serverLog());
            self::assertStringNotContainsString($secret, $refused['body'] . $reused['body']);
        }
        $stored = '';
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$this->site/storage", \FilesystemIterator::SKIP_DOTS)) as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            $stored .= file_get_contents($file->getPathname());
        }
        foreach ($secrets as $secret) {
            self::assertStringNotContainsString($secret, $stored, 'Only hashes are stored.');
        }
    }

    /** Moves the expiry of every access and refresh token $seconds back, as if that long had passed. */
    private function age(int $seconds): void
    {
        foreach (['tokens', 'oauth-refresh'] as $folder) {
            $files = glob("$this->site/storage/$folder/*.json") ?: [];
            self::assertNotSame([], $files);
            foreach ($files as $file) {
                $record = self::decode((string) file_get_contents($file));
                $expiresAt = $record['expiresAt'];
                $record['expiresAt'] = is_int($expiresAt) ? $expiresAt - $seconds : gmdate('Y-m-d\TH:i:s\Z', (int) strtotime(self::string($expiresAt)) - $seconds);
                file_put_contents($file, (string) json_encode($record));
            }
        }
    }

    /**
     * Logs in on the consent screen, allows, and exchanges the code.
     *
     * @param array<string, string> $change to the authorization request
     * @return array{access_token: string, refresh_token: string, token_type: string, expires_in: int, scope: string}
     */
    private function connect(array $change = [], string $email = self::EMAIL, string $password = self::PASSWORD): array
    {
        $request = $this->authorization($change);
        $response = $this->token([
            'grant_type' => 'authorization_code', 'code' => $this->consent($change, $email, $password), 'client_id' => $request['client_id'],
            'redirect_uri' => $request['redirect_uri'], 'code_verifier' => self::VERIFIER, 'resource' => $this->base() . '/mcp',
        ]);
        self::assertSame(200, $response['status'], $response['body']);
        self::assertSame('no-store', $response['headers']['cache-control']);
        $tokens = self::decode($response['body']);
        self::assertSame(['access_token', 'token_type', 'expires_in', 'refresh_token', 'scope'], array_keys($tokens));

        /** @var array{access_token: string, refresh_token: string, token_type: string, expires_in: int, scope: string} */
        return $tokens;
    }

    /**
     * @param array<string, string> $change to the authorization request
     * @return string the code the authorize page sent back
     */
    private function consent(array $change = [], string $email = self::EMAIL, string $password = self::PASSWORD): string
    {
        $request = $this->authorization($change);
        $allowed = $this->allow($request + ['email' => $email, 'password' => $password]);
        if ($allowed['status'] === 403 && $email === self::EMAIL && !isset($this->totpSecrets[$email])) {
            // An admin enrolls a second factor in the panel before consenting to anything.
            $this->logInAnna();
            $allowed = $this->allow($request + ['email' => $email, 'password' => $password]);
        }
        if ($allowed['status'] === 200) {
            $allowed = $this->allow($request + ['login' => self::loginOf($allowed['body']), 'code' => $this->nextCode($email)]);
        }
        self::assertSame(302, $allowed['status'], $allowed['body']);
        $back = self::query($allowed['headers']['location'], $request['redirect_uri']);
        self::assertSame(['zustand-42', $this->base()], [$back['state'], $back['iss']]);

        return self::string($back['code']);
    }

    /**
     * The consent form sent with "Erlauben".
     *
     * @param array<string, string> $fields
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function allow(array $fields): array
    {
        return $this->request('POST', '/panel/oauth/authorize', ['Content-Type' => self::FORM], http_build_query($fields + ['decision' => 'allow']));
    }

    /** The login the consent's second step carries in place of the password. */
    private static function loginOf(string $page): string
    {
        if (preg_match('/name="login" value="([A-Za-z0-9_-]{43})"/', $page, $match) !== 1) {
            self::fail("The page carries no login:\n$page");
        }

        return $match[1];
    }

    /**
     * Claude's authorization request, as the MCP client sends it.
     *
     * @param array<string, string> $change
     * @return array<string, string>
     */
    private function authorization(array $change = []): array
    {
        return $change + [
            'response_type' => 'code',
            'client_id' => self::CLAUDE,
            'redirect_uri' => self::CLAUDE_CALLBACK,
            'state' => 'zustand-42',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', self::VERIFIER, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'scope' => 'propose',
            'resource' => $this->base() . '/mcp',
        ];
    }

    /**
     * Exchanges $code as Claude would, with $change to the request.
     *
     * @param array<string, string> $change
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function exchange(string $code, array $change = []): array
    {
        return $this->token($change + [
            'grant_type' => 'authorization_code', 'code' => $code, 'client_id' => self::CLAUDE, 'redirect_uri' => self::CLAUDE_CALLBACK, 'code_verifier' => self::VERIFIER,
        ]);
    }

    /**
     * @param array<string, string> $form
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function token(array $form): array
    {
        return $this->request('POST', '/panel/oauth/token', ['Content-Type' => self::FORM], http_build_query($form));
    }

    /**
     * @param array<string, mixed> $params
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function mcp(string $token, string $method = 'tools/list', array $params = []): array
    {
        return $this->request('POST', '/mcp', ['Content-Type' => 'application/json', ...($token === '' ? [] : ['Authorization' => "Bearer $token"])], (string) json_encode([
            'jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params,
        ]));
    }

    /** @return list<array<mixed>> Anna's Assistant tokens as the panel lists them */
    private function tokens(): array
    {
        // One login per test: each one spends a TOTP code, and only three fit in one 30-second step.
        if (!isset($this->anna)) {
            $this->logInAnna();
        }
        $response = $this->panel('GET', "accounts/$this->accountId/tokens");
        self::assertSame(200, $response['status'], $response['body']);
        $tokens = [];
        foreach (self::array(self::at(self::decode($response['body']), 'tokens')) as $token) {
            self::assertIsArray($token);
            $tokens[] = $token;
        }

        return $tokens;
    }

    /** @var array{cookie: string, csrf: string} */
    private array $anna;

    private function logInAnna(): void
    {
        $login = $this->finishLogin($this->request('POST', '/panel/api/login', ['Content-Type' => 'application/json'], (string) json_encode(['email' => self::EMAIL, 'password' => self::PASSWORD])), self::EMAIL);
        $this->anna = ['cookie' => explode(';', $login['headers']['set-cookie'])[0], 'csrf' => self::string(self::at(self::decode($login['body']), 'csrf'))];
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function panel(string $method, string $path, array $headers = [], string $body = ''): array
    {
        $headers = ['Cookie' => $this->anna['cookie'], ...($method === 'GET' ? [] : ['X-Leporello-Csrf' => $this->anna['csrf']]), ...$headers];

        return $this->request($method, "/panel/api/$path", $headers, $body);
    }

    /** Where the test server answers, as the Site names itself in its metadata. */
    private function base(): string
    {
        return 'http://' . self::HOST . ':' . substr($this->address, strrpos($this->address, ':') + 1);
    }

    /** @return array<string, string> the query of $location, which must lead to $redirect */
    private static function query(string $location, string $redirect): array
    {
        self::assertStringStartsWith("$redirect?", $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $strings = [];
        foreach ($query as $key => $value) {
            $strings[(string) $key] = self::string($value);
        }

        return $strings;
    }

    /** The page's text, with tags removed and white space collapsed. */
    private static function text(string $html): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    }

    private static function string(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }

    /** @return array<mixed> */
    private static function array(mixed $value): array
    {
        self::assertIsArray($value);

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
}
