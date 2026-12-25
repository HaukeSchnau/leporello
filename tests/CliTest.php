<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/** Seam 1: runs the `leporello` executable as a process and reads what it prints. */
final class CliTest extends TestCase
{
    public function testVersionPrintsTheVersion(): void
    {
        [$exitCode, $stdout, $stderr] = self::leporello(['--version']);

        self::assertSame(0, $exitCode);
        self::assertMatchesRegularExpression('/\Aleporello \d+\.\d+\.\d+\n\z/', $stdout);
        self::assertSame('', $stderr);
    }

    public function testAnUnknownCommandPrintsUsageAndFails(): void
    {
        [$exitCode, $stdout, $stderr] = self::leporello(['frobnicate']);

        self::assertSame(2, $exitCode);
        self::assertSame('', $stdout);
        self::assertStringStartsWith('Usage: leporello', $stderr);
    }

    public function testNoCommandPrintsUsageAlone(): void
    {
        [$exitCode, , $stderr] = self::leporello([]);

        self::assertSame(2, $exitCode);
        self::assertStringStartsWith('Usage: leporello', $stderr);
    }

    /**
     * @param list<string> $arguments
     * @return array{int, string, string} the exit code, stdout and stderr
     */
    private static function leporello(array $arguments): array
    {
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/bin/leporello', ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);

        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        self::assertIsString($stdout);
        self::assertIsString($stderr);

        return [proc_close($process), $stdout, $stderr];
    }
}
