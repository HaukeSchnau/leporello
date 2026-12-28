<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Seam 1: the first admin, created from the CLI with the one-time setup secret. */
final class FirstAdminTest extends TestCase
{
    use FixtureSite;
    use FirstAdmin;

    private const string EMAIL = 'anna@backstube-moewe.test';
    private const string PASSWORD = 'Sauerteig seit 1987';

    public function testTheFirstAdminNeedsTheSetupSecretAndTheSecretWorksOnce(): void
    {
        $secret = $this->setupSecret();

        [$exitCode, $stdout] = $this->createAdmin(self::EMAIL, self::PASSWORD, secret: null);
        self::assertSame(1, $exitCode, $stdout);
        self::assertArrayHasKey('error', self::decode($stdout));
        [$exitCode, $stdout] = $this->createAdmin(self::EMAIL, self::PASSWORD, secret: 'not-the-secret');
        self::assertSame(1, $exitCode, $stdout);
        self::assertSame([], $this->accountFiles(), 'A refused attempt writes no account.');

        [$exitCode, $stdout] = $this->createAdmin(' Anna@Backstube-Moewe.test ', self::PASSWORD, $secret);
        self::assertSame(0, $exitCode, $stdout);
        $id = self::accountId($stdout);
        self::assertMatchesRegularExpression('/\Aus_[0-9A-HJKMNP-TV-Z]{26}\z/', $id);
        self::assertSame(['account' => ['id' => $id, 'email' => self::EMAIL, 'role' => 'admin', 'name' => null, 'displayName' => 'anna@backstube-moewe.test']], self::decode($stdout), 'The address is stored normalized.');

        [$exitCode, $stdout] = $this->createAdmin('ben@backstube-moewe.test', self::PASSWORD, $secret);
        self::assertSame(1, $exitCode, 'The secret stops working once it was used.');
        self::assertArrayHasKey('error', self::decode($stdout));
        [$exitCode] = $this->leporello(['setup:secret']);
        self::assertSame(1, $exitCode, 'No new secret once the first admin exists.');
        self::assertSame(["$id.json"], $this->accountFiles());
    }

    public function testTheAccountIsAFileNamedByItsIdWithOnlyAPasswordHash(): void
    {
        [$exitCode, $stdout] = $this->createAdmin(self::EMAIL, self::PASSWORD, $this->setupSecret());
        self::assertSame(0, $exitCode, $stdout);
        $id = self::accountId($stdout);

        $file = $this->read("storage/accounts/$id.json");
        self::assertStringNotContainsString(self::PASSWORD, $file);
        self::assertStringNotContainsString(self::PASSWORD, $stdout);
        $hash = self::decode($file)['passwordHash'] ?? null;
        self::assertIsString($hash);
        self::assertTrue(password_verify(self::PASSWORD, $hash));
        self::assertContains(password_get_info($hash)['algoName'], ['argon2id', 'bcrypt']);
    }

    public function testWithoutAMintedSecretNoSecretWorks(): void
    {
        [$exitCode, $stdout] = $this->createAdmin(self::EMAIL, self::PASSWORD, secret: '');
        self::assertSame(1, $exitCode, $stdout);
        [$exitCode, $stdout] = $this->createAdmin(self::EMAIL, self::PASSWORD, secret: 'guess');
        self::assertSame(1, $exitCode, $stdout);
        self::assertSame([], $this->accountFiles());
    }

    public function testMintingAgainReplacesAnUnusedSecret(): void
    {
        $lost = $this->setupSecret();
        $secret = $this->setupSecret();

        self::assertNotSame($lost, $secret);
        self::assertSame(1, $this->createAdmin(self::EMAIL, self::PASSWORD, $lost)[0]);
        self::assertSame(0, $this->createAdmin(self::EMAIL, self::PASSWORD, $secret)[0]);
    }

    public function testTheSecretIsStoredOnlyAsAHash(): void
    {
        $secret = $this->setupSecret();

        self::assertStringNotContainsString($secret, $this->read('storage/setup.json'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function refusedInput(): iterable
    {
        yield 'a short password' => [self::EMAIL, 'kurz'];
        yield 'a password over 72 bytes' => [self::EMAIL, str_repeat('ä', 37)];
        yield 'no address' => ['', self::PASSWORD];
        yield 'not an address' => ['anna', self::PASSWORD];
        yield 'a path as the address' => ['../../anna@backstube-moewe.test', self::PASSWORD];
    }

    #[DataProvider('refusedInput')]
    public function testInputThatCannotMakeAnAccountIsRefusedAndKeepsTheSecret(string $email, string $password): void
    {
        $secret = $this->setupSecret();

        [$exitCode, $stdout] = $this->createAdmin($email, $password, $secret);

        self::assertSame(1, $exitCode, $stdout);
        self::assertArrayHasKey('error', self::decode($stdout));
        self::assertSame([], $this->accountFiles());
        self::assertSame(0, $this->createAdmin(self::EMAIL, self::PASSWORD, $secret)[0], 'A refused attempt leaves the secret usable.');
    }

    public function testAnEditorIsInvitedAndASiteWithoutAreasHasNobodyForThem(): void
    {
        [$exitCode, $stdout] = $this->leporello(['user:create', '--editor', self::EMAIL]);
        self::assertSame(0, $exitCode, $stdout);
        self::assertStringContainsString('"role":"editor"', str_replace(': ', ':', $stdout));

        [$exitCode, $stdout, $stderr] = $this->leporello(['user:create', '--areas', 'rita@backstube-moewe.test']) + [2 => ''];
        self::assertNotSame(0, $exitCode);
        self::assertStringContainsString('The Site has no Areas.', $stdout . $stderr);
    }

    public function testThePasswordIsRequired(): void
    {
        [$exitCode, $stdout] = $this->leporello(['user:create', '--admin', self::EMAIL], env: ['LEPORELLO_SETUP_SECRET' => $this->setupSecret()]);

        self::assertSame(1, $exitCode, $stdout);
        self::assertSame([], $this->accountFiles());
    }

    /** @return array{int, string, string} */
    private function createAdmin(string $email, string $password, ?string $secret): array
    {
        return $this->leporello(
            ['user:create', '--admin', $email],
            env: ['LEPORELLO_PASSWORD' => $password] + ($secret === null ? [] : ['LEPORELLO_SETUP_SECRET' => $secret]),
        );
    }

    /** @return list<string> */
    private function accountFiles(): array
    {
        return array_values(array_diff(@scandir("$this->site/storage/accounts") ?: [], ['.', '..']));
    }
}
