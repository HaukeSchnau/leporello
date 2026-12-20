<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Assert;

/** A fresh copy of tests/fixtures/site per test, and the `leporello` executable run inside it. */
trait FixtureSite
{
    /**
     * The environment that makes `leporello check` run PHPStan. Without it, check skips PHPStan, which takes
     * most of a check's time, for the tests whose point is not the templates' types.
     */
    protected const array REAL_PHPSTAN = ['LEPORELLO_TEST_PHPSTAN' => 'run'];

    private string $site;

    protected function setUp(): void
    {
        $this->site = sys_get_temp_dir() . '/leporello-test-' . bin2hex(random_bytes(6));
        self::copyTree(__DIR__ . '/fixtures/site', $this->site);
    }

    protected function tearDown(): void
    {
        self::removeTree($this->site);
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $env added to this process's environment
     * @param list<string> $php options for the PHP binary, such as `-d disable_functions=link`
     * @param list<string> $wrapper a command that runs `leporello`, such as a tracer
     * @return array{int, string, string} the exit code, stdout and stderr
     */
    private function leporello(array $arguments, array $env = [], array $php = [], array $wrapper = []): array
    {
        $process = proc_open(
            [...$wrapper, PHP_BINARY, ...$php, dirname(__DIR__) . '/bin/leporello', ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->site,
            $env + ['LEPORELLO_TEST_PHPSTAN' => 'skip'] + getenv(),
        );
        Assert::assertIsResource($process);

        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        Assert::assertIsString($stdout);
        Assert::assertIsString($stderr);

        return [proc_close($process), $stdout, $stderr];
    }

    /** @return array<mixed> */
    private static function decode(string $json): array
    {
        $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        Assert::assertIsArray($decoded);

        return $decoded;
    }

    private function read(string $path): string
    {
        $bytes = file_get_contents($this->site . '/' . $path);
        Assert::assertIsString($bytes, "$path is missing");

        return $bytes;
    }

    private static function copyTree(string $from, string $to): void
    {
        mkdir($to, 0777, true);
        $entries = scandir($from);
        Assert::assertIsArray($entries);
        foreach (array_diff($entries, ['.', '..']) as $entry) {
            is_dir("$from/$entry")
                ? self::copyTree("$from/$entry", "$to/$entry")
                : copy("$from/$entry", "$to/$entry");
        }
    }

    private static function removeTree(string $path): void
    {
        if (!is_dir($path)) {
            unlink($path);

            return;
        }
        $entries = scandir($path);
        Assert::assertIsArray($entries);
        foreach (array_diff($entries, ['.', '..']) as $entry) {
            self::removeTree("$path/$entry");
        }
        rmdir($path);
    }
}
