<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Seam 2: an admin manages the Site's accounts through the panel's API. A new editor gets a one-time
 * link instead of a password, and disabling an account ends its sessions at once.
 */
final class AccountsTest extends TestCase
{
    use SecondFactorLogin;
    use Editors;
    use FirstAdmin;
    use Webspace {
        setUp as private setUpWebspace;
    }

    private const string EMAIL = 'anna@backstube-moewe.test';
    private const string PASSWORD = 'Sauerteig seit 1987';
    private const string BEN = 'ben@backstube-moewe.test';
    private const string BENS_PASSWORD = 'Roggen und Dinkel 42';
    private const string KURS = 'pg_01JFQ9BR0T0000000000000000';

    private string $accountId;

    /** @var array{cookie: string, csrf: string} */
    private array $anna;

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->accountId = $this->createFirstAdmin(self::EMAIL, self::PASSWORD);
        $this->anna = $this->logIn(self::EMAIL, self::PASSWORD);
    }

    public function testAPersonSaysWhatTheyAreCalledWithTheirFirstPasswordAndChangesItLater(): void
    {
        $created = self::decode($this->api('POST', 'accounts', ['email' => self::BEN])['body']);
        $token = self::string(self::array($created['link'] ?? null)['token'] ?? null);
        $set = fn (string $name): array => $this->request('POST', '/panel/api/password', ['Content-Type' => 'application/json'], (string) json_encode(['token' => $token, 'password' => self::BENS_PASSWORD, 'name' => $name]));

        self::assertSame(400, $set("Ben\nOtto")['status'], 'A name is one line.');
        self::assertSame(400, $set(str_repeat('b', 81))['status']);
        $welcome = $set('  Ben Otto ');

        self::assertSame(200, $welcome['status'], 'A name that was refused did not use up the link: ' . $welcome['body']);
        $account = self::array(self::decode($welcome['body'])['account'] ?? null);
        self::assertSame(['Ben Otto', 'Ben Otto'], [$account['name'], $account['displayName']]);
        self::assertSame([null, 'Ben Otto'], array_column(self::array(self::decode($this->api('GET', 'accounts')['body'])['accounts'] ?? null), 'name'));

        $ben = $this->logIn(self::BEN, self::BENS_PASSWORD, '127.0.0.2');
        $renamed = $this->api('PUT', 'account/name', ['name' => 'Ben Krause'], as: $ben);
        self::assertSame('Ben Krause', self::array(self::decode($renamed['body'])['account'] ?? null)['displayName'] ?? null, $renamed['body']);
        self::assertSame(200, $this->api('GET', 'session', as: $ben)['status'], 'The session goes on.');
        self::assertSame(400, $this->api('PUT', 'account/name', ['name' => 7], as: $ben)['status']);

        self::assertSame(200, $this->api('PUT', 'account/name', ['name' => ''], as: $ben)['status']);
        self::assertSame('ben@backstube-moewe.test', self::array(self::decode($this->api('GET', 'session', as: $ben)['body'])['account'] ?? null)['displayName'] ?? null, 'Without a name, the address: what stands before the @ can be anyone.');
    }

    public function testAnAdminCreatesAnEditorWhoSetsTheirOwnPasswordWithAOneTimeLink(): void
    {
        $created = $this->api('POST', 'accounts', ['email' => ' Ben@BACKSTUBE-moewe.test ']);

        self::assertSame(201, $created['status'], $created['body']);
        self::assertSame('no-store', $created['headers']['cache-control']);
        $body = self::decode($created['body']);
        $account = self::array($body['account'] ?? null);
        $id = self::string($account['id'] ?? null);
        self::assertMatchesRegularExpression('/\Aus_[0-9A-Z]{26}\z/', $id);
        self::assertSame(['id' => $id, 'email' => self::BEN, 'role' => 'editor', 'name' => null, 'displayName' => 'ben@backstube-moewe.test', 'status' => 'invited', 'enrolling' => false, 'wasIn' => false], array_diff_key($account, ['createdAt' => true, 'linkExpiresAt' => true]));
        $link = self::array($body['link'] ?? null);
        $token = self::string($link['token'] ?? null);
        self::assertMatchesRegularExpression('/\A[A-Za-z0-9_-]{43}\z/', $token, '256 random bits');
        $expires = strtotime(self::string($link['expiresAt'] ?? null)) - time();
        self::assertEqualsWithDelta(30 * 86400, $expires, 60, 'An invitation outlasts the holidays.');
        self::assertSame([$link['expiresAt'], $link['expiresAt']], [$account['linkExpiresAt'] ?? null, $this->listed($id)['linkExpiresAt']], 'The answer and the list say until when.');

        $stored = $this->storageBytes();
        self::assertStringNotContainsString($token, $stored, 'Only the hash is stored.');
        self::assertStringContainsString(hash('sha256', $token), $stored);
        self::assertSame(401, $this->logInResponse(self::BEN, '')['status'], 'No password works before Ben sets one.');

        $set = $this->setPassword($token, self::BENS_PASSWORD);

        self::assertSame(200, $set['status'], $set['body']);
        self::assertSame(['id' => $id, 'email' => self::BEN, 'role' => 'editor', 'name' => null, 'displayName' => 'ben@backstube-moewe.test'], self::decode($set['body'])['account']);
        self::assertMatchesRegularExpression('/\Aleporello_session=[A-Za-z0-9_-]{43}; Path=\/panel\/;/', $set['headers']['set-cookie'], 'The link logs Ben in.');
        self::assertSame(200, $this->logInResponse(self::BEN, self::BENS_PASSWORD)['status']);
        self::assertSame(404, $this->setPassword($token, 'Ein anderes Passwort')['status'], 'The link works once.');
        self::assertSame(200, $this->logInResponse(self::BEN, self::BENS_PASSWORD)['status'], 'The used link changed nothing.');
        self::assertSame(['active', null], [$this->listed($id)['status'], $this->listed($id)['linkExpiresAt']]);
    }

    public function testOnlyTheSitesOwnUserMayEnterItsStorage(): void
    {
        self::assertSame(0700, fileperms("$this->site/storage") & 0777, 'Other customers of a shared host must not read its secrets.');

        chmod("$this->site/storage", 0755);
        self::assertSame(200, $this->api('GET', 'accounts')['status']);

        clearstatcache();
        self::assertSame(0700, fileperms("$this->site/storage") & 0777, 'A Site from before, or a Deploy over SFTP, is tightened by the next request.');

        rename("$this->site/storage", "$this->site/moved");
        self::assertSame(0, $this->leporello(['media:uses'])[0]);
        clearstatcache();
        self::assertSame(0700, fileperms("$this->site/storage") & 0777, 'So is one that a command makes first.');
    }

    public function testAnInvitationCarriesTheNameTheAdminGaveUntilItsPersonSaysAnother(): void
    {
        self::assertSame(400, $this->api('POST', 'accounts', ['email' => self::BEN, 'name' => "Ben\nOtto"])['status']);
        self::assertSame(400, $this->api('POST', 'accounts', ['email' => self::BEN, 'name' => 7])['status']);
        $created = self::decode($this->api('POST', 'accounts', ['email' => self::BEN, 'name' => ' Ben Otto '])['body']);
        self::assertSame('Ben Otto', self::array($created['account'] ?? null)['name'] ?? null);
        $token = self::string(self::array($created['link'] ?? null)['token'] ?? null);

        $set = $this->request('POST', '/panel/api/password', ['Content-Type' => 'application/json'], (string) json_encode(['token' => $token, 'password' => self::BENS_PASSWORD, 'name' => 'Ben O.']));

        self::assertSame('Ben O.', self::array(self::decode($set['body'])['account'] ?? null)['name'] ?? null, $set['body']);
    }

    public function testALinkTellsWhoseItIsAndReadingItUsesNothingUp(): void
    {
        $created = self::decode($this->api('POST', 'accounts', ['email' => self::BEN, 'name' => 'Ben Otto'])['body']);
        $id = self::string(self::array($created['account'] ?? null)['id'] ?? null);
        $token = self::string(self::array($created['link'] ?? null)['token'] ?? null);
        $before = $this->storageBytes();

        foreach (['first', 'second'] as $time) {
            $read = $this->readLink($token);
            self::assertSame([200, ['name' => 'Ben Otto', 'email' => self::BEN]], [$read['status'], self::decode($read['body'])], $time);
            self::assertArrayNotHasKey('set-cookie', $read['headers'], 'Reading logs no one in.');
        }
        self::assertSame($before, $this->storageBytes());
        self::assertStringNotContainsString($token, (string) file_get_contents($this->serverLogFile()), 'The token is in no log.');
        self::assertSame(415, $this->request('POST', '/panel/api/password/link', ['Content-Type' => 'text/plain'], (string) json_encode(['token' => $token]))['status']);

        self::assertSame(200, $this->setPassword($token, self::BENS_PASSWORD)['status']);
        $voided = self::string(self::array(self::decode($this->api('POST', "accounts/$id/link")['body'])['link'] ?? null)['token'] ?? null);
        $this->api('POST', "accounts/$id/disable");
        $answers = [];
        foreach (['used' => $token, 'voided' => $voided, 'unknown' => str_repeat('A', 43), 'empty' => '', 'no string' => 7] as $kind => $sent) {
            $answer = $this->readLink($sent);
            $answers[$kind] = [$answer['status'], $answer['body']];
        }
        self::assertSame(array_fill_keys(array_keys($answers), [404, '{"error":"Dieser Link gilt nicht mehr. Bitte frag nach einem neuen."}']), $answers, 'Every link that does not work gets one answer.');
    }

    public function testNoEmailIsEverAFileName(): void
    {
        $this->createEditor($this->anna, self::BEN, self::BENS_PASSWORD);

        $names = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$this->site/storage", \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($files as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            $names[] = $file->getFilename();
        }
        self::assertNotSame([], $names);
        foreach ($names as $name) {
            self::assertStringNotContainsString('@', $name);
            self::assertStringNotContainsStringIgnoringCase('backstube', $name);
        }
    }

    public function testTheAdminListsEveryAccountWithItsStatus(): void
    {
        $ben = $this->createEditor($this->anna, self::BEN, self::BENS_PASSWORD);
        $invited = self::decode($this->api('POST', 'accounts', ['email' => 'carla@backstube-moewe.test'])['body']);
        $carla = self::string(self::array($invited['account'] ?? null)['id'] ?? null);
        $carlas = self::string(self::array($invited['link'] ?? null)['expiresAt'] ?? null);
        $dirk = self::string(self::array(self::decode($this->api('POST', 'accounts', ['email' => 'dirk@backstube-moewe.test'])['body'])['account'] ?? null)['id'] ?? null);
        self::assertSame(200, $this->api('POST', "accounts/$dirk/disable")['status']);

        $listed = $this->api('GET', 'accounts');

        self::assertSame(200, $listed['status'], $listed['body']);
        $accounts = array_map(static fn (mixed $account): array => array_diff_key(self::array($account), ['createdAt' => true]), self::array(self::decode($listed['body'])['accounts'] ?? null));
        self::assertSame([
            ['id' => $this->accountId, 'email' => self::EMAIL, 'role' => 'admin', 'name' => null, 'displayName' => 'anna@backstube-moewe.test', 'status' => 'active', 'linkExpiresAt' => null, 'enrolling' => false, 'wasIn' => true],
            ['id' => $ben, 'email' => self::BEN, 'role' => 'editor', 'name' => null, 'displayName' => 'ben@backstube-moewe.test', 'status' => 'active', 'linkExpiresAt' => null, 'enrolling' => false, 'wasIn' => true],
            ['id' => $carla, 'email' => 'carla@backstube-moewe.test', 'role' => 'editor', 'name' => null, 'displayName' => 'carla@backstube-moewe.test', 'status' => 'invited', 'linkExpiresAt' => $carlas, 'enrolling' => false, 'wasIn' => false],
            ['id' => $dirk, 'email' => 'dirk@backstube-moewe.test', 'role' => 'editor', 'name' => null, 'displayName' => 'dirk@backstube-moewe.test', 'status' => 'disabled', 'linkExpiresAt' => null, 'enrolling' => false, 'wasIn' => false],
        ], $accounts, 'Oldest first.');
        self::assertStringNotContainsString('passwordHash', $listed['body']);
        self::assertStringNotContainsString('$argon2', $listed['body']);
        self::assertStringNotContainsString('hash', strtolower($listed['body']));
    }

    public function testAnAddressThatHasAnAccountOrIsNoAddressIsRefused(): void
    {
        $this->createEditor($this->anna, self::BEN, self::BENS_PASSWORD);

        $twice = $this->api('POST', 'accounts', ['email' => 'BEN@backstube-moewe.test']);
        $admin = $this->api('POST', 'accounts', ['email' => self::EMAIL]);
        $noAddress = $this->api('POST', 'accounts', ['email' => 'ben']);
        $noEmail = $this->api('POST', 'accounts', ['role' => 'editor']);

        self::assertSame(409, $twice['status'], $twice['body']);
        self::assertSame(409, $admin['status'], $admin['body']);
        self::assertSame(400, $noAddress['status'], $noAddress['body']);
        self::assertSame(400, $noEmail['status'], $noEmail['body']);
        self::assertCount(2, self::array(self::decode($this->api('GET', 'accounts')['body'])['accounts'] ?? null), 'Nothing was created.');
    }

    public function testThePasswordFollowsTheLoginRulesAndALinkNeedsJson(): void
    {
        $token = $this->invite(self::BEN);

        $short = $this->setPassword($token, 'zu kurz');
        $long = $this->setPassword($token, str_repeat('x', 73));
        $form = $this->request('POST', '/panel/api/password', ['Content-Type' => 'application/x-www-form-urlencoded'], http_build_query(['token' => $token, 'password' => self::BENS_PASSWORD]));
        $unknown = $this->setPassword(str_repeat('A', 43), self::BENS_PASSWORD);

        self::assertSame(400, $short['status'], $short['body']);
        self::assertSame(400, $long['status'], $long['body']);
        self::assertSame(415, $form['status'], 'A form from another site cannot use the link.');
        self::assertSame(404, $unknown['status'], $unknown['body']);
        self::assertArrayNotHasKey('set-cookie', $short['headers']);
        self::assertSame(200, $this->setPassword($token, self::BENS_PASSWORD)['status'], 'Refused attempts left the link usable.');
    }

    public function testAnInvitationOutlastsTheHolidaysAndThenExpires(): void
    {
        $token = $this->invite(self::BEN);

        $this->restartServer(['LEPORELLO_TEST_NOW' => gmdate('Y-m-d\TH:i:s\Z', time() + 29 * 86400)]);
        self::assertSame(200, $this->readLink($token)['status']);
        $this->restartServer(['LEPORELLO_TEST_NOW' => gmdate('Y-m-d\TH:i:s\Z', time() + 30 * 86400 + 60)]);
        $expired = $this->setPassword($token, self::BENS_PASSWORD);

        self::assertSame(404, $expired['status'], $expired['body']);
        self::assertSame(401, $this->logInResponse(self::BEN, self::BENS_PASSWORD)['status']);
    }

    public function testALinkForAnAccountInUseIsShorterThanAnInvitationAndTheListSaysThatItWaits(): void
    {
        $ben = $this->createEditor($this->anna, self::BEN, self::BENS_PASSWORD);

        $made = self::decode($this->api('POST', "accounts/$ben/link")['body']);

        $expires = self::string(self::array($made['link'] ?? null)['expiresAt'] ?? null);
        self::assertEqualsWithDelta(14 * 86400, strtotime($expires) - time(), 60);
        self::assertSame($expires, self::array($made['account'] ?? null)['linkExpiresAt'] ?? null);
        self::assertSame(['active', $expires], [$this->listed($ben)['status'], $this->listed($ben)['linkExpiresAt']]);
    }

    public function testAnAdminEndsALinkAndTheAccountStaysAsItIs(): void
    {
        $ben = $this->createEditor($this->anna, self::BEN, self::BENS_PASSWORD);
        $session = $this->logIn(self::BEN, self::BENS_PASSWORD);
        $token = self::string(self::array(self::decode($this->api('POST', "accounts/$ben/link")['body'])['link'] ?? null)['token'] ?? null);

        $ended = $this->api('DELETE', "accounts/$ben/link");

        self::assertSame(200, $ended['status'], $ended['body']);
        self::assertNull($this->listed($ben)['linkExpiresAt']);
        self::assertSame(404, $this->setPassword($token, 'Ein anderes Passwort')['status']);
        self::assertSame(200, $this->api('GET', 'session', as: $session)['status']);
        self::assertSame(200, $this->logInResponse(self::BEN, self::BENS_PASSWORD)['status']);
        self::assertSame(200, $this->api('DELETE', "accounts/$ben/link")['status'], 'Ending it twice changes nothing.');
    }

    public function testANewLinkReplacesTheOldOne(): void
    {
        $first = $this->invite(self::BEN);
        $id = $this->idOf(self::BEN);

        $renewed = $this->api('POST', "accounts/$id/link");

        self::assertSame(200, $renewed['status'], $renewed['body']);
        $second = self::string(self::array(self::decode($renewed['body'])['link'] ?? null)['token'] ?? null);
        self::assertNotSame($first, $second);
        self::assertSame(404, $this->setPassword($first, self::BENS_PASSWORD)['status']);
        self::assertSame(200, $this->setPassword($second, self::BENS_PASSWORD)['status']);
    }

    public function testSettingAPasswordWithALinkEndsTheAccountsOtherSessions(): void
    {
        $ben = $this->createEditor($this->anna, self::BEN, self::BENS_PASSWORD);
        $old = $this->logIn(self::BEN, self::BENS_PASSWORD);
        $token = self::string(self::array(self::decode($this->api('POST', "accounts/$ben/link")['body'])['link'] ?? null)['token'] ?? null);

        self::assertSame(200, $this->api('GET', 'session', as: $old)['status'], 'A new link alone ends nothing.');
        self::assertSame(200, $this->setPassword($token, 'Ein neues Passwort für Ben')['status']);

        self::assertSame(401, $this->api('GET', 'session', as: $old)['status']);
        self::assertSame(401, $this->logInResponse(self::BEN, self::BENS_PASSWORD)['status']);
        self::assertSame(200, $this->logInResponse(self::BEN, 'Ein neues Passwort für Ben')['status']);
    }

    public function testDisablingAnAccountEndsItsOpenSessionsAtOnce(): void
    {
        $ben = $this->createEditor($this->anna, self::BEN, self::BENS_PASSWORD);
        $laptop = $this->logIn(self::BEN, self::BENS_PASSWORD);
        $phone = $this->logIn(self::BEN, self::BENS_PASSWORD, from: '127.0.0.2');
        self::assertSame(200, $this->api('PUT', 'pages/' . self::KURS . '/change-set', ['rev' => 0, 'changes' => [['field' => 'raum', 'before' => 'Backstube', 'after' => 'Keller']]], as: $laptop)['status']);

        $disabled = $this->api('POST', "accounts/$ben/disable");

        self::assertSame(200, $disabled['status'], $disabled['body']);
        self::assertSame('disabled', self::array(self::decode($disabled['body'])['account'] ?? null)['status'] ?? null);
        foreach (['laptop' => $laptop, 'phone' => $phone] as $device => $session) {
            self::assertSame(401, $this->api('GET', 'session', as: $session)['status'], $device);
            self::assertSame(401, $this->api('GET', 'pages', as: $session)['status'], $device);
            self::assertSame(401, $this->api('PUT', 'pages/' . self::KURS . '/change-set', ['rev' => 1, 'changes' => []], as: $session)['status'], $device);
        }
        self::assertSame(401, $this->logInResponse(self::BEN, self::BENS_PASSWORD)['status'], 'The uniform failure, so the answer tells no one the account exists.');
        self::assertSame(self::decode($this->logInResponse(self::BEN, 'falsch und lang genug')['body']), self::decode($this->logInResponse(self::BEN, self::BENS_PASSWORD)['body']));
        self::assertSame(200, $this->api('GET', 'session')['status'], "Anna's own session goes on.");
    }

    public function testADisabledAccountsAssistantTokensStopWorking(): void
    {
        $ben = $this->createEditor($this->anna, self::BEN, self::BENS_PASSWORD);
        $created = $this->api('POST', "accounts/$ben/tokens", ['name' => 'Bens Claude']);
        $secret = self::string(self::decode($created['body'])['secret'] ?? null);
        self::assertSame(200, $this->mcp($secret)['status']);

        $this->api('POST', "accounts/$ben/disable");

        self::assertSame(401, $this->mcp($secret)['status']);
        $this->api('POST', "accounts/$ben/enable");
        self::assertSame(200, $this->mcp($secret)['status'], 'Enabling the account brings its tokens back, which were never revoked.');
    }

    public function testAnAdminEnablesADisabledAccountWhichKeepsItsPassword(): void
    {
        $ben = $this->createEditor($this->anna, self::BEN, self::BENS_PASSWORD);
        $before = $this->logIn(self::BEN, self::BENS_PASSWORD);
        $this->api('POST', "accounts/$ben/disable");

        $enabled = $this->api('POST', "accounts/$ben/enable");

        self::assertSame(200, $enabled['status'], $enabled['body']);
        self::assertSame('active', self::array(self::decode($enabled['body'])['account'] ?? null)['status'] ?? null);
        self::assertSame(401, $this->api('GET', 'session', as: $before)['status'], 'Disabling ended the session for good.');
        self::assertSame(200, $this->logInResponse(self::BEN, self::BENS_PASSWORD)['status']);
    }

    public function testDisablingVoidsAnOpenLinkAndADisabledAccountGetsNoNewOne(): void
    {
        $token = $this->invite(self::BEN);
        $id = $this->idOf(self::BEN);

        $this->api('POST', "accounts/$id/disable");

        self::assertSame(404, $this->setPassword($token, self::BENS_PASSWORD)['status']);
        self::assertSame(409, $this->api('POST', "accounts/$id/link")['status']);
        self::assertSame(200, $this->api('POST', "accounts/$id/enable")['status']);
        self::assertSame('invited', $this->listed($id)['status'], 'Ben never set a password.');
        self::assertSame(404, $this->setPassword($token, self::BENS_PASSWORD)['status'], 'Enabling brings no old link back.');
    }

    public function testAnAdminCannotDisableTheirOwnAccount(): void
    {
        $refused = $this->api('POST', "accounts/$this->accountId/disable");

        self::assertSame(409, $refused['status'], $refused['body']);
        self::assertSame(200, $this->api('GET', 'session')['status']);
    }

    public function testAnUnknownAccountIs404(): void
    {
        foreach (['disable', 'enable', 'link'] as $action) {
            self::assertSame(404, $this->api('POST', "accounts/us_01JFQ9N0B0DY00000000000000/$action")['status'], $action);
        }
        self::assertSame(404, $this->api('DELETE', 'accounts/us_01JFQ9N0B0DY00000000000000/link')['status']);
    }

    public function testAccountWritesNeedTheCsrfToken(): void
    {
        $ben = $this->createEditor($this->anna, self::BEN, self::BENS_PASSWORD);

        self::assertSame(403, $this->api('POST', 'accounts', ['email' => 'carla@backstube-moewe.test'], headers: ['X-Leporello-Csrf' => ''])['status']);
        self::assertSame(403, $this->api('POST', "accounts/$ben/disable", headers: ['X-Leporello-Csrf' => 'falsch'])['status']);
        self::assertSame(403, $this->api('DELETE', "accounts/$ben/link", headers: ['X-Leporello-Csrf' => 'falsch'])['status']);
        self::assertSame('active', $this->listed($ben)['status']);
    }

    /** @return iterable<string, array{string, string}> every route only an admin may call, with `{other}` for another account */
    public static function adminRoutes(): iterable
    {
        yield 'read the doctor report' => ['GET', 'doctor'];
        yield 'run the doctor check' => ['POST', 'doctor'];
        yield 'list accounts' => ['GET', 'accounts'];
        yield 'create an account' => ['POST', 'accounts'];
        yield 'disable an account' => ['POST', 'accounts/{other}/disable'];
        yield 'enable an account' => ['POST', 'accounts/{other}/enable'];
        yield 'new link' => ['POST', 'accounts/{other}/link'];
        yield 'end a link' => ['DELETE', 'accounts/{other}/link'];
        yield 'recover an account' => ['POST', 'accounts/{other}/recover'];
        yield "list another account's tokens" => ['GET', 'accounts/{other}/tokens'];
        yield 'create a token for another account' => ['POST', 'accounts/{other}/tokens'];
        yield "revoke another account's token" => ['DELETE', 'accounts/{other}/tokens/{token}'];
    }

    #[DataProvider('adminRoutes')]
    public function testAnEditorCallingAnAdminRouteGets403(string $method, string $route): void
    {
        $this->createEditor($this->anna, self::BEN, self::BENS_PASSWORD);
        $ben = $this->logIn(self::BEN, self::BENS_PASSWORD);
        $token = self::string(self::array(self::decode($this->api('POST', "accounts/$this->accountId/tokens", ['name' => 'Annas Claude'])['body'])['token'] ?? null)['id'] ?? null);
        $before = $this->storageBytes();

        $response = $this->api($method, strtr($route, ['{other}' => $this->accountId, '{token}' => $token]), $method === 'GET' || $method === 'DELETE' ? null : ['email' => 'carla@backstube-moewe.test', 'name' => 'Fremd'], as: $ben);

        self::assertSame(403, $response['status'], $response['body']);
        self::assertStringNotContainsString(self::EMAIL, $response['body']);
        self::assertSame($before, $this->storageBytes(), 'The refusal wrote nothing.');
        self::assertSame(200, $this->logInResponse(self::EMAIL, self::PASSWORD)['status']);
    }

    public function testAnEditorStillManagesTheirOwnTokens(): void
    {
        $ben = $this->createEditor($this->anna, self::BEN, self::BENS_PASSWORD);
        $session = $this->logIn(self::BEN, self::BENS_PASSWORD);

        $created = $this->api('POST', "accounts/$ben/tokens", ['name' => 'Bens Claude'], as: $session);
        $listed = $this->api('GET', "accounts/$ben/tokens", as: $session);

        self::assertSame(201, $created['status'], $created['body']);
        self::assertSame(200, $listed['status'], $listed['body']);
    }

    /** @return string the link's token */
    private function invite(string $email): string
    {
        $created = $this->api('POST', 'accounts', ['email' => $email]);
        self::assertSame(201, $created['status'], $created['body']);

        return self::string(self::array(self::decode($created['body'])['link'] ?? null)['token'] ?? null);
    }

    private function idOf(string $email): string
    {
        foreach (self::array(self::decode($this->api('GET', 'accounts')['body'])['accounts'] ?? null) as $account) {
            $account = self::array($account);
            if ($account['email'] === $email) {
                return self::string($account['id']);
            }
        }
        self::fail("No account for $email.");
    }

    /** @return array<mixed> the account as the admin's list shows it */
    private function listed(string $id): array
    {
        foreach (self::array(self::decode($this->api('GET', 'accounts')['body'])['accounts'] ?? null) as $account) {
            $account = self::array($account);
            if ($account['id'] === $id) {
                return $account;
            }
        }
        self::fail("The list has no account $id.");
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function readLink(mixed $token): array
    {
        return $this->request('POST', '/panel/api/password/link', ['Content-Type' => 'application/json'], (string) json_encode(['token' => $token]));
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function setPassword(string $token, string $password): array
    {
        return $this->request('POST', '/panel/api/password', ['Content-Type' => 'application/json'], (string) json_encode(['token' => $token, 'password' => $password]));
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function logInResponse(string $email, string $password, string $from = '127.0.0.1'): array
    {
        return $this->request('POST', '/panel/api/login', ['Content-Type' => 'application/json'], (string) json_encode(['email' => $email, 'password' => $password]), $from);
    }

    /** @return array{cookie: string, csrf: string} */
    private function logIn(string $email, string $password, string $from = '127.0.0.1'): array
    {
        $login = $this->finishLogin($this->logInResponse($email, $password, $from), $email, $from);
        self::assertSame(200, $login['status'], $login['body']);
        if (preg_match('/\Aleporello_session=([^;]*)/', $login['headers']['set-cookie'], $match) !== 1) {
            self::fail('The login sets no session cookie.');
        }

        return ['cookie' => 'leporello_session=' . $match[1], 'csrf' => self::string(self::decode($login['body'])['csrf'] ?? null)];
    }

    /**
     * A request to the panel's API, as Anna unless $as says otherwise.
     *
     * @param array<string, string> $headers
     * @param ?array{cookie: string, csrf: string} $as
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function api(string $method, string $path, mixed $body = null, array $headers = [], ?array $as = null): array
    {
        $as ??= $this->anna;
        $headers = ['Cookie' => $as['cookie'], ...($method === 'GET' ? [] : ['X-Leporello-Csrf' => $as['csrf'], 'Content-Type' => 'application/json']), ...$headers];

        return $this->request($method, "/panel/api/$path", $headers, $body === null ? '' : (string) json_encode($body, JSON_UNESCAPED_UNICODE));
    }

    /** @return array{status: int, headers: array<string, string>, body: string} a tools/list call with $secret */
    private function mcp(string $secret): array
    {
        return $this->request('POST', '/mcp', [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json, text/event-stream',
            'Authorization' => "Bearer $secret",
            'MCP-Protocol-Version' => '2026-07-28',
            'Mcp-Method' => 'tools/list',
        ], (string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => ['_meta' => [
            'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
            'io.modelcontextprotocol/clientCapabilities' => new \stdClass(),
        ]]]));
    }

    /** Every file in storage/ except the throttle counters and the panel's sessions, which a login writes. */
    private function storageBytes(): string
    {
        $bytes = '';
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$this->site/storage", \FilesystemIterator::SKIP_DOTS));
        $paths = [];
        foreach ($files as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            $paths[] = $file->getPathname();
        }
        sort($paths);
        foreach ($paths as $path) {
            if (!str_contains($path, '/throttle/') && !str_contains($path, '/sessions/') && !str_contains($path, '/token-use/')) {
                $bytes .= "$path\n" . file_get_contents($path) . "\n";
            }
        }

        return $bytes;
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
