<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Seam 1, invariant 9: the Change log alone replays the Content both ways. Each log entry, replayed
 * as a new Change set through `leporello publish`, must find every `before` and land on the bytes
 * the Site had at that seq.
 */
final class ReplayTest extends TestCase
{
    use FixtureSite {
        tearDown as removeFixture;
    }

    private const string HOME = 'pg_01JFQ9H0ME0000000000000000';
    private const string KONTAKT = 'pg_01JFQ9K0NTAKT0000000000000';
    private const string BACKSTUBE = 'pg_01JFQ9ABSCHN1TTE0000000000';
    private const string TERMINE = 'pg_01JFQ9TERM0000000000000000';
    private const string NEW = 'pg_01JFQ9NEW00000000000000000';
    private const string HERO = 'se_01JFQA0HER0000000000000000';
    private const string HOURS = 'se_01JFQA0ZTS0000000000000000';
    private const string TEXT = 'se_01JFQA0TXT0000000000000000';

    /** @var list<string> Sites this test copied beside the fixture */
    private array $copies = [];

    private int $replayed = 0;

    protected function tearDown(): void
    {
        $this->removeFixture();
        foreach ($this->copies as $copy) {
            self::removeTree($copy);
        }
    }

    public function testTheLogReplaysForwardFromEverySeqAndBackwardToEverySeq(): void
    {
        $states = $this->publishHistory();
        $head = count($states) - 1;
        $entries = $this->logEntries();
        self::assertCount($head, $entries);
        $current = $states[$head];

        // Backward: today's Site with each entry undone by its `before`, from the head down to seq 1.
        $sites = [$head => $this->copy()];
        for ($seq = $head; $seq >= 1; $seq--) {
            $this->replay($entries[$seq - 1], inverse: true, at: "backward past seq $seq");
            self::assertSame($states[$seq - 1], $this->contentTree(), "backward replay past seq $seq differs from the Site at seq " . ($seq - 1));
            $sites[$seq - 1] = $this->copy();
        }

        // Forward: the Site at each seq, reached by backward replay, with every later entry applied by its `after`.
        foreach ($sites as $from => $site) {
            $this->restore($site);
            foreach (array_slice($entries, $from) as $entry) {
                $this->replay($entry, inverse: false, at: "forward from seq $from");
            }
            self::assertSame($current, $this->contentTree(), "forward replay from seq $from differs from today's Site");
        }
    }

    /**
     * Publishes a history that touches every kind of path, one scheduled revert included.
     *
     * @return list<array<string, string|null>> the Content tree before the first seq and after each one
     */
    private function publishHistory(): array
    {
        $order = [self::HERO, self::HOURS, self::TEXT];
        $newPage = (object) ['format' => 1, 'id' => self::NEW, 'template' => 'seite', 'status' => 'draft', 'fields' => (object) ['title' => 'Öffnungszeiten']];
        $history = [
            [['page' => self::HOME, 'field' => 'title', 'lang' => 'de', 'before' => 'Backstube Möwe – Brot & Kuchen', 'after' => 'Backstube Möwe']],
            [
                ['page' => self::BACKSTUBE, 'field' => 'inhalt/' . self::HERO . '/titel', 'before' => 'Brot vom Hafen', 'after' => 'Brot und Kuchen vom Hafen'],
                ['page' => self::BACKSTUBE, 'field' => 'inhalt/$order', 'before' => $order, 'after' => [self::HOURS, self::HERO, self::TEXT]],
                ['page' => self::KONTAKT, 'field' => 'title', 'before' => 'Kontakt', 'after' => 'Anfahrt und Kontakt'],
                ['page' => self::KONTAKT, 'field' => 'title', 'lang' => 'en', 'before' => null, 'after' => ['value' => 'Directions and contact', 'source' => substr(hash('sha256', '"Kontakt"'), 0, 16)]],
            ],
            [
                ['page' => self::NEW, 'field' => '$path', 'before' => null, 'after' => 'termine/oeffnungszeiten'],
                ['page' => self::NEW, 'field' => '$page', 'before' => null, 'after' => $newPage],
            ],
            [['page' => self::TERMINE, 'field' => '$path', 'before' => 'termine', 'after' => 'veranstaltungen']],
            [['page' => self::BACKSTUBE, 'field' => 'inhalt/' . self::HERO . '/$variant', 'before' => 'geteilt', 'after' => 'schlicht']],
        ];

        $states = [$this->contentTree()];
        foreach ($history as $n => $changes) {
            $extra = $n === 1 ? ['revertAt' => '2028-01-02T00:00:00Z'] : [];
            $this->publish(sprintf('cs_01JFQ8%020d', $n), $changes, $extra);
            $states[] = $this->contentTree();
        }
        [, $stdout] = $this->leporello(['publish', 'rv_01JFQ8' . sprintf('%020d', 1)]);
        self::assertSame('live', self::decode($stdout)['result'], 'the scheduled revert did not go live');
        $states[] = $this->contentTree();

        return $states;
    }

