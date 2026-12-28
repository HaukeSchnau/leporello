<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Seam 1: the Site's host-facing settings live in `site/config.php`, which `leporello check` checks,
 * and the SMTP password lives in `storage/`, set through the CLI and never in the Site's repository.
 */
final class SiteConfigTest extends TestCase
{
    use FixtureSite;
    use SiteConfig;

    /** @return iterable<string, array{array<string, mixed>, list<array{path: string, message: string}>}> */
    public static function mistakes(): iterable
    {
        yield 'no hosts' => [['hosts' => null], [['path' => 'hosts', 'message' => 'names no host: list the host names the Site answers on, the canonical one first']]];
        yield 'a host with a scheme' => [['hosts' => ['https://backstube-moewe.test']], [['path' => 'hosts', 'message' => 'the host https://backstube-moewe.test must be a lower-case host name without a scheme or port']]];
        yield 'a time zone that is no IANA name' => [['zone' => 'Europe/Hamburg'], [['path' => 'zone', 'message' => 'the zone Europe/Hamburg is not an IANA time zone name such as Europe/Berlin']]];
        yield 'an SMTP port as text' => [
            ['smtp' => ['host' => 'smtp.example.org', 'port' => '587', 'user' => 'website@example.org', 'from' => 'website@example.org']],
            [['path' => 'smtp/port', 'message' => 'must be a port number from 1 to 65535']],
        ];
        yield 'an SMTP sender that is no address' => [
            ['smtp' => ['host' => 'smtp.example.org', 'port' => 587, 'user' => 'website@example.org', 'from' => 'Website']],
            [['path' => 'smtp/from', 'message' => 'must be an email address']],
        ];
        yield 'an SMTP password in the config' => [
            ['smtp' => ['host' => 'smtp.example.org', 'port' => 587, 'user' => 'website@example.org', 'from' => 'website@example.org', 'password' => 'geheim']],
            [['path' => 'smtp/password', 'message' => 'is not a setting: the password never goes into the Site\'s repository. Set it with leporello smtp:password']],
        ];
        yield 'unencrypted SMTP' => [
            ['smtp' => ['host' => 'smtp.example.org', 'port' => 25, 'user' => 'website@example.org', 'from' => 'website@example.org', 'encryption' => 'none']],
            [['path' => 'smtp/encryption', 'message' => 'must be starttls or tls: the password never travels unencrypted']],
        ];
        yield 'a trusted proxy that is no IP address' => [['trustedProxies' => ['proxy.example.org']], [['path' => 'trustedProxies', 'message' => 'proxy.example.org is not an IP address']]];
        yield 'a mail limit of zero' => [['limits' => ['mailsPerHour' => 0]], [['path' => 'limits/mailsPerHour', 'message' => 'must be a whole number of at least 1']]];
        yield 'a misspelt key' => [['zeitzone' => 'Europe/Berlin'], [['path' => 'zeitzone', 'message' => 'is not a setting; the settings are hosts, zone, smtp, trustedProxies, limits and indexNow']]];
        yield 'an IndexNow key with a slash' => [['indexNow' => 'a1b2/c3d4'], [['path' => 'indexNow', 'message' => 'must be a key of 8 to 128 letters, digits and hyphens']]];
    }

    /**
     * @param array<string, mixed> $settings
     * @param list<array{path: string, message: string}> $problems
     */
    #[DataProvider('mistakes')]
    public function testCheckNamesEachConfigMistakeByItsPath(array $settings, array $problems): void
    {
        $this->configure($settings);

        [$exitCode, $stdout] = $this->leporello(['check']);

        self::assertSame(1, $exitCode, $stdout);
        self::assertSame(['config' => $problems, 'schema' => []], self::decode($stdout));
    }

    public function testCheckNamesAMissingConfig(): void
    {
        unlink("$this->site/site/config.php");

        [$exitCode, $stdout] = $this->leporello(['check']);

        self::assertSame(1, $exitCode, $stdout);
        self::assertSame(['config' => [['path' => '', 'message' => 'site/config.php is missing: it returns the Site\'s hosts and its other host-facing settings']], 'schema' => []], self::decode($stdout));
    }

    public function testACleanConfigLeadsTheCheck(): void
    {
        [$exitCode, $stdout] = $this->leporello(['check']);

        self::assertSame(0, $exitCode, $stdout);
        self::assertSame(['config', 'schema', 'phpstan', 'content', 'drift', 'render', 'clockReads', 'pending', 'stale'], array_keys(self::decode($stdout)));
    }

    public function testTheSmtpPasswordGoesIntoStorageFromTheEnvironment(): void
    {
        [$exitCode, $stdout] = $this->leporello(['smtp:password'], ['LEPORELLO_SMTP_PASSWORD' => 'Postfach-Passwort 1']);

        self::assertSame(0, $exitCode, $stdout);
        self::assertSame(['stored' => 'storage/smtp.json'], self::decode($stdout));
        self::assertStringNotContainsString('Postfach', $stdout);
        self::assertSame(['password' => 'Postfach-Passwort 1'], self::decode($this->read('storage/smtp.json')));
        self::assertSame(0600, fileperms("$this->site/storage/smtp.json") & 0777, 'Only the Site\'s own user reads it.');
        foreach (['site', 'content'] as $folder) {
            self::assertStringNotContainsString('Postfach-Passwort', (string) shell_exec('grep -r Postfach-Passwort ' . escapeshellarg("$this->site/$folder")));
        }
    }

    public function testTheSmtpPasswordNeverComesFromAnArgument(): void
    {
        [$exitCode, $stdout] = $this->leporello(['smtp:password']);

        self::assertSame(1, $exitCode, $stdout);
        self::assertSame(['error' => 'Set LEPORELLO_SMTP_PASSWORD to the mailbox\'s password.'], self::decode($stdout));
        self::assertFileDoesNotExist("$this->site/storage/smtp.json");
        self::assertSame(2, $this->leporello(['smtp:password', 'geheim'])[0], 'A password as an argument is a usage error.');
    }
}
