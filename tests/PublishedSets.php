<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Assert;

/** Change sets by anyone, published from the CLI: what colleagues did before the test looks. Needs FixtureSite. */
trait PublishedSets
{
    private int $sets = 0;

    /**
     * @param list<array{0: string, 1: string, 2: mixed, 3: mixed, 4?: string}> $changes each a record, a field, its value before and after, and its language if any
     * @param array<string, mixed> $more other keys of the set
     */
    private function publishSet(string $author, array $changes, ?string $id = null, array $more = []): string
    {
        $id ??= sprintf('cs_01JFQ0PVB%017d', ++$this->sets);
        @mkdir("$this->site/content/.changes/pending");
        file_put_contents("$this->site/content/.changes/pending/$id.json", json_encode([
            'id' => $id,
            'status' => 'approved',
            'format' => 2,
            'author' => $author,
            ...$more,
            'changes' => array_map(static fn (array $change): array => ['page' => $change[0], 'field' => $change[1]] + (isset($change[4]) ? ['lang' => $change[4]] : []) + ['before' => $change[2], 'after' => $change[3]], $changes),
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        [$exitCode, $stdout] = $this->leporello(['publish', $id]);
        Assert::assertSame(0, $exitCode, $stdout);

        return $id;
    }

    /** A Page or a media record as its file holds it, with objects kept as objects. */
    private function pageAsJson(string $file): \stdClass
    {
        $page = json_decode($this->read($file), flags: JSON_THROW_ON_ERROR);
        Assert::assertInstanceOf(\stdClass::class, $page);

        return $page;
    }
}
