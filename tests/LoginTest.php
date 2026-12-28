<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Seam 2: logging in to the panel's JSON API, sessions, CSRF and throttling. */
final class LoginTest extends TestCase
{
    use FirstAdmin;
    use Webspace {
        setUp as private setUpWebspace;
    }

    private const string EMAIL = 'anna@backstube-moewe.test';
    private const string PASSWORD = 'Sauerteig seit 1987';
    private const string COOKIE = 'leporello_session';

    /** The admin the CLI created. */
    private string $accountId;

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->accountId = $this->createFirstAdmin(self::EMAIL, self::PASSWORD);
    }

    public function testACorrectLoginSetsASecureHttpOnlyLaxSessionCookie(): void
    {
        $response = $this->login(self::EMAIL, self::PASSWORD);

        self::assertSame(200, $response['status'], $response['body']);
        self::assertSame('application/json; charset=utf-8', $response['headers']['content-type']);
        self::assertSame('no-store', $response['headers']['cache-control']);
        $attributes = array_map(trim(...), explode(';', $response['headers']['set-cookie']));
        self::assertMatchesRegularExpression('/\A' . self::COOKIE . '=[A-Za-z0-9_-]{43}\z/', $attributes[0]);
        foreach (['Secure', 'HttpOnly', 'SameSite=Lax', 'Path=/panel/'] as $attribute) {
            self::assertContains($attribute, $attributes);
        }
        $body = self::decode($response['body']);
        self::assertSame(['id' => $this->accountId, 'email' => self::EMAIL, 'role' => 'admin', 'name' => null, 'displayName' => 'anna@backstube-moewe.test'], $body['account']);
        self::assertIsString($body['csrf']);
        self::assertStringNotContainsString('$argon2', $response['body']);
        self::assertStringNotContainsString('$2y$', $response['body']);

        $session = $this->get('/panel/api/session', ['Cookie' => self::COOKIE . '=' . self::sessionId($response)]);
        self::assertSame(200, $session['status'], $session['body']);
        self::assertSame($body, self::decode($session['body']));
    }

    public function testTheAddressIsNormalizedBeforeTheLookup(): void
    {
        self::assertSame(200, $this->login(' Anna@BACKSTUBE-moewe.test ', self::PASSWORD)['status']);
    }

    public function testTheSessionIdChangesOnLogin(): void
    {
        $first = self::sessionId($this->login(self::EMAIL, self::PASSWORD));

        $second = $this->login(self::EMAIL, self::PASSWORD, ['Cookie' => self::COOKIE . "=$first"]);
        $planted = $this->login(self::EMAIL, self::PASSWORD, ['Cookie' => self::COOKIE . '=' . str_repeat('A', 43)]);

        self::assertNotSame($first, self::sessionId($second));
        self::assertNotSame(str_repeat('A', 43), self::sessionId($planted), 'A session ID the client picked is never adopted.');
        self::assertSame(401, $this->session($first)['status'], 'Logging in again ends the session the browser carried.');
        self::assertSame(200, $this->session(self::sessionId($second))['status']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function failedLogins(): iterable
    {
        yield 'a wrong password' => [self::EMAIL, 'Roggen seit 1987'];
        yield 'an unknown user' => ['ben@backstube-moewe.test', self::PASSWORD];
        yield 'an over-long password' => [self::EMAIL, self::PASSWORD . str_repeat('x', 1000)];
    }

    #[DataProvider('failedLogins')]
    public function testAFailedLoginGetsTheUniformFailure(string $email, string $password): void
    {
        $response = $this->login($email, $password);

        self::assertSame(401, $response['status']);
        self::assertSame(['error' => 'E-Mail-Adresse oder Passwort stimmt nicht.'], self::decode($response['body']));
        self::assertArrayNotHasKey('set-cookie', $response['headers']);
        unset($response['headers']['date']);
        $this->throttleIsReset();
        $wrongPassword = $this->login(self::EMAIL, 'Roggen seit 1987');
        unset($wrongPassword['headers']['date']);
        self::assertSame($wrongPassword, $response);
    }

    public function testFailuresTakeTheSameTimeWithinHalfAPasswordCheck(): void
    {
        $attempts = [
            'wrong password' => [self::EMAIL, 'Roggen seit 1987'],
            'unknown user' => ['ben@backstube-moewe.test', self::PASSWORD],
            'over-long password' => [self::EMAIL, self::PASSWORD . str_repeat('x', 1000)],
        ];
        $times = array_fill_keys(array_keys($attempts), []);
        for ($round = 0; $round < 15; $round++) {
            $kinds = array_keys($attempts);
            shuffle($kinds);
            foreach ($kinds as $kind) {
                [$email, $password] = $attempts[$kind];
                $this->throttleIsReset();
                $start = hrtime(true);
                self::assertSame(401, $this->login($email, $password)['status']);
                $times[$kind][] = (hrtime(true) - $start) / 1e6;
            }
        }

        $medians = array_map(static function (array $ms): float {
            sort($ms);

            return $ms[intdiv(count($ms), 2)];
        }, $times);
        // A skipped password check shows as a gap of nearly the whole median, on a fast host or a slow one.
        // Half the slowest median leaves room for a loaded host's file I/O and still catches that.
        self::assertLessThan(max($medians) / 2, max($medians) - min($medians), 'Median milliseconds: ' . json_encode($medians));
    }

    public function testFiveFailuresForOneAccountThrottleItFromEveryAddress(): void
    {
        // The address is normalized before counting, so case and spaces open no new counter.
        foreach (['anna@backstube-moewe.test', 'ANNA@backstube-moewe.test', ' anna@backstube-moewe.test', 'Anna@Backstube-Moewe.Test', 'anna@BACKSTUBE-MOEWE.TEST'] as $i => $email) {
            self::assertSame(401, $this->login($email, 'Roggen seit 1987', from: '127.0.0.' . (2 + $i))['status']);
        }

        $throttled = $this->login(self::EMAIL, self::PASSWORD, from: '127.0.0.9');

        self::assertSame(429, $throttled['status'], 'Even the right password waits.');
        self::assertArrayNotHasKey('set-cookie', $throttled['headers']);
        self::assertGreaterThan(0, (int) $throttled['headers']['retry-after']);
        self::assertLessThanOrEqual(900, (int) $throttled['headers']['retry-after']);
        self::assertSame(429, $this->login('ANNA@backstube-moewe.test', self::PASSWORD, from: '127.0.0.10')['status']);
    }

    public function testFourFailuresAndASuccessStartTheAccountsCountAgain(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $this->login(self::EMAIL, 'Roggen seit 1987', from: '127.0.0.' . (2 + $i));
        }
        self::assertSame(200, $this->login(self::EMAIL, self::PASSWORD, from: '127.0.0.6')['status']);
        for ($i = 0; $i < 4; $i++) {
            $this->login(self::EMAIL, 'Roggen seit 1987', from: '127.0.0.' . (7 + $i));
        }

        self::assertSame(200, $this->login(self::EMAIL, self::PASSWORD, from: '127.0.0.11')['status']);
    }

    public function testFiveFailuresFromOneAddressThrottleItForEveryAccount(): void
    {
        for ($i = 0; $i < 5; $i++) {
            self::assertSame(401, $this->login("gast$i@backstube-moewe.test", self::PASSWORD)['status']);
        }

        self::assertSame(429, $this->login(self::EMAIL, self::PASSWORD)['status']);
        self::assertSame(200, $this->login(self::EMAIL, self::PASSWORD, from: '127.0.0.2')['status'], 'Another address may still log in.');
    }

    public function testForwardedHeadersDoNotOpenNewCountersWhileNoProxyIsTrusted(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $forged = "203.0.113.$i";
            $response = $this->login("gast$i@backstube-moewe.test", self::PASSWORD, [
                'X-Forwarded-For' => $forged,
                'X-Real-IP' => $forged,
                'Client-IP' => $forged,
                'Forwarded' => "for=$forged",
            ]);
            self::assertSame(401, $response['status']);
        }

        $throttled = $this->login(self::EMAIL, self::PASSWORD, ['X-Forwarded-For' => '203.0.113.99']);

        self::assertSame(429, $throttled['status']);
    }

    public function testAWriteWithoutTheCsrfHeaderIsRefused(): void
    {
        $login = $this->login(self::EMAIL, self::PASSWORD);
        $id = self::sessionId($login);
        $csrf = self::decode($login['body'])['csrf'];
        self::assertIsString($csrf);

        $missing = $this->request('POST', '/panel/api/logout', ['Cookie' => self::COOKIE . "=$id"]);
        $wrong = $this->request('POST', '/panel/api/logout', ['Cookie' => self::COOKIE . "=$id", 'X-Leporello-Csrf' => strrev($csrf)]);
        $empty = $this->request('POST', '/panel/api/logout', ['Cookie' => self::COOKIE . "=$id", 'X-Leporello-Csrf' => '']);

        foreach (['missing' => $missing, 'wrong' => $wrong, 'empty' => $empty] as $kind => $response) {
            self::assertSame(403, $response['status'], $kind);
        }
        self::assertSame(200, $this->session($id)['status'], 'A refused write changes nothing.');
    }

    public function testALoginThatAFormCouldSendIsRefused(): void
    {
        $body = http_build_query(['email' => self::EMAIL, 'password' => self::PASSWORD]);

        $form = $this->request('POST', '/panel/api/login', ['Content-Type' => 'application/x-www-form-urlencoded'], $body);
        $plain = $this->request('POST', '/panel/api/login', ['Content-Type' => 'text/plain'], (string) json_encode(['email' => self::EMAIL, 'password' => self::PASSWORD]));

        self::assertSame(415, $form['status']);
        self::assertSame(415, $plain['status']);
        self::assertArrayNotHasKey('set-cookie', $plain['headers']);
    }

    public function testLogoutRevokesTheSession(): void
    {
        $login = $this->login(self::EMAIL, self::PASSWORD);
        $id = self::sessionId($login);
        $other = self::sessionId($this->login(self::EMAIL, self::PASSWORD, from: '127.0.0.2'));

        $logout = $this->logout($id, self::decode($login['body'])['csrf']);

        self::assertSame(204, $logout['status']);
        self::assertStringContainsString('Max-Age=0', $logout['headers']['set-cookie']);
        self::assertSame(401, $this->session($id)['status']);
        self::assertSame(401, $this->logout($id, self::decode($login['body'])['csrf'])['status']);
        self::assertSame(200, $this->session($other)['status'], 'Logout ends only its own session.');
    }

    public function testASessionThatRanOutSaysSoToWhoeverHoldsItAndAnEndedOneDoesNot(): void
    {
        $login = $this->login(self::EMAIL, self::PASSWORD);
        $id = self::sessionId($login);
        $ended = $this->login(self::EMAIL, self::PASSWORD);
        $this->logout(self::sessionId($ended), self::decode($ended['body'])['csrf']);
        self::assertStringContainsString('Max-Age=' . (30 * 60 + 90 * 86400), $login['headers']['set-cookie'], 'The browser still sends the ID once the session ran out.');
        $file = $this->site . '/storage/sessions/' . hash('sha256', $id) . '.json';
        $lastedUntil = fn(int $at): int|false => file_put_contents($file, json_encode(['expiresAt' => $at] + self::decode((string) file_get_contents($file))));

        $lastedUntil(time() - 1);
        foreach (['the first tab', 'the next tab'] as $tab) {
            $answer = $this->session($id);
            self::assertSame(401, $answer['status'], $tab);
            self::assertSame('sessionRanOut', self::decode($answer['body'])['code'] ?? null, $tab);
        }
        foreach ([self::sessionId($ended), str_repeat('A', 43), hash('sha256', $id), ''] as $other) {
            self::assertArrayNotHasKey('code', self::decode($this->session($other)['body']), $other);
        }

        $lastedUntil(time() - 89 * 86400);
        $this->login(self::EMAIL, self::PASSWORD);
        self::assertSame('sessionRanOut', self::decode($this->session($id)['body'])['code'] ?? null);
        $lastedUntil(time() - 91 * 86400);
        $this->login(self::EMAIL, self::PASSWORD);
        self::assertFileDoesNotExist($file, 'A login sweeps what ran out as long ago as an untouched draft is discarded.');
    }

    public function testWithoutASessionTheApiAnswers401(): void
    {
        self::assertSame(401, $this->get('/panel/api/session')['status']);
        self::assertSame(401, $this->session('not-a-session-id')['status']);
        self::assertSame(401, $this->session('../../storage/accounts/' . $this->accountId)['status']);
    }

    public function testAccountFilesAreDenied(): void
    {
        $this->login(self::EMAIL, self::PASSWORD);

        foreach (["/storage/accounts/$this->accountId.json", '/storage/setup.json', '/storage/', '/STORAGE/accounts/'] as $path) {
            $response = $this->get($path);
            self::assertSame(404, $response['status'], $path);
            self::assertStringNotContainsString('passwordHash', $response['body'], $path);
        }
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function login(string $email, string $password, array $headers = [], string $from = '127.0.0.1'): array
    {
        $body = json_encode(['email' => $email, 'password' => $password], JSON_THROW_ON_ERROR);

        return $this->request('POST', '/panel/api/login', ['Content-Type' => 'application/json', ...$headers], $body, $from);
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function session(string $id): array
    {
        return $this->get('/panel/api/session', ['Cookie' => self::COOKIE . "=$id"]);
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function logout(string $id, mixed $csrf): array
    {
        self::assertIsString($csrf);

        return $this->request('POST', '/panel/api/logout', ['Cookie' => self::COOKIE . "=$id", 'X-Leporello-Csrf' => $csrf]);
    }

    /** @param array{status: int, headers: array<string, string>, body: string} $response */
    private static function sessionId(array $response): string
    {
        self::assertSame(200, $response['status'], $response['body']);
        if (preg_match('/\A' . self::COOKIE . '=([^;]*)/', $response['headers']['set-cookie'] ?? '', $match) !== 1) {
            self::fail('The response sets no session cookie.');
        }

        return $match[1];
    }

    /** Throttle counters can be rebuilt, so an operator may delete them, as this test does between timed attempts. */
    private function throttleIsReset(): void
    {
        if (is_dir("$this->site/storage/throttle")) {
            self::removeTree("$this->site/storage/throttle");
        }
    }
}
