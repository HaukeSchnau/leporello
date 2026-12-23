<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Assert;

/**
 * Finishes a panel login past the second factor, as a person with an authenticator app does: an
 * admin without one enrolls TOTP, and anyone with TOTP types the current code. The codes come from
 * this file's own RFC 6238, on the clock the test server runs with. Uses Webspace.
 */
trait SecondFactorLogin
{
    /** @var array<string, string> each address's TOTP secret, as its enrolment showed it */
    private array $totpSecrets = [];

    /** @var array<string, int> the last step each address used a code of */
    private array $usedSteps = [];

    /**
     * The answer that finished the login $login started: $login itself when the password was enough.
     *
     * @param array{status: int, headers: array<string, string>, body: string} $login
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function finishLogin(array $login, string $email, string $from = '127.0.0.1'): array
    {
        Assert::assertSame(200, $login['status'], $login['body']);
        $body = self::decode($login['body']);
        $stage = $body['stage'] ?? null;
        if ($stage === 'full') {
            return $login;
        }
        $headers = ['Cookie' => self::cookieOf($login), 'X-Leporello-Csrf' => self::stringAt($body, 'csrf'), 'Content-Type' => 'application/json'];
        if ($stage === 'enrol') {
            $started = $this->request('POST', '/panel/api/totp', $headers, '', $from);
            Assert::assertSame(201, $started['status'], $started['body']);
            $this->totpSecrets[$email] = self::stringAt(self::decode($started['body']), 'secret');
            $done = $this->request('POST', '/panel/api/totp/confirm', $headers, (string) json_encode(['code' => $this->nextCode($email)]), $from);
        } else {
            Assert::assertSame('secondFactor', $stage, $login['body']);
            $done = $this->request('POST', '/panel/api/login/totp', $headers, (string) json_encode(['code' => $this->nextCode($email)]), $from);
        }
        Assert::assertSame(200, $done['status'], $done['body']);
        Assert::assertSame('full', self::decode($done['body'])['stage'] ?? null, $done['body']);

        return $done;
    }

    /** A code the server takes for $email next: of a step in its window, after the one used last. */
    private function nextCode(string $email): string
    {
        $secret = $this->totpSecrets[$email] ?? Assert::fail("No TOTP secret for $email.");
        $fixed = $this->fixedClock();
        $now = intdiv($fixed ?? time(), 30);
        // The server stops taking the step before when this one ends, so its code needs time to get there.
        $oldest = $fixed === null && time() % 30 >= 20 ? $now : $now - 1;
        $step = max($oldest, ($this->usedSteps[$email] ?? PHP_INT_MIN) + 1);
        if ($step > $now + 1) {
            Assert::assertNull($fixed, "$email used every code around the server's fixed clock.");
            // Logging in again so soon is rare: wait for the next step.
            time_sleep_until(($step - 1) * 30 + 0.2);
        }
        $this->usedSteps[$email] = $step;

        return self::totp($secret, $step);
    }

    /** The server's clock when a test fixed it: WakeUpHarness's frozen libfaketime clock, or the time it was started with. */
    private function fixedClock(): ?int
    {
        $faked = @file_get_contents("$this->site.clock/clock");
        if (is_string($faked)) {
            return (int) trim($faked);
        }
        $now = $this->serverEnv['LEPORELLO_TEST_NOW'] ?? null;

        return $now === null ? null : (new \DateTimeImmutable($now))->getTimestamp();
    }

    /** RFC 6238 with SHA-1, 30-second steps and six digits, from a base32 secret. */
    private static function totp(string $secret, int $step): string
    {
        $bits = '';
        foreach (str_split(rtrim($secret, '=')) as $char) {
            $bits .= str_pad(decbin((int) strpos('ABCDEFGHIJKLMNOPQRSTUVWXYZ234567', $char)), 5, '0', STR_PAD_LEFT);
        }
        $key = implode('', array_map(static fn (string $byte): string => chr((int) bindec($byte)), str_split(substr($bits, 0, intdiv(strlen($bits), 8) * 8), 8)));
        $hmac = hash_hmac('sha1', pack('J', $step), $key, true);
        $offset = ord($hmac[19]) & 0xf;
        $value = ((ord($hmac[$offset]) & 0x7f) << 24) | (ord($hmac[$offset + 1]) << 16) | (ord($hmac[$offset + 2]) << 8) | ord($hmac[$offset + 3]);

        return str_pad((string) ($value % 1_000_000), 6, '0', STR_PAD_LEFT);
    }

    /** @param array{status: int, headers: array<string, string>, body: string} $response */
    private static function cookieOf(array $response): string
    {
        if (preg_match('/\Aleporello_session=[^;]*/', $response['headers']['set-cookie'] ?? '', $match) !== 1) {
            Assert::fail('The answer sets no session cookie.');
        }

        return $match[0];
    }

    /** @param array<mixed> $body */
    private static function stringAt(array $body, string $key): string
    {
        Assert::assertIsString($body[$key] ?? null, "No $key in the answer.");

        return $body[$key];
    }
}
