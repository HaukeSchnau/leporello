<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/** Seam 1: an empty optional Field is stored as `null`, and Publish refuses a required one set to `null`. */
final class EmptyFieldTest extends TestCase
{
    use FixtureSite;

    private const string PAGE = 'pg_01JFQ9BR0T0000000000000000';
    private const string FILE = 'content/termine/brotbackkurs/page.json';
    private const string CLEAR = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z';
    private const string RESTORE = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y1A';

    public function testAnEmptyOptionalSelectStoresNullWithItsKeyKept(): void
    {
        $original = $this->read(self::FILE);
        $this->writePending(self::CLEAR, 'kategorie', 'kurs', null);

        [$exitCode, $stdout] = $this->leporello(['publish', self::CLEAR]);

        self::assertSame(['result' => 'live', 'id' => self::CLEAR, 'seq' => 1], self::decode($stdout));
        self::assertSame(0, $exitCode);
        self::assertSame(
            str_replace('"kategorie": "kurs",', '"kategorie": null,', $original),
            $this->read(self::FILE),
            'only the value changes; the key keeps its place',
        );
        self::assertSame([], self::decode($this->leporello(['check'])[1])['content']);

        $this->writePending(self::RESTORE, 'kategorie', null, 'kurs', ['reverts' => self::CLEAR]);
        $this->leporello(['publish', self::RESTORE]);

        self::assertSame($original, $this->read(self::FILE));
    }

    public function testPublishRefusesARequiredFieldSetToNull(): void
    {
        $original = $this->read(self::FILE);
        $pending = $this->writePending(self::CLEAR, 'title', 'Brotbackkurs', null);

        [$exitCode, $stdout] = $this->leporello(['publish', self::CLEAR]);

        self::assertSame(1, $exitCode);
        self::assertSame([
            'result' => 'invalid',
            'id' => self::CLEAR,
            'problems' => [['page' => self::PAGE, 'field' => 'title', 'message' => 'is required', 'code' => 'invalidValue']],
        ], self::decode($stdout));
        self::assertSame($original, $this->read(self::FILE));
        self::assertSame($pending, $this->read('content/.changes/pending/' . self::CLEAR . '.json'));
        self::assertDirectoryDoesNotExist($this->site . '/content/.changes/log/0000');
    }

    /** @param array<string, string> $extra */
    private function writePending(string $id, string $field, mixed $before, mixed $after, array $extra = []): string
    {
        $json = json_encode([
            'id' => $id,
            'status' => 'editing',
            'format' => 2,
            'author' => 'user:anna',
            ...$extra,
            'changes' => [['page' => self::PAGE, 'field' => $field, 'lang' => 'de', 'before' => $before, 'after' => $after]],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
        @mkdir($this->site . '/content/.changes/pending');
        file_put_contents($this->site . "/content/.changes/pending/$id.json", $json);

        return $json;
    }
}
