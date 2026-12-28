<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Seam 2: someone lost their phone, and another admin lets them back in. Everything the account logged in
 * with goes at once, the one-time link is the only way in, and the second factor still comes after it.
 */
final class RecoveryTest extends TestCase
{
    use FirstAdmin;
    use SecondFactorLogin;
    use Webspace {
        setUp as private setUpWebspace;
    }

    private const string ANNA = 'anna@backstube-moewe.test';
    private const string BEN = 'ben@backstube-moewe.test';
    private const string CEM = 'cem@backstube-moewe.test';
    private const string PASSWORD = 'Sauerteig seit 1987';
    private const string NEW_PASSWORD = 'Dinkelbrot am Morgen';

    private string $annasId;
    private string $bensId;

    /** @var array<string, string> Anna's session, an admin's, as request headers */
    private array $anna;

    /** @var array<string, string> Ben's session, an admin's too */
    private array $ben;

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->annasId = $this->createFirstAdmin(self::ANNA, self::PASSWORD);
        $this->anna = self::headers($this->finishLogin($this->login(self::ANNA), self::ANNA));
        [$this->bensId, $this->ben] = $this->join(self::BEN, 'admin');
    }

    public function testAnAdminLetsAnotherAdminWithoutTheirPhoneBackInAndTheSecondFactorComesFirst(): void
    {
        $halfway = self::headers($this->login(self::BEN));

        $recovered = $this->recover($this->bensId);

        self::assertSame(200, $recovered['status'], $recovered['body']);
        $body = self::decode($recovered['body']);
        self::assertIsArray($body['account'] ?? null);
        self::assertSame('invited', $body['account']['status'] ?? null);
        self::assertSame('anna@backstube-moewe.test', is_array($body['account']['recovered'] ?? null) ? $body['account']['recovered']['by'] ?? null : null, 'The team sees who did it.');
        self::assertEqualsWithDelta(72 * 3600, self::linkSeconds($body), 60, 'It opens an account in use without anything else, so it stays short.');
        self::assertEqualsWithDelta(72 * 3600, self::linkSeconds(self::decode($again = $this->api('POST', "accounts/$this->bensId/link", $this->anna)['body'])), 60, 'So does the one that replaces it.');
        $body = self::decode($again);
        foreach (['full' => $this->ben, 'halfway' => $halfway] as $stage => $session) {
            self::assertSame(401, $this->api('GET', 'session', $session)['status'], "The $stage session ended at once.");
        }
        self::assertSame(401, $this->login(self::BEN)['status'], 'The old password alone must not lead to setting up a new factor.');

        $set = $this->setPassword(self::linkToken($body));
        self::assertSame(200, $set['status'], $set['body']);
        self::assertSame('enrol', self::decode($set['body'])['stage']);
        $enrolling = self::headers($set);
        self::assertTrue($this->listed($this->bensId)['enrolling'] ?? null, 'The team sees that Ben is not in yet.');
        foreach ([['GET', 'pages'], ['GET', 'accounts'], ['POST', "accounts/$this->annasId/recover"]] as [$method, $route]) {
            self::assertSame(403, $this->api($method, $route, $enrolling)['status'], "$method $route: no privilege before the second factor.");
        }
        self::assertSame(['totp' => false, 'passkeys' => []], self::decode($this->api('GET', 'security', $enrolling)['body']));

        unset($this->totpSecrets[self::BEN], $this->usedSteps[self::BEN]);
        $full = self::headers($this->finishLogin($set, self::BEN));
        self::assertSame(200, $this->api('GET', 'accounts', $full)['status']);
        self::assertFalse($this->listed($this->bensId)['enrolling'] ?? null);
        self::assertSame(404, $this->setPassword(self::linkToken($body))['status'], 'The link works once.');
    }

    public function testAPasskeyOfTheLostPhoneLogsNoOneInAnyMore(): void
    {
        $phone = new SoftwarePasskey(self::HOST);
        $added = $this->api('POST', 'passkeys', $this->ben, ['credential' => $phone->create($this->challenge('passkeys/options', $this->ben))]);
        self::assertSame(200, $added['status'], $added['body']);
        self::assertSame(200, $this->logInWith($phone)['status']);

        $token = self::linkToken(self::decode($this->recover($this->bensId)['body']));
        self::assertSame(401, $this->logInWith($phone)['status']);
        self::assertSame(200, $this->setPassword($token)['status']);
        self::assertSame(401, $this->logInWith($phone)['status'], 'Neither does it once the link is used.');
    }

    public function testAFactorAddedWhileTheAccountWasRecoveredGoesWithTheNewPassword(): void
    {
        $token = self::linkToken(self::decode($this->recover($this->bensId)['body']));
        // What a request of the old session leaves that passed the gate just before the recovery.
        $file = "$this->site/storage/accounts/$this->bensId.json";
        $account = self::decode((string) file_get_contents($file));
        $account['totp'] = ['secret' => 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', 'confirmed' => true, 'lastStep' => null];
        file_put_contents($file, json_encode($account, JSON_THROW_ON_ERROR));

        self::assertSame('enrol', self::decode($this->setPassword($token)['body'])['stage'], "Someone else's factor must not stay on the account.");
    }

    public function testAnEditorWhoLostTheirPhoneComesBackWithANewPassword(): void
    {
        [$cem, $session] = $this->join(self::CEM, 'editor');

        $token = self::linkToken(self::decode($this->recover($cem)['body']));

        self::assertSame(401, $this->api('GET', 'session', $session)['status'], 'Whoever found the phone is out.');
        self::assertSame('full', self::decode($this->setPassword($token)['body'])['stage']);
        self::assertSame(200, $this->login(self::CEM, self::NEW_PASSWORD)['status']);
    }

    public function testASessionLeftOpenIsNotEnough(): void
    {
        $code = self::totp($this->totpSecrets[self::ANNA], intdiv(time(), 30) + 5);
        foreach ([
            'nothing' => new \stdClass(),
            'a wrong password' => ['password' => 'Falsches Passwort 1', 'code' => $this->nextCode(self::ANNA)],
            'the password alone' => ['password' => self::PASSWORD],
            'a wrong code' => ['password' => self::PASSWORD, 'code' => $code],
            'no passkey' => ['credential' => ['id' => 'x']],
        ] as $kind => $proof) {
            self::assertSame(403, $this->api('POST', "accounts/$this->bensId/recover", $this->anna, $proof)['status'], $kind);
        }
        self::assertSame(200, $this->api('GET', 'session', $this->ben)['status'], 'A refusal changes nothing for Ben.');
        self::assertSame('secondFactor', self::decode($this->login(self::BEN)['body'])['stage']);
    }

    public function testAnotherPersonsPasskeyProvesNothing(): void
    {
        $bens = new SoftwarePasskey(self::HOST);
        $this->api('POST', 'passkeys', $this->ben, ['credential' => $bens->create($this->challenge('passkeys/options', $this->ben))]);

        $refused = $this->api('POST', "accounts/$this->bensId/recover", $this->anna, ['credential' => $bens->get($this->challenge('login/passkey/options'))]);

        self::assertSame(403, $refused['status'], $refused['body']);
    }

    public function testNobodyWithoutAnAdminsFullSessionRecoversAnAccount(): void
    {
        [$cem, $editor] = $this->join(self::CEM, 'editor');
        $proof = ['password' => self::NEW_PASSWORD];
        $route = "accounts/$this->bensId/recover";

        self::assertSame(401, $this->api('POST', $route, ['Content-Type' => 'application/json'], $proof)['status'], 'Without a session.');
        self::assertSame(403, $this->api('POST', $route, $editor, $proof)['status'], 'As an editor.');
        self::assertSame(403, $this->api('POST', "accounts/$cem/recover", $editor, $proof)['status'], 'As an editor, their own.');
        self::assertSame(403, $this->api('POST', $route, self::headers($this->login(self::ANNA)), $this->proof())['status'], 'As an admin whose code is still to come.');
        self::assertSame(403, $this->api('POST', $route, ['X-Leporello-Csrf' => 'falsch'] + $this->anna, $this->proof())['status'], 'From another site.');
        self::assertSame(200, $this->api('GET', 'session', $this->ben)['status']);
    }

    public function testAnAdminRecoversNeitherThemselvesNorWhoeverHasNoAccess(): void
    {
        self::assertSame(409, $this->recover($this->annasId)['status'], 'Removing your own last factor stays impossible.');
        self::assertSame(200, $this->api('GET', 'accounts', $this->anna)['status']);

        $this->api('POST', "accounts/$this->bensId/disable", $this->anna);
        self::assertSame(409, $this->recover($this->bensId)['status'], 'Recovering brings no one back whose access ended.');
        self::assertSame(401, $this->login(self::BEN)['status']);
        self::assertSame(404, $this->recover('us_01JFQ9N0B0DY00000000000000')['status']);
    }

    public function testGuessingAtTheProofIsThrottledLikeALogin(): void
    {
        for ($i = 0; $i < 5; $i++) {
            self::assertSame(403, $this->api('POST', "accounts/$this->bensId/recover", $this->anna, ['password' => "Falsches Passwort $i"])['status']);
        }
        $throttled = $this->recover($this->bensId);

        self::assertSame(429, $throttled['status'], $throttled['body']);
        self::assertMatchesRegularExpression('/\A[1-9][0-9]*\z/', $throttled['headers']['retry-after'] ?? '');
    }

    /**
     * Someone new, with a password and, as an admin, an authenticator app.
     *
     * @return array{string, array<string, string>} their ID and their session as request headers
     */
    private function join(string $email, string $role): array
    {
        $made = self::decode($this->api('POST', 'accounts', $this->anna, ['email' => $email, 'role' => $role])['body']);
        self::assertIsArray($made['account'] ?? null);
        $set = $this->setPassword(self::linkToken($made), self::PASSWORD);

        return [self::stringAt($made['account'], 'id'), self::headers($role === 'admin' ? $this->finishLogin($set, $email) : $set)];
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function recover(string $id): array
    {
        return $this->api('POST', "accounts/$id/recover", $this->anna, $this->proof());
    }

    /** @return array{password: string, code: string} */
    private function proof(): array
    {
        return ['password' => self::PASSWORD, 'code' => $this->nextCode(self::ANNA)];
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function logInWith(SoftwarePasskey $passkey): array
    {
        return $this->api('POST', 'login/passkey', ['Content-Type' => 'application/json'], ['credential' => $passkey->get($this->challenge('login/passkey/options'))]);
    }

    /** @param array<string, string> $headers */
    private function challenge(string $route, array $headers = []): string
    {
        $options = self::decode($this->api('POST', $route, $headers)['body'])['publicKey'] ?? null;
        self::assertIsArray($options);

        return self::stringAt($options, 'challenge');
    }

    /** @param array<mixed> $body */
    private static function linkSeconds(array $body): int
    {
        $link = $body['link'] ?? null;
        self::assertIsArray($link);
        self::assertIsString($link['expiresAt'] ?? null);

        return (int) strtotime($link['expiresAt']) - time();
    }

    /** @return array<mixed> the account as Anna's list shows it */
    private function listed(string $id): array
    {
        $accounts = self::decode($this->api('GET', 'accounts', $this->anna)['body'])['accounts'] ?? null;
        self::assertIsArray($accounts);
        foreach ($accounts as $account) {
            if (is_array($account) && ($account['id'] ?? null) === $id) {
                return $account;
            }
        }
        self::fail("The list has no account $id.");
    }

    /** @param array<mixed> $made an answer with a password link */
    private static function linkToken(array $made): string
    {
        self::assertIsArray($made['link'] ?? null, (string) json_encode($made));

        return self::stringAt($made['link'], 'token');
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function setPassword(string $token, string $password = self::NEW_PASSWORD): array
    {
        return $this->request('POST', '/panel/api/password', ['Content-Type' => 'application/json'], (string) json_encode(['token' => $token, 'password' => $password]));
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function login(string $email, string $password = self::PASSWORD): array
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
