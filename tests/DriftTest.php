<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/** Seam 1: hand edits to page.json show as drift in `leporello check`, and `leporello adopt` records them. */
final class DriftTest extends TestCase
{
    use FixtureSite;

    private const string PAGE = 'pg_01JFQ9H0ME0000000000000000';
    private const string FIRST = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z';
    private const string SECOND = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y1A';
    private const string OLD_TITLE = 'Backstube Möwe – Brot & Kuchen';
    private const string NEW_TITLE = 'Backstube Möwe – Brot/Kuchen';
    private const string HAND_TITLE = 'Backstube Möwe – von Hand';

    public function testCheckIsCleanWithoutHandEdits(): void
    {
        $this->publish(self::FIRST, self::OLD_TITLE, self::NEW_TITLE);

        [$exitCode, $stdout] = $this->leporello(['check'], self::REAL_PHPSTAN);

        self::assertSame(0, $exitCode, $stdout);
        self::assertSame([], self::decode($stdout)['drift']);
    }

    public function testCheckReportsAHandEditAndNamesTheLogEntry(): void
    {
        $this->publish(self::FIRST, self::OLD_TITLE, self::NEW_TITLE);
        $this->editTitleByHand(self::HAND_TITLE);

        [$exitCode, $stdout] = $this->leporello(['check']);

        self::assertSame(1, $exitCode);
        self::assertSame(
            [[
                'path' => 'content/home/page.json',
                'page' => self::PAGE,
                'field' => 'title',
                'lang' => 'de',
                'now' => self::HAND_TITLE,
                'after' => self::NEW_TITLE,
                'seq' => 1,
                'id' => self::FIRST,
            ]],
            self::decode($stdout)['drift'],
        );
    }

    public function testOnlyTheNewestLogEntryForAFieldCounts(): void
    {
        $this->publish(self::FIRST, self::OLD_TITLE, self::NEW_TITLE);
        $this->publish(self::SECOND, self::NEW_TITLE, self::OLD_TITLE);
        $this->editTitleByHand(self::NEW_TITLE);

        [$exitCode, $stdout] = $this->leporello(['check']);

        self::assertSame(1, $exitCode);
        $drift = self::decode($stdout)['drift'];
        self::assertIsArray($drift);
        self::assertCount(1, $drift);
        self::assertIsArray($drift[0]);
        self::assertSame(['now' => self::NEW_TITLE, 'after' => self::OLD_TITLE, 'seq' => 2, 'id' => self::SECOND], array_intersect_key($drift[0], array_flip(['now', 'after', 'seq', 'id'])));
    }

    public function testAdoptRecordsTheDriftAsAChangeSetBySync(): void
    {
        $this->publish(self::FIRST, self::OLD_TITLE, self::NEW_TITLE);
        $this->editTitleByHand(self::HAND_TITLE);
        $page = $this->read('content/home/page.json');

        [$exitCode, $stdout, $stderr] = $this->leporello(['adopt']);

        self::assertSame('', $stderr);
        self::assertSame(0, $exitCode);
        $answer = self::decode($stdout);
        self::assertSame(['result', 'id', 'seq'], array_keys($answer));
        self::assertSame('live', $answer['result']);
        self::assertSame(2, $answer['seq']);
        self::assertIsString($answer['id']);
        self::assertMatchesRegularExpression('/\Acs_[0-9A-HJKMNP-TV-Z]{26}\z/', $answer['id']);

        $entry = self::decode($this->read('content/.changes/log/0000/00000002.json'));
        self::assertSame(['seq', 'id', 'format', 'author', 'appliedAt', 'changes'], array_keys($entry));
        self::assertSame($answer['id'], $entry['id']);
        self::assertSame(1, $entry['format']);
        self::assertSame('sync', $entry['author']);
        self::assertSame(
            [['page' => self::PAGE, 'field' => 'title', 'lang' => 'de', 'before' => self::NEW_TITLE, 'after' => self::HAND_TITLE]],
            $entry['changes'],
        );
        self::assertSame($page, $this->read('content/home/page.json'));
        self::assertSame([], $this->listFolder('content/.changes/pending'));
        self::assertSame([], $this->listFolder('content/.changes/tmp'));

        [$exitCode, $stdout] = $this->leporello(['check']);
        self::assertSame(0, $exitCode);
        self::assertSame([], self::decode($stdout)['drift']);
    }

    public function testAdoptWithoutDriftWritesNothing(): void
    {
        $this->publish(self::FIRST, self::OLD_TITLE, self::NEW_TITLE);
        $before = $this->snapshot();

        [$exitCode, $stdout] = $this->leporello(['adopt']);

        self::assertSame(0, $exitCode);
        self::assertSame(['result' => 'clean'], self::decode($stdout));
        self::assertSame($before, $this->snapshot());
    }

    public function testAFieldEditAfterAPageWasCreatedIsNoDrift(): void
    {
        $created = 'pg_01JFQ9NE000000000000000000';
        $page = ['format' => 1, 'id' => $created, 'template' => 'seite', 'status' => 'draft', 'fields' => ['title' => 'Neu']];
        $this->publishChanges(self::FIRST, [
            ['page' => $created, 'field' => '$path', 'before' => null, 'after' => 'neu'],
            ['page' => $created, 'field' => '$page', 'before' => null, 'after' => $page],
        ]);
        $this->publishChanges(self::SECOND, [['page' => $created, 'field' => 'title', 'lang' => 'de', 'before' => 'Neu', 'after' => 'Ganz neu']]);

        [$exitCode, $stdout] = $this->leporello(['check']);

        self::assertSame([], self::decode($stdout)['drift']);
        self::assertSame(0, $exitCode);
    }

    private function publish(string $id, string $before, string $after): void
    {
        $this->publishChanges($id, [['page' => self::PAGE, 'field' => 'title', 'lang' => 'de', 'before' => $before, 'after' => $after]]);
    }

    /** @param list<array<string, mixed>> $changes */
    private function publishChanges(string $id, array $changes): void
    {
        @mkdir($this->site . '/content/.changes/pending');
        file_put_contents($this->site . "/content/.changes/pending/$id.json", json_encode([
            'id' => $id,
            'status' => 'editing',
            'format' => 1,
            'author' => 'user:anna',
            'changes' => $changes,
        ], JSON_THROW_ON_ERROR));
        [$exitCode, $stdout] = $this->leporello(['publish', $id]);
        self::assertSame(0, $exitCode, $stdout);
    }

    private function editTitleByHand(string $title): void
    {
        $path = $this->site . '/content/home/page.json';
        $page = self::decode($this->read('content/home/page.json'));
        self::assertIsArray($page['fields']);
        $page['fields']['title'] = $title;
        file_put_contents($path, json_encode($page, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n");
    }

    /** @return list<string> */
    private function listFolder(string $path): array
    {
        $files = scandir($this->site . "/$path");
        self::assertIsArray($files);

        return array_values(array_diff($files, ['.', '..']));
    }

    /** @return array<string, string> every file under content/, by path, with its bytes */
    private function snapshot(): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->site . '/content', \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($iterator as $path => $file) {
            self::assertIsString($path);
            $files[$path] = is_dir($path) ? 'dir' : (string) file_get_contents($path);
        }
        ksort($files);

        return $files;
    }
}
