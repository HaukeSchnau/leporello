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
        // What releaseWithoutSteps() of the test before set.
        putenv('LEPORELLO_TEST_MIGRATIONS');
        $this->site = sys_get_temp_dir() . '/leporello-test-' . bin2hex(random_bytes(6));
        self::copyTree(static::siteFixture(), $this->site);
    }

    /** The Site each test gets a copy of. A test class of the starter Site returns `starter/`. */
    protected static function siteFixture(): string
    {
        return __DIR__ . '/fixtures/site';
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
     * @param string $binary the PHP that runs it, such as one built without GD
     * @return array{int, string, string} the exit code, stdout and stderr
     */
    private function leporello(array $arguments, array $env = [], array $php = [], array $wrapper = [], string $binary = PHP_BINARY): array
    {
        $env += ['LEPORELLO_TEST_PHPSTAN' => 'skip'] + getenv();
        if ($binary !== PHP_BINARY) {
            // Nix's PHP finds its extensions here only when the variable is unset, so another PHP
            // would load this one's.
            unset($env['PHP_INI_SCAN_DIR']);
        }
        $process = proc_open(
            [...$wrapper, $binary, ...$php, dirname(__DIR__) . '/bin/leporello', ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->site,
            $env,
        );
        Assert::assertIsResource($process);

        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        Assert::assertIsString($stdout);
        Assert::assertIsString($stderr);

        return [proc_close($process), $stdout, $stderr];
    }

    /**
     * Records the Site lock's mode as the doctor check does on a host where `flock` excludes or not.
     *
     * @param 'flock'|'mkdir' $mode
     */
    private function chooseLock(string $mode): void
    {
        @mkdir("$this->site/storage/doctor", 0777, true);
        file_put_contents("$this->site/storage/doctor/report.json", json_encode(['lock' => $mode], JSON_THROW_ON_ERROR) . "\n");
    }

    /** Takes the fixture's Content back to format 1, for a release that ships steps of its own from there. */
    private function toFormat1(): void
    {
        foreach (['.changes/format', 'home/page', 'backstube/page', 'kontakt/page', 'termine/page', 'termine/brotbackkurs/page'] as $file) {
            $path = "$this->site/content/$file.json";
            file_put_contents($path, str_replace('"format": 2', '"format": 1', (string) file_get_contents($path)));
        }
    }

    /** Runs this test's `leporello` and servers as a release that ships no content format step, on Content at format 1. */
    private function releaseWithoutSteps(): void
    {
        putenv('LEPORELLO_TEST_MIGRATIONS=' . __DIR__ . '/fixtures/migrations/none');
        $this->toFormat1();
    }

    /** The format the Site's Content is at, which every Change set carries. */
    private function siteFormat(): mixed
    {
        return self::decode($this->read('content/.changes/format.json'))['format'];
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
