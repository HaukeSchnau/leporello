<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Assert;

/** Publishes from the CLI that stop at a crash point, while the test goes on. For a test that uses FixtureSite. */
trait PausedPublish
{
    /**
     * Starts a Publish that sleeps for 3 seconds at the crash point $at, and waits until it is there.
     *
     * @param array<string, string> $env
     * @return resource
     */
    private function startPublish(string $at, string $page, string $field, string $before, string $after, array $env = [])
    {
        $id = $this->pending($page, $field, $before, $after);
        $trace = "$this->site.$id.trace";
        $env += ['LEPORELLO_TEST_PAUSE_AT' => "$at:3", 'LEPORELLO_TEST_TRACE' => '1'] + getenv();
        $publish = proc_open([PHP_BINARY, dirname(__DIR__) . '/bin/leporello', 'publish', $id], [1 => ['file', '/dev/null', 'w'], 2 => ['file', $trace, 'w']], $pipes, $this->site, $env);
        Assert::assertIsResource($publish);
        for ($until = microtime(true) + 30; preg_match("/^crash point \\d+ $at /m", (string) file_get_contents($trace)) !== 1; usleep(5_000)) {
            Assert::assertTrue(proc_get_status($publish)['running'] && microtime(true) < $until, "The Publish never came to $at: " . file_get_contents($trace));
        }
        unlink($trace);

        return $publish;
    }

    private function pending(string $page, string $field, string $before, string $after): string
    {
        $id = 'cs_01JFZ' . strtoupper(substr(hash('sha256', "$page$field$after"), 0, 21));
        @mkdir("$this->site/content/.changes/pending", 0777, true);
        $change = ['page' => $page, 'field' => $field, 'before' => $before, 'after' => $after] + ($field === 'title' ? ['lang' => 'de'] : []);
        file_put_contents("$this->site/content/.changes/pending/$id.json", json_encode(['id' => $id, 'status' => 'editing', 'format' => 2, 'author' => 'user:anna', 'changes' => [$change]], JSON_THROW_ON_ERROR));

        return $id;
    }
}
