<?php

declare(strict_types=1);

namespace Leporello;

/**
 * Knobs that the seam-1 tests turn through the environment, so a crash or a clock can be set from
 * outside the `leporello` process. A real Site never sets these variables.
 *
 * - `LEPORELLO_TEST_NOW`: the time every write records, such as `appliedAt`.
 * - `LEPORELLO_TEST_CRASH_AT=<n>`: the process kills itself with SIGKILL at the n-th crash point it passes.
 * - `LEPORELLO_TEST_TRACE`: print `crash point <n> <name> <monotonic ns>` to stderr at each one.
 * - `LEPORELLO_TEST_PAUSE_AT=<name>:<seconds>`: the process sleeps at the first crash point called <name>, so another
 *   process can act in the middle of a Publish.
 * - `LEPORELLO_TEST_MIGRATIONS=<folder>`: the content format steps the release ships, in place of its own.
 * - `LEPORELLO_TEST_PHPSTAN=skip`: `leporello check` reports no PHPStan problems without running PHPStan.
 * - `LEPORELLO_TEST_OUTBOUND_ADDRESS=<host:port>`: where every outbound HTTPS connection goes, whatever host it is for; TLS still verifies the host.
 * - `LEPORELLO_TEST_OUTBOUND_CA=<file>`: the certificate outbound HTTPS trusts, in place of the system's.
 * - `LEPORELLO_TEST_SMTP_CA`: the certificate the Site trusts for its SMTP mailbox, in place of the system's.
 * - `LEPORELLO_TEST_SITE_ADDRESS=<host:port>`: where a Deploy reaches the Site, over plain HTTP with the Site's host
 *   in `Host`, in place of HTTPS to the host.
 */
final class TestHooks
{
    private static int $passed = 0;

    private static bool $paused = false;

    public static function now(): string
    {
        return getenv('LEPORELLO_TEST_NOW') ?: gmdate('Y-m-d\TH:i:s\Z');
    }

    /** The folder of content format steps a test release ships, if a test set one. */
    public static function migrations(): ?string
    {
        return getenv('LEPORELLO_TEST_MIGRATIONS') ?: null;
    }

    /** now() as a Unix time. */
    public static function time(): int
    {
        return (new \DateTimeImmutable(self::now()))->getTimestamp();
    }

    public static function outboundAddress(): ?string
    {
        return getenv('LEPORELLO_TEST_OUTBOUND_ADDRESS') ?: null;
    }

    public static function outboundCa(): ?string
    {
        return getenv('LEPORELLO_TEST_OUTBOUND_CA') ?: null;
    }

    public static function smtpCa(): ?string
    {
        return getenv('LEPORELLO_TEST_SMTP_CA') ?: null;
    }

    public static function siteAddress(): ?string
    {
        return getenv('LEPORELLO_TEST_SITE_ADDRESS') ?: null;
    }

    public static function skipsPhpstan(): bool
    {
        return getenv('LEPORELLO_TEST_PHPSTAN') === 'skip';
    }

    /** A moment where a crash leaves the files in a state that recovery must handle. */
    public static function crashPoint(string $name): void
    {
        $passed = ++self::$passed;
        if (getenv('LEPORELLO_TEST_TRACE') !== false) {
            file_put_contents('php://stderr', sprintf("crash point %d %s %d\n", $passed, $name, hrtime(true)));
        }
        if ((int) getenv('LEPORELLO_TEST_CRASH_AT') === $passed) {
            posix_kill(posix_getpid(), 9);
        }
        $pause = (string) getenv('LEPORELLO_TEST_PAUSE_AT');
        if (!self::$paused && str_starts_with($pause, "$name:")) {
            self::$paused = true;
            usleep((int) ((float) substr($pause, strlen($name) + 1) * 1_000_000));
        }
    }
}
