<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/** Seam 1: `leporello publish` against the fixture Site. */
final class PublishTest extends TestCase
{
    use FixtureSite;

    private const string PAGE = 'pg_01JFQ9H0ME0000000000000000';
    private const string FIRST = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z';
    private const string SECOND = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y1A';
    private const string OLD_TITLE = 'Backstube Möwe – Brot & Kuchen';
    private const string NEW_TITLE = 'Backstube Möwe – Brot/Kuchen';

    public function testPublishMakesAPendingChangeSetLive(): void
    {
        $this->writePending(self::FIRST, self::OLD_TITLE, self::NEW_TITLE);

        [$exitCode, $stdout, $stderr] = $this->leporello(['publish', self::FIRST]);

        self::assertSame('', $stderr);
        self::assertSame(0, $exitCode);
        self::assertSame(['result' => 'live', 'id' => self::FIRST, 'seq' => 1], self::decode($stdout));

        $entry = self::decode($this->read('content/.changes/log/0000/00000001.json'));
        self::assertSame(['seq', 'id', 'format', 'author', 'createdAt', 'appliedAt', 'note', 'changes'], array_keys($entry));
        self::assertSame(1, $entry['seq']);
        self::assertSame(self::FIRST, $entry['id']);
        self::assertIsString($entry['appliedAt']);
        self::assertMatchesRegularExpression('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ\z/', $entry['appliedAt']);
        self::assertSame(
            [['page' => self::PAGE, 'field' => 'title', 'lang' => 'de', 'before' => self::OLD_TITLE, 'after' => self::NEW_TITLE]],
            $entry['changes'],
        );

        self::assertSame(<<<'JSON'
            {
                "format": 1,
                "id": "pg_01JFQ9H0ME0000000000000000",
                "template": "seite",
                "status": "published",
                "fields": {
                    "title": "Backstube Möwe – Brot/Kuchen"
                }
            }

            JSON, $this->read('content/home/page.json'));

        self::assertFileDoesNotExist($this->site . '/content/.changes/pending/' . self::FIRST . '.json');
        foreach (['lock', 'format.json'] as $file) {
            self::assertFileExists($this->site . "/content/.changes/$file");
        }
        foreach (['pending', 'log', 'tmp'] as $folder) {
            self::assertDirectoryExists($this->site . "/content/.changes/$folder");
        }
        self::assertSame([], array_values(array_diff((array) scandir($this->site . '/content/.changes/tmp'), ['.', '..'])));
    }

    public function testARevertRestoresThePageByteForByte(): void
    {
        $original = $this->read('content/home/page.json');
        $this->writePending(self::FIRST, self::OLD_TITLE, self::NEW_TITLE);
        $this->leporello(['publish', self::FIRST]);
        $this->writePending(self::SECOND, self::NEW_TITLE, self::OLD_TITLE, ['reverts' => self::FIRST]);

        [$exitCode, $stdout] = $this->leporello(['publish', self::SECOND]);

        self::assertSame(0, $exitCode);
        self::assertSame(['result' => 'live', 'id' => self::SECOND, 'seq' => 2], self::decode($stdout));
        self::assertSame($original, $this->read('content/home/page.json'));
        $entry = self::decode($this->read('content/.changes/log/0000/00000002.json'));
        self::assertSame(self::FIRST, $entry['reverts']);
        self::assertArrayNotHasKey('status', $entry);
    }

    public function testPublishingAnIdAlreadyInTheLogAnswersAlready(): void
    {
        $this->writePending(self::FIRST, self::OLD_TITLE, self::NEW_TITLE);
        $this->leporello(['publish', self::FIRST]);
        $page = $this->read('content/home/page.json');

        [$exitCode, $stdout] = $this->leporello(['publish', self::FIRST]);

        self::assertSame(0, $exitCode);
        self::assertSame(['result' => 'already', 'id' => self::FIRST, 'seq' => 1], self::decode($stdout));
        self::assertSame($page, $this->read('content/home/page.json'));
        self::assertFileDoesNotExist($this->site . '/content/.changes/log/0000/00000002.json');
    }

    public function testPublishingAnUnknownIdAnswersMissing(): void
    {
        [$exitCode, $stdout] = $this->leporello(['publish', self::SECOND]);

        self::assertSame(1, $exitCode);
        self::assertSame(['result' => 'missing', 'id' => self::SECOND], self::decode($stdout));
    }

    public function testAStaleBeforeConflictsAndNothingApplies(): void
    {
        $original = $this->read('content/home/page.json');
        $this->writePending(self::FIRST, 'Backstube Möwe', self::NEW_TITLE);

        [$exitCode, $stdout] = $this->leporello(['publish', self::FIRST]);

        $conflicts = [['page' => self::PAGE, 'field' => 'title', 'now' => self::OLD_TITLE]];
        self::assertSame(1, $exitCode);
        self::assertSame(['result' => 'conflicted', 'id' => self::FIRST, 'conflicts' => $conflicts], self::decode($stdout));
        self::assertSame($original, $this->read('content/home/page.json'));
        self::assertDirectoryDoesNotExist($this->site . '/content/.changes/log/0000');
        $pending = self::decode($this->read('content/.changes/pending/' . self::FIRST . '.json'));
        self::assertSame('conflicted', $pending['status']);
        self::assertSame($conflicts, $pending['conflicts']);
    }

    public function testAnIdThatIsNotAChangeSetIdIsRefused(): void
    {
        [$exitCode, $stdout, $stderr] = $this->leporello(['publish', '../../home/page']);

        self::assertSame(2, $exitCode);
        self::assertSame('', $stdout);
        self::assertStringContainsString('not a Change set ID', $stderr);
    }

    /**
     * Written without the lock, as the panel and the MCP server create pending Change sets.
     *
     * @param array<string, string> $extra
     */
    private function writePending(string $id, string $before, string $after, array $extra = []): void
    {
        $changeSet = [
            'id' => $id,
            'status' => 'editing',
            'format' => 1,
            'author' => 'user:anna',
            'createdAt' => '2027-12-18T09:12:00Z',
            ...$extra,
            'note' => 'Titel',
            'changes' => [['page' => self::PAGE, 'field' => 'title', 'lang' => 'de', 'before' => $before, 'after' => $after]],
        ];
        @mkdir($this->site . '/content/.changes/pending');
        file_put_contents(
            $this->site . "/content/.changes/pending/$id.json",
            json_encode($changeSet, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n",
        );
    }
}
