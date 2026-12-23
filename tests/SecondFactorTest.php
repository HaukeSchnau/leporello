<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/** Seam 2: the second factor. Admins need one, TOTP codes, and the one gate every login passes. */
final class SecondFactorTest extends TestCase
{
    use FirstAdmin;
    use SecondFactorLogin;
    use Webspace {
        setUp as private setUpWebspace;
    }

    private const string EMAIL = 'anna@backstube-moewe.test';
    private const string PASSWORD = 'Sauerteig seit 1987';
    private const string KURS = 'pg_01JFQ9BR0T0000000000000000';

    private string $accountId;

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->accountId = $this->createFirstAdmin(self::EMAIL, self::PASSWORD);
    }

    public function testAnAdminWithoutASecondFactorCanOnlyEnrolOne(): void
    {
        $login = $this->login();
        self::assertSame(200, $login['status'], $login['body']);
        self::assertSame('enrol', self::decode($login['body'])['stage']);
        $enrolling = self::headers($login);

        foreach (self::privileged() as [$method, $route, $body]) {
            $refused = $this->api($method, $route, $enrolling, $body);
            self::assertSame(403, $refused['status'], "$method $route: {$refused['body']}");
            self::assertSame('enrol', self::decode($refused['body'])['code'] ?? null, "$method $route");
        }
        self::assertSame(200, $this->api('GET', 'session', $enrolling)['status']);
        self::assertSame(['totp' => false, 'passkeys' => []], self::decode($this->api('GET', 'security', $enrolling)['body']));

        $started = $this->api('POST', 'totp', $enrolling);
        self::assertSame(201, $started['status'], $started['body']);
        $this->totpSecrets[self::EMAIL] = self::stringAt(self::decode($started['body']), 'secret');
        self::assertSame(403, $this->api('GET', 'pages', $enrolling)['status'], 'A secret not confirmed yet is no second factor.');
        $wrong = $this->api('POST', 'totp/confirm', $enrolling, ['code' => self::totp($this->totpSecrets[self::EMAIL], intdiv(time(), 30) + 5)]);
        self::assertSame(400, $wrong['status'], $wrong['body']);
        self::assertSame(403, $this->api('GET', 'pages', $enrolling)['status']);

        $confirmed = $this->api('POST', 'totp/confirm', $enrolling, ['code' => $this->nextCode(self::EMAIL)]);
        self::assertSame(200, $confirmed['status'], $confirmed['body']);
        self::assertSame('full', self::decode($confirmed['body'])['stage']);
        $full = self::headers($confirmed);
        self::assertSame(200, $this->api('GET', 'pages', $full)['status']);
        self::assertSame(200, $this->api('GET', 'accounts', $full)['status']);
        self::assertSame(401, $this->api('GET', 'session', $enrolling)['status'], 'The enrolling session ends with the login it finished.');
    }

    public function testAnAdminWithTotpGivesTheCodeAfterThePassword(): void
    {
        $this->finishLogin($this->login(), self::EMAIL);

        $login = $this->login();
        $body = self::decode($login['body']);
        self::assertSame('secondFactor', $body['stage'], $login['body']);
        self::assertSame(['totp'], $body['methods']);
        $pending = self::headers($login);
        foreach ([...self::privileged(), ['POST', 'totp', null], ['POST', 'passkeys/options', null], ['GET', 'security', null]] as [$method, $route, $sent]) {
            $refused = $this->api($method, $route, $pending, $sent);
            self::assertSame(403, $refused['status'], "$method $route: {$refused['body']}");
            self::assertSame('secondFactor', self::decode($refused['body'])['code'] ?? null, "$method $route");
        }

        $done = $this->api('POST', 'login/totp', $pending, ['code' => $this->nextCode(self::EMAIL)]);
        self::assertSame(200, $done['status'], $done['body']);
        self::assertSame('full', self::decode($done['body'])['stage']);
        self::assertSame(200, $this->api('GET', 'pages', self::headers($done))['status']);
        self::assertSame(401, $this->api('GET', 'session', $pending)['status'], 'The ID changes once more when the login is done.');
    }

    public function testEveryWrongCodeGetsTheSameAnswer(): void
    {
        $this->finishLogin($this->login(), self::EMAIL);
        $used = self::totp($this->totpSecrets[self::EMAIL], $this->usedSteps[self::EMAIL]);
        $now = intdiv(time(), 30);
        $pending = self::headers($this->login());

        $answers = [];
        foreach (['wrong' => self::totp($this->totpSecrets[self::EMAIL], $now + 5), 'used' => $used, 'too old' => self::totp($this->totpSecrets[self::EMAIL], $now - 3), 'no digits' => 'abcdef', 'empty' => ''] as $kind => $code) {
            $answer = $this->api('POST', 'login/totp', $pending, ['code' => $code]);
            $answers[$kind] = [$answer['status'], $answer['body']];
        }

        self::assertSame(array_fill_keys(array_keys($answers), [401, '{"error":"Der Code stimmt nicht."}']), $answers);
        self::assertSame(403, $this->api('GET', 'pages', $pending)['status']);
    }

    public function testCodesOfTheStepsAroundTheClockCountOnceEach(): void
    {
        $this->restartServer(['LEPORELLO_TEST_NOW' => '2027-12-24T08:00:10Z']);
        $now = intdiv((int) strtotime('2027-12-24T08:00:10Z'), 30);
        $this->finishLogin($this->login(), self::EMAIL);
        $secret = $this->totpSecrets[self::EMAIL];
        $codeAt = fn (int $step): array => $this->api('POST', 'login/totp', self::headers($this->login()), ['code' => self::totp($secret, $step)]);

        self::assertSame(401, $codeAt($now + 2)['status'], 'Two steps ahead is out of the window.');
        self::assertSame(200, $codeAt($now)['status'], 'The enrolment used the step before, so this one is next.');
        self::assertSame(401, $codeAt($now)['status'], 'A code works once.');
        self::assertSame(401, $codeAt($now - 1)['status'], 'Neither does an older one after it.');
        self::assertSame(200, $codeAt($now + 1)['status'], 'The step after counts, for a phone whose clock runs ahead.');
    }

    /** @return iterable<string, array{string, string}> RFC 6238 appendix B: the SHA-1 codes' last six digits */
    public static function rfcVectors(): iterable
    {
        yield '59' => ['1970-01-01T00:00:59Z', '287082'];
        yield '1111111109' => ['2005-03-18T01:58:29Z', '081804'];
        yield '1111111111' => ['2005-03-18T01:58:31Z', '050471'];
        yield '1234567890' => ['2009-02-13T23:31:30Z', '005924'];
        yield '2000000000' => ['2033-05-18T03:33:20Z', '279037'];
        yield '20000000000' => ['2603-10-11T11:33:20Z', '353130'];
    }

    public function testTheRfcTestVectorsLogIn(): void
    {
        // The RFC's secret, the ASCII bytes "12345678901234567890", planted as an enrolled one.
        $file = "$this->site/storage/accounts/$this->accountId.json";
        $account = self::decode((string) file_get_contents($file));
        $account['totp'] = ['secret' => 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', 'confirmed' => true, 'lastStep' => null];
        file_put_contents($file, json_encode($account, JSON_THROW_ON_ERROR));

        foreach (self::rfcVectors() as $time => [$now, $code]) {
            $this->restartServer(['LEPORELLO_TEST_NOW' => $now]);
            $done = $this->api('POST', 'login/totp', self::headers($this->login()), ['code' => $code]);
            self::assertSame(200, $done['status'], "At $time: {$done['body']}");
        }
    }

    public function testNoAnswerCarriesTheTotpSecretAfterItsEnrolment(): void
    {
        $full = self::headers($this->finishLogin($this->login(), self::EMAIL));
        $secret = $this->totpSecrets[self::EMAIL];

        $answers = [
            $this->api('GET', 'session', $full),
            $this->api('GET', 'security', $full),
            $this->api('GET', 'accounts', $full),
            $this->api('POST', 'totp', $full),
            $this->api('POST', 'passkeys/options', $full),
            $pending = $this->login(),
            $this->api('GET', 'session', self::headers($pending)),
            $this->api('POST', 'login/totp', self::headers($pending), ['code' => self::totp($secret, intdiv(time(), 30) + 5)]),
            $this->api('POST', 'login/totp', self::headers($pending), ['code' => $this->nextCode(self::EMAIL)]),
        ];

        self::assertSame(409, $answers[3]['status'], 'A confirmed secret is not replaced, nor shown again.');
        foreach ($answers as $answer) {
            self::assertStringNotContainsString($secret, $answer['body']);
            self::assertStringNotContainsString(strtolower($secret), $answer['body']);
        }
        self::assertSame(['totp' => true, 'passkeys' => []], self::decode($answers[1]['body']));
    }

    public function testWrongCodesAreThrottledAndARightPasswordBuysNoMoreGuesses(): void
    {
        $this->finishLogin($this->login(), self::EMAIL);
        $wrong = self::totp($this->totpSecrets[self::EMAIL], intdiv(time(), 30) + 5);

        foreach ([3, 2] as $guesses) {
            $pending = self::headers($this->login());
            for ($i = 0; $i < $guesses; $i++) {
                self::assertSame(401, $this->api('POST', 'login/totp', $pending, ['code' => $wrong])['status']);
            }
        }
        $throttled = $this->api('POST', 'login/totp', $pending, ['code' => $this->nextCode(self::EMAIL)]);

        self::assertSame(429, $throttled['status'], $throttled['body']);
        self::assertMatchesRegularExpression('/\A[1-9][0-9]*\z/', $throttled['headers']['retry-after'] ?? '');
    }

    public function testAPasswordLinkDoesNotSkipTheSecondFactor(): void
    {
        $anna = self::headers($this->finishLogin($this->login(), self::EMAIL));
        $made = self::decode($this->api('POST', 'accounts', $anna, ['email' => 'ben@backstube-moewe.test', 'role' => 'admin'])['body']);
        $ben = is_array($made['account'] ?? null) ? $made['account']['id'] ?? null : null;
        self::assertIsString($ben);

        $welcome = $this->setPassword(self::linkToken($made));
        self::assertSame('enrol', self::decode($welcome['body'])['stage'], 'A new admin enrolls a second factor before anything else.');
        $this->finishLogin($welcome, 'ben@backstube-moewe.test');

        // A reset mail's link works as an admin's new link does.
        $reset = $this->setPassword(self::linkToken(self::decode($this->api('POST', "accounts/$ben/link", $anna)['body'])));
        self::assertSame('secondFactor', self::decode($reset['body'])['stage'], 'A new password still needs the code after it.');
        self::assertSame(403, $this->api('GET', 'pages', self::headers($reset))['status']);
    }

    public function testAnAdminKeepsALastSecondFactorAndAnEditorWithTotpIsAskedForIt(): void
    {
        $admin = self::headers($this->finishLogin($this->login(), self::EMAIL));
        $removed = $this->api('DELETE', 'totp', $admin);
        self::assertSame(409, $removed['status'], $removed['body']);

        $set = $this->setPassword(self::linkToken(self::decode($this->api('POST', 'accounts', $admin, ['email' => 'ben@backstube-moewe.test'])['body'])));
        self::assertSame('full', self::decode($set['body'])['stage'], 'An editor needs no second factor.');
        $ben = self::headers($set);
        $started = $this->api('POST', 'totp', $ben);
        self::assertSame(201, $started['status'], $started['body']);
        $this->totpSecrets['ben@backstube-moewe.test'] = self::stringAt(self::decode($started['body']), 'secret');
        self::assertSame(200, $this->api('POST', 'totp/confirm', $ben, ['code' => $this->nextCode('ben@backstube-moewe.test')])['status']);

        self::assertSame('secondFactor', self::decode($this->login('ben@backstube-moewe.test', 'Roggen und Dinkel 42')['body'])['stage']);
        $gone = $this->api('DELETE', 'totp', $ben);
        self::assertSame(200, $gone['status'], $gone['body']);
        self::assertSame('full', self::decode($this->login('ben@backstube-moewe.test', 'Roggen und Dinkel 42')['body'])['stage']);
    }

    public function testAskingForPasskeyChallengesStoresNothingThatAFloodCouldFill(): void
    {
        $challenges = array_map(fn (int $ignored): string => $this->challenge('login/passkey/options'), range(1, 5));

        self::assertCount(5, array_unique($challenges));
        self::assertSame([], glob("$this->site/storage/challenges/*"));
    }

    public function testAKeyThatACrashLeftHalfWrittenIsMadeAgain(): void
    {
        $this->challenge('login/passkey/options');
        file_put_contents("$this->site/storage/challenges/.key", 'half');

        $this->challenge('login/passkey/options');

        self::assertSame(64, filesize("$this->site/storage/challenges/.key"));
    }

    public function testOneOfTwoRequestsWithTheSameSignedChallengeLogsInWhereLinkIsDisabled(): void
    {
        $passkey = new SoftwarePasskey(self::HOST);
        $admin = self::headers($this->login());
        $added = $this->api('POST', 'passkeys', $admin, ['credential' => $passkey->create($this->challenge('passkeys/options', $admin))]);
        self::assertSame(200, $added['status'], $added['body']);
        // Two servers, because one takes only one request at a time.
        $env = ['LEPORELLO_TEST_PAUSE_AT' => 'created:2'];
        $php = ['-d', 'disable_functions=link'];
        $this->restartServer($env, $php);
        $one = $this->address;
        $this->address = self::freeAddress();
        $this->spawn([PHP_BINARY, ...self::FRESH_CODE, ...$php, '-S', $this->address, '-t', $this->site, "$this->site/index.php"], $this->serverLogFile(), $env);
        $this->awaitServer();
        $login = (string) json_encode(['credential' => $passkey->get($this->challenge('login/passkey/options'))]);

        // The first request stops for two seconds with the challenge's file created and still empty.
        $used = glob("$this->site/storage/challenges/*");
        $first = stream_socket_client("tcp://$one");
        self::assertIsResource($first);
        fwrite($first, "POST /panel/api/login/passkey HTTP/1.0\r\nHost: " . self::HOST . "\r\nContent-Type: application/json\r\nContent-Length: " . strlen($login) . "\r\n\r\n$login");
        $deadline = microtime(true) + 10;
        while (glob("$this->site/storage/challenges/*") === $used && microtime(true) < $deadline) {
            usleep(5_000);
        }
        $second = $this->request('POST', '/panel/api/login/passkey', ['Content-Type' => 'application/json'], $login);

        self::assertStringStartsWith('HTTP/1.0 200', (string) stream_get_contents($first));
        self::assertSame(401, $second['status'], $second['body']);
    }

    public function testOnlyAnAdminCreatesAnAdmin(): void
    {
        $admin = self::headers($this->finishLogin($this->login(), self::EMAIL));
        $made = $this->api('POST', 'accounts', $admin, ['email' => 'ben@backstube-moewe.test', 'role' => 'admin']);
        self::assertSame(201, $made['status'], $made['body']);
        $account = self::decode($made['body'])['account'] ?? null;
        self::assertIsArray($account);
        self::assertSame('admin', $account['role'] ?? null);
        self::assertSame(400, $this->api('POST', 'accounts', $admin, ['email' => 'cleo@backstube-moewe.test', 'role' => 'owner'])['status']);
    }

    /** @param array<string, string> $headers */
    private function challenge(string $route, array $headers = []): string
    {
        $answer = $this->api('POST', $route, $headers);
        self::assertSame(200, $answer['status'], $answer['body']);
        $options = self::decode($answer['body'])['publicKey'] ?? null;
        self::assertIsArray($options);

        return self::stringAt($options, 'challenge');
    }

    /** @return list<array{string, string, mixed}> routes that act on something: method, route and body */
    private static function privileged(): array
    {
        return [
            ['GET', 'pages', null],
            ['GET', 'schema', null],
            ['GET', 'pages/' . self::KURS, null],
            ['PUT', 'pages/' . self::KURS . '/change-set', ['rev' => 0, 'changes' => []]],
            ['GET', 'media', null],
            ['GET', 'accounts', null],
            ['POST', 'accounts', ['email' => 'ben@backstube-moewe.test', 'role' => 'admin']],
            ['GET', 'snapshot-tokens', null],
            ['GET', 'doctor', null],
            ['POST', 'password/change', ['current' => self::PASSWORD, 'password' => 'Ein ganz neues Passwort']],
            ['DELETE', 'totp', null],
        ];
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function setPassword(string $token): array
    {
        return $this->request('POST', '/panel/api/password', ['Content-Type' => 'application/json'], (string) json_encode(['token' => $token, 'password' => 'Roggen und Dinkel 42']));
    }

    /** @param array<mixed> $made an answer with a password link */
    private static function linkToken(array $made): string
    {
        $token = is_array($made['link'] ?? null) ? $made['link']['token'] ?? null : null;
        self::assertIsString($token);

        return $token;
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function login(string $email = self::EMAIL, string $password = self::PASSWORD): array
    {
        return $this->request('POST', '/panel/api/login', ['Content-Type' => 'application/json'], (string) json_encode(['email' => $email, 'password' => $password]));
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function api(string $method, string $route, array $headers, mixed $body = null): array
    {
        return $this->request($method, "/panel/api/$route", $headers, $body === null ? '' : (string) json_encode($body));
    }

    /**
     * @param array{status: int, headers: array<string, string>, body: string} $answer
     * @return array<string, string> the session's cookie and CSRF token as request headers
     */
    private static function headers(array $answer): array
    {
        return ['Cookie' => self::cookieOf($answer), 'X-Leporello-Csrf' => self::stringAt(self::decode($answer['body']), 'csrf'), 'Content-Type' => 'application/json'];
    }
}