    /**
     * @param list<array<string, mixed>|\stdClass> $changes
     * @param array<string, string> $extra
     */
    private function publish(string $id, array $changes, array $extra = [], string $at = ''): void
    {
        $changeSet = ['id' => $id, 'status' => 'approved', 'format' => 1, 'author' => 'user:anna', ...$extra, 'changes' => $changes];
        @mkdir($this->site . '/content/.changes/pending');
        file_put_contents(
            $this->site . "/content/.changes/pending/$id.json",
            json_encode($changeSet, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n",
        );
        [$exitCode, $stdout] = $this->leporello(['publish', $id]);
        self::assertSame(0, $exitCode, "$at $id: $stdout");
    }

    /** Publishes a log entry's changes as a new Change set, as they are or with `before` and `after` swapped. */
    private function replay(\stdClass $entry, bool $inverse, string $at): void
    {
        self::assertIsArray($entry->changes);
        $changes = array_map(
            static function (mixed $change) use ($inverse): \stdClass {
                self::assertInstanceOf(\stdClass::class, $change);
                $change = clone $change;
                if ($inverse) {
                    [$change->before, $change->after] = [$change->after, $change->before];
                }

                return $change;
            },
            array_values($entry->changes),
        );
        $this->publish(sprintf('cs_01JFR0%020d', ++$this->replayed), $changes, at: $at);
    }

    /** @return list<\stdClass> the log entries, oldest first, decoded with objects kept as objects */
    private function logEntries(): array
    {
        $files = glob($this->site . '/content/.changes/log/*/*.json') ?: [];
        sort($files);

        return array_map(static function (string $file): \stdClass {
            $entry = json_decode((string) file_get_contents($file), flags: JSON_THROW_ON_ERROR);
            self::assertInstanceOf(\stdClass::class, $entry);

            return $entry;
        }, $files);
    }

    /**
     * Every folder and file under `content/` except `.changes/`, with the bytes of each file.
     *
     * @return array<string, string|null> relative path => bytes, or null for a folder
     */
    private function contentTree(string $folder = 'content'): array
    {
        $tree = [];
        $names = scandir("$this->site/$folder");
        self::assertIsArray($names);
        foreach (array_diff($names, ['.', '..', '.changes']) as $name) {
            $path = "$folder/$name";
            if (is_dir("$this->site/$path")) {
                $tree[$path] = null;
                $tree += $this->contentTree($path);
            } else {
                $tree[$path] = $this->read($path);
            }
        }
        ksort($tree);

        return $tree;
    }

    private function copy(): string
    {
        $copy = $this->site . '-' . count($this->copies);
        self::copyTree($this->site, $copy);
        $this->copies[] = $copy;

        return $copy;
    }

    private function restore(string $copy): void
    {
        self::removeTree($this->site);
        self::copyTree($copy, $this->site);
    }
}
