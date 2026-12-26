<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Assert;

/** A second release on a Webspace, whose Schema keeps the course's subtitle out of the search, and Publishes that a Deploy's switch overtakes. */
trait NextRelease
{
    /** Copies the live release to $name, changes its Schema and points the webspace at it, as a Deploy does. */
    private function switchTo(string $name): void
    {
        self::copyTree($this->release(), "$this->site/releases/$name");
        $schema = "$this->site/releases/$name/site/schema.php";
        $php = str_replace("Text::make('untertitel', 'Untertitel')", "Text::make('untertitel', 'Untertitel')->search(false)", (string) file_get_contents($schema), $count);
        Assert::assertSame(1, $count);
        file_put_contents($schema, $php);
        touch("$this->site/pointers/00000002-$name");
    }

    private function publishTitle(string $page, string $before, string $after): int
    {
        return $this->leporello(['publish', $this->pending($page, 'title', $before, $after)])[0];
    }

    /**
     * Starts a Publish of the live release that sleeps for 3 seconds at the crash point $at.
     *
     * @param bool $waits whether its Change set is applied before it gets there
     * @return resource
     */
    private function startPublish(string $at, string $page, string $field, string $before, string $after, bool $waits = true)
    {
        $id = $this->pending($page, $field, $before, $after);
        $publish = proc_open([PHP_BINARY, dirname(__DIR__) . '/bin/leporello', 'publish', $id], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, $this->site, ['LEPORELLO_TEST_PAUSE_AT' => "$at:3"] + getenv());
        Assert::assertIsResource($publish);
        for ($until = microtime(true) + 10; $waits && is_file("$this->site/content/.changes/pending/$id.json") && microtime(true) < $until; clearstatcache()) {
            usleep(10_000);
        }
        // Until it is asleep: the rest of what it does first takes some hundredths of a second.
        usleep(500_000);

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

    /** @return list<string> the URLs a German search finds */
    private function found(string $query): array
    {
        return array_column($this->search($query)['hits'], 'url');
    }
}
