<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Seam 2 on a faked clock: a draft no one saved for 90 days is discarded and leaves a record for 30
 * days, which tells its author; other drafts show their age. Approved sets that `due` cannot
 * publish show as warnings.
 */
final class OldDraftsTest extends TestCase
{
    use SecondFactorLogin;
    use FirstAdmin;
    use PanelClient;
    use Webspace {
        setUp as private setUpWebspace;
    }

    private const string KONTAKT = 'pg_01JFQ9K0NTAKT0000000000000';
    private const string SAVED = '2027-01-01T10:00:00Z';

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->createFirstAdmin(self::EMAIL, self::PASSWORD);
        $this->anna = $this->logIn();
    }

    public function testADraftUntouchedFor90DaysIsDiscardedAndLeavesARecordFor30Days(): void
    {
        $this->at(self::SAVED);
        self::assertSame(200, $this->autosave(0, ['title' => 'Brotbackkurs am Hafen'])['status']);
        $kurs = $this->pendingFiles()[0];
        $this->at('2027-03-22T10:00:00Z');
        $kontakt = $this->api('PUT', 'pages/' . self::KONTAKT . '/change-set', ['rev' => 0, 'changes' => [['field' => 'title', 'after' => 'Schreib uns']]]);
        self::assertSame(200, $kontakt['status'], $kontakt['body']);

        $this->at('2027-04-01T09:59:59Z');
        $pages = self::body($this->api('GET', 'pages'));
        self::assertSame(['changes' => 1, 'days' => 89], $this->draftOf($pages, self::KURS), 'One second short of 90 days, the draft stays.');
        self::assertSame(['changes' => 1, 'days' => 9], $this->draftOf($pages, self::KONTAKT));
        self::assertSame([], $pages['discarded']);
        self::assertSame('editing', $this->pending($kurs)['status']);

        $this->at('2027-04-01T10:00:00Z');
        $pages = self::body($this->api('GET', 'pages'));

        self::assertNull($this->draftOf($pages, self::KURS));
        self::assertSame([[
            'id' => substr($kurs, 0, -5),
            'page' => self::KURS,
            'title' => 'Brotbackkurs',
            'changes' => 1,
            'updatedAt' => self::SAVED,
            'discardedAt' => '2027-04-01T10:00:00Z',
            'by' => null,
        ]], $pages['discarded'], 'Its author is told.');
        $record = $this->pending($kurs);
        self::assertSame(['rejected', 'system:discard', '2027-04-01T10:00:00Z'], [$record['status'], $record['rejectedBy'], $record['rejectedAt']]);
        self::assertSame([['page' => self::KURS, 'field' => 'title', 'before' => 'Brotbackkurs', 'after' => 'Brotbackkurs am Hafen']], $record['changes'], 'The record keeps what was discarded.');
        self::assertNull(self::body($this->api('GET', 'pages/' . self::KURS))['changeSet']);
        self::assertSame('Brotbackkurs', $this->live('title'), 'Nothing went live.');
        self::assertSame(['changes' => 1, 'days' => 10], $this->draftOf($pages, self::KONTAKT));

        $fresh = $this->autosave(0, ['raum' => 'Keller']);
        self::assertSame(200, $fresh['status'], 'The editor starts a fresh draft beside the record: ' . $fresh['body']);
        self::assertCount(3, $this->pendingFiles());

        $this->at('2027-05-01T10:00:00Z');
        $pages = self::body($this->api('GET', 'pages'));
        self::assertSame([], $pages['discarded'], 'After 30 days the record is pruned.');
        self::assertNotContains($kurs, $this->pendingFiles());
        self::assertSame(['changes' => 1, 'days' => 30], $this->draftOf($pages, self::KURS));
    }

    public function testADraftThatCreatesAPageIsDiscardedLikeAnyOther(): void
    {
        $this->at(self::SAVED);
        $created = $this->api('POST', 'pages', ['template' => 'termin', 'path' => 'termine/osterbacken', 'fields' => ['title' => 'Osterbacken']]);
        self::assertSame(201, $created['status'], $created['body']);
        $id = self::body($created)['id'];
        self::assertIsString($id);
        $listed = array_values(array_filter(self::pageList(self::body($this->api('GET', 'pages'))), static fn (array $page) => $page['id'] === $id));
        self::assertSame([true, ['changes' => 2, 'days' => 0]], [$listed[0]['created'] ?? null, $listed[0]['draft'] ?? null]);

        $this->at('2027-04-01T10:00:00Z');
        $pages = self::body($this->api('GET', 'pages'));

        self::assertNotContains($id, array_column(self::pageList($pages), 'id'), 'The Page it would create is gone with it.');
        self::assertSame([[$id, 'Osterbacken', 2]], array_map(static fn (mixed $record): array => is_array($record) ? [$record['page'], $record['title'], $record['changes']] : [], self::list($pages['discarded'])));
        self::assertSame(404, $this->api('GET', "pages/$id")['status']);
        self::assertFileDoesNotExist("$this->site/content/termine/osterbacken/page.json");
    }

    /**
     * @param array<mixed> $answer the answer of GET pages
     * @return list<array<mixed>>
     */
    private static function pageList(array $answer): array
    {
        return array_values(array_filter(self::list($answer['pages']), is_array(...)));
    }

    /** @return list<mixed> */
    private static function list(mixed $value): array
    {
        self::assertIsArray($value);

        return array_values($value);
    }

    public function testEverySaveRestartsTheClock(): void
    {
        $this->at(self::SAVED);
        self::assertSame(200, $this->autosave(0, ['title' => 'Brotbackkurs am Hafen'])['status']);
        $this->at('2027-03-01T10:00:00Z');
        $saved = $this->autosave(1, ['title' => 'Brotbackkurs am Deich']);
        self::assertSame(200, $saved['status'], $saved['body']);
        $set = self::body($saved)['changeSet'];
        self::assertIsArray($set);
        self::assertSame(0, $set['days']);

        $this->at('2027-04-01T10:00:00Z');
        $page = self::body($this->api('GET', 'pages/' . self::KURS));

        self::assertIsArray($page['changeSet']);
        self::assertSame(['editing', 31], [$page['changeSet']['status'], $page['changeSet']['days']]);
        self::assertSame('2027-03-01T10:00:00Z', $this->pending($this->pendingFiles()[0])['updatedAt']);
    }

    public function testApprovedSetsThatDueCannotPublishShowAsWarnings(): void
    {
        $this->at('2027-12-24T08:00:00Z');
        $id = 'cs_01JFQC0VERDVE0000000000000';
        file_put_contents("$this->site/content/.changes/pending/$id.json", (string) json_encode([
            'id' => $id, 'status' => 'approved', 'format' => 2, 'author' => 'user:ben', 'publishAt' => '2027-12-24T07:00:00Z',
            'changes' => [['page' => self::KURS, 'field' => 'title', 'before' => 'Brotbackkurs', 'after' => str_repeat('x', 71)]],
        ]));
        [$exitCode, $due] = $this->leporello(['due'], ['LEPORELLO_TEST_NOW' => '2027-12-24T08:00:00Z']);
        self::assertSame(1, $exitCode, $due);
        self::assertStringContainsString('"result": "invalid"', $due);

        $warnings = self::body($this->api('GET', 'warnings'))['warnings'];

        self::assertIsArray($warnings);
        self::assertSame([['overdue', $id, '2027-12-24T07:00:00Z', 'invalid']], array_map(
            static fn (mixed $warning): array => is_array($warning) ? [$warning['code'], $warning['id'], $warning['publishAt'], $warning['reason']] : [],
            $warnings,
        ));
    }

    private function at(string $now): void
    {
        $this->restartServer(['LEPORELLO_TEST_NOW' => $now]);
    }

    /**
     * @param array<mixed> $pages the answer of GET pages
     * @return ?array<mixed>
     */
    private function draftOf(array $pages, string $id): ?array
    {
        self::assertIsArray($pages['pages']);
        foreach ($pages['pages'] as $page) {
            if (is_array($page) && $page['id'] === $id) {
                $draft = $page['draft'] ?? null;
                self::assertTrue($draft === null || is_array($draft));

                return $draft;
            }
        }
        self::fail("No Page $id.");
    }

    /** @return array<mixed> */
    private function pending(string $file): array
    {
        return self::decode($this->read("content/.changes/pending/$file"));
    }
}
