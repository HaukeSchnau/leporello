<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Seam 2: a person who forgot their password asks for a link, which the Site mails through the
 * client's own mailbox and builds from the configured host alone. A password change, by link or
 * logged in, ends the account's other sessions.
 */
final class PasswordResetTest extends TestCase
{
    use SecondFactorLogin;
    use Editors;
    use FirstAdmin;
    use SiteConfig;
    use SmtpSink;
    use Webspace {
        setUp as private setUpWebspace;
        tearDown as private tearDownWebspace;
    }

    private const string EMAIL = 'anna@backstube-moewe.test';
    private const string PASSWORD = 'Sauerteig seit 1987';
    private const string NEW_PASSWORD = 'Dinkelbrot am Morgen';
    private const string BEN = 'ben@backstube-moewe.test';
    private const string BENS_PASSWORD = 'Roggen und Dinkel 42';

    /** The panel's address for a reset link's token. */
    private const string LINK = '~\Ahttps://backstube-moewe\.test/panel/#/neues-passwort/([A-Za-z0-9_-]{43})\z~';

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->createFirstAdmin(self::EMAIL, self::PASSWORD);
    }

    protected function tearDown(): void
    {
        $this->stopMailbox();
        $this->tearDownWebspace();
    }

    public function testTheResetMailLinksToTheConfiguredHostWhateverHostTheRequestNames(): void
    {
        $this->configure(['hosts' => ['backstube-moewe.test', 'www.backstube-moewe.test']]);
        $this->startMailbox();

        $asked = $this->askForReset(self::EMAIL, ['Host' => 'www.backstube-moewe.test', 'X-Forwarded-Host' => 'angreifer.example', 'Origin' => 'https://angreifer.example']);

        self::assertSame(202, $asked['status'], $asked['body']);
        [$mail] = $this->mails(1);
        self::assertSame(self::MAILBOX_USER, $mail['from']);
        self::assertSame([self::EMAIL], $mail['to']);
        self::assertSame(self::MAILBOX_USER, $mail['headers']['from']);
        self::assertSame(self::EMAIL, $mail['headers']['to']);
        self::assertSame('Passwort zurücksetzen', iconv_mime_decode($mail['headers']['subject'], 0, 'UTF-8'));
        self::assertSame('text/plain; charset=UTF-8', $mail['headers']['content-type']);
        self::assertStringNotContainsString('angreifer', $mail['body']);
        self::assertMatchesRegularExpression(self::LINK, $this->linkIn($mail['body']));
        self::assertStringContainsString('30 Minuten', $mail['body']);

        $refused = $this->askForReset(self::EMAIL, ['Host' => 'angreifer.example']);
        self::assertSame(421, $refused['status'], 'A host the config does not name gets nothing.');
        $this->mails(1);
    }

    public function testTheLinkWorksOnceEndsEverySessionAndIsStoredOnlyAsItsHash(): void
    {
        $this->startMailbox();
        $before = $this->logIn(self::EMAIL, self::PASSWORD);
        $this->askForReset(self::EMAIL);
        $token = $this->tokenIn($this->mails(1)[0]);

        $stored = $this->storageBytes();
        self::assertStringNotContainsString($token, $stored);
        self::assertStringContainsString(hash('sha256', $token), $stored);

        $this->restartServer(['LEPORELLO_TEST_NOW' => gmdate('Y-m-d\TH:i:s\Z', time() + 29 * 60)]);
        $set = $this->setPassword($token, self::NEW_PASSWORD);

        self::assertSame(200, $set['status'], $set['body']);
        self::assertStringStartsWith('leporello_session=', $set['headers']['set-cookie'], 'The link logs its person in.');
        self::assertSame(401, $this->session($before)['status'], 'The session from before the reset ended.');
        self::assertSame(401, $this->logInResponse(self::EMAIL, self::PASSWORD)['status']);
        self::assertSame(200, $this->logInResponse(self::EMAIL, self::NEW_PASSWORD)['status']);
        self::assertSame(404, $this->setPassword($token, 'Noch ein Passwort 1')['status'], 'The link works once.');
        self::assertSame(200, $this->logInResponse(self::EMAIL, self::NEW_PASSWORD)['status']);
    }

    public function testTheLinkExpiresAfterThirtyMinutes(): void
    {
        $this->startMailbox();
        $this->askForReset(self::EMAIL);
        $token = $this->tokenIn($this->mails(1)[0]);

        $this->restartServer(['LEPORELLO_TEST_NOW' => gmdate('Y-m-d\TH:i:s\Z', time() + 30 * 60 + 5)]);
        $expired = $this->setPassword($token, self::NEW_PASSWORD);

        self::assertSame(404, $expired['status'], $expired['body']);
        self::assertSame(200, $this->logInResponse(self::EMAIL, self::PASSWORD)['status'], 'The old password still works.');
    }

    public function testAnUnknownAddressGetsTheSameAnswerAsAKnownOne(): void
    {
        $this->startMailbox();
        $anna = $this->logIn(self::EMAIL, self::PASSWORD);
        $ben = $this->createEditor($anna, self::BEN, self::BENS_PASSWORD);
        $this->api($anna, 'POST', "accounts/$ben/disable");

        $answers = [];
        foreach (['niemand@backstube-moewe.test', self::BEN, ' Anna@Backstube-Moewe.TEST ', 'keine Adresse'] as $email) {
            $asked = $this->askForReset($email);
            unset($asked['headers']['date']);
            $answers[$email] = $asked;
        }

        self::assertSame(202, $answers[self::BEN]['status'], $answers[self::BEN]['body']);
        foreach ($answers as $email => $answer) {
            self::assertSame($answers[self::BEN], $answer, "The answer for $email");
        }
        [$mail] = $this->mails(1);
        self::assertSame([self::EMAIL], $mail['to'], 'Only the active account gets mail; a disabled one gets none.');
    }

    public function testAnyoneMayAskWhetherTheSiteMailsLinksAndHearsNothingOfAnyAccount(): void
    {
        $this->configure(['smtp' => null]);
        $without = $this->request('GET', '/panel/api/password/reset', []);
        self::assertSame([200, ['mail' => false]], [$without['status'], self::decode($without['body'])]);
        self::assertSame(202, $this->askForReset(self::EMAIL)['status'], 'Asking anyway gets the answer it always got.');

        $this->startMailbox();
        self::assertSame(['mail' => true], self::decode($this->request('GET', '/panel/api/password/reset', [])['body']));
    }

    public function testAskingForAResetLeavesAnInviteAlone(): void
    {
        $anna = $this->logIn(self::EMAIL, self::PASSWORD);
        $withoutMailbox = $this->inviteToken($anna, self::BEN);
        self::assertSame(202, $this->askForReset(self::BEN)['status']);
        self::assertSame(200, $this->setPassword($withoutMailbox, self::BENS_PASSWORD)['status'], 'Whoever asks for a reset must not end an invite.');

        $this->startMailbox();
        $withMailbox = $this->inviteToken($anna, 'cem@backstube-moewe.test');
        self::assertSame(202, $this->askForReset('cem@backstube-moewe.test')['status']);
        $this->askForReset(self::EMAIL);
        self::assertSame([self::EMAIL], $this->mails(1)[0]['to'], 'Only someone who has a password gets a mail to reset it.');
        self::assertSame(200, $this->setPassword($withMailbox, self::BENS_PASSWORD)['status']);
    }

    public function testAskingForAResetVoidsNoLinkAnAdminMadeAndUsingEitherEndsBoth(): void
    {
        $this->startMailbox();
        $anna = $this->logIn(self::EMAIL, self::PASSWORD);
        $ben = $this->createEditor($anna, self::BEN, self::BENS_PASSWORD);
        $made = $this->api($anna, 'POST', "accounts/$ben/link");
        self::assertSame(200, $made['status'], $made['body']);
        $link = self::decode($made['body'])['link'] ?? null;
        self::assertIsArray($link);

        self::assertSame(202, $this->askForReset(self::BEN)['status']);
        $mailed = $this->tokenIn($this->mails(1)[0]);

        self::assertSame(200, $this->setPassword(self::stringAt($link, 'token'), self::NEW_PASSWORD)['status']);
        self::assertSame(404, $this->setPassword($mailed, 'Noch ein anderes Passwort')['status']);
    }

    public function testAnAccountNeedsAnAddressAMailCanReach(): void
    {
        $anna = $this->logIn(self::EMAIL, self::PASSWORD);

        $refused = $this->api($anna, 'POST', 'accounts', ['email' => '"ben"@backstube-moewe.test']);

        self::assertSame(400, $refused['status'], $refused['body']);
    }

    public function testChangingThePasswordEndsTheAccountsOtherSessions(): void
    {
        $phone = $this->logIn(self::EMAIL, self::PASSWORD);
        $laptop = $this->logIn(self::EMAIL, self::PASSWORD);

        $wrong = $this->changePassword($laptop, 'Falsches Passwort 1', self::NEW_PASSWORD);
        self::assertSame(403, $wrong['status'], $wrong['body']);
        self::assertSame(200, $this->session($phone)['status'], 'A refused change ends nothing.');
        $short = $this->changePassword($laptop, self::PASSWORD, 'zu kurz');
        self::assertSame(400, $short['status'], $short['body']);
        self::assertSame(403, $this->changePassword($laptop, self::PASSWORD, self::NEW_PASSWORD, csrf: '')['status'], 'A change needs the CSRF token.');

        $changed = $this->changePassword($laptop, self::PASSWORD, self::NEW_PASSWORD);

        self::assertSame(200, $changed['status'], $changed['body']);
        self::assertSame(401, $this->session($phone)['status'], 'The other device is logged out.');
        self::assertSame(401, $this->session($laptop)['status'], 'The session ID rotates.');
        $rotated = self::sessionOf($changed);
        self::assertSame(200, $this->session($rotated)['status'], 'This device stays logged in.');
        self::assertSame(401, $this->logInResponse(self::EMAIL, self::PASSWORD)['status']);
        self::assertSame(200, $this->logInResponse(self::EMAIL, self::NEW_PASSWORD)['status']);
    }

    public function testWrongCurrentPasswordsAreThrottledLikeLogins(): void
    {
        $session = $this->logIn(self::EMAIL, self::PASSWORD);
        for ($i = 0; $i < 5; $i++) {
            self::assertSame(403, $this->changePassword($session, "Falsches Passwort $i", self::NEW_PASSWORD)['status']);
        }

        $throttled = $this->changePassword($session, self::PASSWORD, self::NEW_PASSWORD);

        self::assertSame(429, $throttled['status'], $throttled['body']);
        self::assertSame(200, $this->session($session)['status']);
    }

    public function testResetRequestsForOneAddressAreThrottled(): void
    {
        $this->startMailbox();
        for ($i = 0; $i < 5; $i++) {
            self::assertSame(202, $this->askForReset('niemand@backstube-moewe.test')['status']);
        }

        $throttled = $this->askForReset('niemand@backstube-moewe.test');

        self::assertSame(429, $throttled['status'], $throttled['body']);
        self::assertSame(202, $this->askForReset(self::EMAIL, from: '127.0.0.2')['status'], 'Another address from another client still gets its mail.');
        $this->mails(1);
    }

    public function testTheSiteSendsNoMoreMailInAnHourThanTheConfigAllows(): void
    {
        $this->configure(['limits' => ['mailsPerHour' => 1]]);
        $this->startMailbox();
        $anna = $this->logIn(self::EMAIL, self::PASSWORD);
        $this->createEditor($anna, self::BEN, self::BENS_PASSWORD);

        self::assertSame(202, $this->askForReset(self::EMAIL)['status']);
        $this->mails(1);
        self::assertSame(202, $this->askForReset(self::BEN)['status']);

        $this->assertNoMoreThanOneMail();
    }

    /** @return iterable<string, array{'starttls'|'tls'}> */
    public static function encryptions(): iterable
    {
        yield 'STARTTLS' => ['starttls'];
        yield 'TLS from the first byte' => ['tls'];
    }

    /** @param 'starttls'|'tls' $mode */
    #[DataProvider('encryptions')]
    public function testTheMailGoesOutEncryptedAndAuthenticated(string $mode): void
    {
        $this->startMailbox($mode);

        $this->askForReset(self::EMAIL);

        self::assertSame([self::EMAIL], $this->mails(1)[0]['to']);
    }

    public function testNoMailGoesToAMailboxWhoseCertificateTheSiteDoesNotTrust(): void
    {
        $this->startMailbox(trusted: false);

        self::assertSame(202, $this->askForReset(self::EMAIL)['status']);

        $this->assertNoMail();
    }

    public function testThePasswordNeverGoesToAMailboxWithoutTls(): void
    {
        $this->startMailbox('plain');

        self::assertSame(202, $this->askForReset(self::EMAIL)['status']);

        $this->assertNoMail();
    }

    private function assertNoMoreThanOneMail(): void
    {
        usleep(500_000);
        self::assertCount(1, glob("$this->mailbox/*.json") ?: []);
    }

    private function linkIn(string $body): string
    {
        return preg_match('~https://\S+~', $body, $match) === 1 ? $match[0] : self::fail("The mail holds no link: $body");
    }

    /** @param array{headers: array<string, string>, body: string} $mail */
    private function tokenIn(array $mail): string
    {
        $link = $this->linkIn($mail['body']);

        return preg_match(self::LINK, $link, $match) === 1 ? $match[1] : self::fail("The link $link is no reset link on the configured host.");
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function askForReset(string $email, array $headers = [], string $from = '127.0.0.1'): array
    {
        return $this->request('POST', '/panel/api/password/reset', ['Content-Type' => 'application/json', ...$headers], (string) json_encode(['email' => $email]), $from);
    }

    /**
     * @param array{cookie: string, csrf: string} $admin
     * @return string the token of the link that invites $email
     */
    private function inviteToken(array $admin, string $email): string
    {
        $created = $this->api($admin, 'POST', 'accounts', ['email' => $email]);
        self::assertSame(201, $created['status'], $created['body']);
        $link = self::decode($created['body'])['link'] ?? null;
        self::assertIsArray($link);
        self::assertIsString($link['token'] ?? null);

        return $link['token'];
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function setPassword(string $token, string $password): array
    {
        return $this->request('POST', '/panel/api/password', ['Content-Type' => 'application/json'], (string) json_encode(['token' => $token, 'password' => $password]));
    }

    /**
     * @param array{cookie: string, csrf: string} $as
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function changePassword(array $as, string $current, string $password, ?string $csrf = null): array
    {
        return $this->api($as, 'POST', 'password/change', ['current' => $current, 'password' => $password], $csrf);
    }

    /**
     * @param array{cookie: string, csrf: string} $as
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function session(array $as): array
    {
        return $this->request('GET', '/panel/api/session', ['Cookie' => $as['cookie']]);
    }

    /**
     * @param array{cookie: string, csrf: string} $as
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function api(array $as, string $method, string $route, mixed $body = null, ?string $csrf = null): array
    {
        return $this->request($method, "/panel/api/$route", ['Cookie' => $as['cookie'], 'X-Leporello-Csrf' => $csrf ?? $as['csrf'], 'Content-Type' => 'application/json'], $body === null ? '' : (string) json_encode($body));
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function logInResponse(string $email, string $password): array
    {
        return $this->request('POST', '/panel/api/login', ['Content-Type' => 'application/json'], (string) json_encode(['email' => $email, 'password' => $password]));
    }

    /** @return array{cookie: string, csrf: string} */
    private function logIn(string $email, string $password): array
    {
        $login = $this->finishLogin($this->logInResponse($email, $password), $email);
        self::assertSame(200, $login['status'], $login['body']);

        return self::sessionOf($login);
    }

    /**
     * @param array{status: int, headers: array<string, string>, body: string} $answer
     * @return array{cookie: string, csrf: string}
     */
    private static function sessionOf(array $answer): array
    {
        $cookie = preg_match('/\Aleporello_session=([^;]*)/', $answer['headers']['set-cookie'] ?? '', $match) === 1 ? $match[1] : self::fail('The answer sets no session cookie.');
        $csrf = self::decode($answer['body'])['csrf'] ?? null;
        self::assertIsString($csrf);

        return ['cookie' => "leporello_session=$cookie", 'csrf' => $csrf];
    }

    /** Every file in `storage/` but the counters and sessions, which hold only hashes of other things. */
    private function storageBytes(): string
    {
        $bytes = '';
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$this->site/storage", \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            $bytes .= $file->getPathname() . "\n" . file_get_contents($file->getPathname()) . "\n";
        }

        return $bytes;
    }
}
