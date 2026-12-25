<?php

declare(strict_types=1);

namespace Leporello\Tests;

/** Change sets that move Pages and change their slugs, published through `leporello publish` in a Webspace test. */
trait RedirectChanges
{
    private const string TERMINE = 'pg_01JFQ9TERM0000000000000000';
    private const string KURS = 'pg_01JFQ9BR0T0000000000000000';

    private int $published = 0;

    /**
     * Publishes the changes as the next Change set and asserts that they went live.
     *
     * @param list<array{string, string, ?string, mixed, mixed}> $changes page, field, lang, before and after
     */
    private function publish(array $changes): void
    {
        $id = sprintf('cs_01JFQ8M3XK7T9V2B5N4R6W%04d', ++$this->published);
        $this->writePending($id, $changes);
        [$exitCode, $stdout] = $this->leporello(['publish', $id]);
        self::assertSame(0, $exitCode, $stdout);
        self::assertSame('live', self::decode($stdout)['result'] ?? null, $stdout);
    }

    /** @return list<array{string, string, ?string, mixed, mixed}> */
    private static function move(string $page, string $from, string $to): array
    {
        return [[$page, '$path', null, $from, $to]];
    }

    /**
     * Termine becomes Events and its Brotbackkurs the Bread baking class, both with their own slug.
     *
     * @return list<array{string, string, ?string, mixed, mixed}>
     */
    private static function translateTermine(): array
    {
        return [
            [self::TERMINE, '$slug', 'en', null, self::translation('events', 'termine')],
            [self::TERMINE, 'title', 'en', null, self::translation('Events', 'Termine')],
            [self::KURS, '$slug', 'en', null, self::translation('bread-class', 'brotbackkurs')],
            [self::KURS, 'title', 'en', null, self::translation('Bread baking class', 'Brotbackkurs')],
        ];
    }

    /** @return array{value: mixed, source: string} */
    private static function translation(mixed $value, string $german): array
    {
        return ['value' => $value, 'source' => substr(hash('sha256', json_encode($german, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)), 0, 16)];
    }

    /** @param list<array{string, string, ?string, mixed, mixed}> $changes page, field, lang, before and after */
    private function writePending(string $id, array $changes): void
    {
        @mkdir("$this->site/content/.changes/pending");
        file_put_contents("$this->site/content/.changes/pending/$id.json", json_encode([
            'id' => $id,
            'status' => 'editing',
            'format' => $this->siteFormat(),
            'author' => 'user:anna',
            'changes' => array_map(static fn (array $change) => ['page' => $change[0], 'field' => $change[1]]
                + ($change[2] === null ? [] : ['lang' => $change[2]])
                + ['before' => $change[3], 'after' => $change[4]], $changes),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }
}
