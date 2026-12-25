<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Seam 1: Sections, lists and Embeds through `leporello check` and `leporello publish`. */
final class SectionsTest extends TestCase
{
    use FixtureSite;

    private const string BAD = 'pg_01JFQ9BAD00000000000000000';
    private const string FILE = 'content/kaputt/page.json';
    private const string PAGE = 'pg_01JFQ9ABSCHN1TTE0000000000';
    private const string PAGE_FILE = 'content/backstube/page.json';
    private const string HER = 'se_01JFQA0HER0000000000000000';
    private const string ZTS = 'se_01JFQA0ZTS0000000000000000';
    private const string TXT = 'se_01JFQA0TXT0000000000000000';
    private const string NEW = 'se_01JFQA0NEW0000000000000000';
    private const string FIRST = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z';
    private const string SECOND = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y1A';

    public function testCheckNamesEachBadSectionListItemAndEmbedByItsPath(): void
    {
        $se = static fn (int $n) => sprintf('se_01JFQB%020d', $n);
        $it = 'it_01JFQB00000000000000000001';
        $em = 'em_01JFQB00000000000000000001';
        $hinweis = static fn (?string $id, ?string $text) => ['type' => 'embed', 'attrs' => ['id' => $id, 'type' => 'hinweis', 'fields' => ['text' => $text, 'ziel' => null]]];
        $this->writePage(self::FILE, self::BAD, [
            'title' => 'Kaputt',
            'inhalt' => [
                ['id' => $se(1), 'type' => 'hero', 'variant' => 'breit', 'tone' => 'hell', 'fields' => ['titel' => 'Hallo', 'bild' => null]],
                ['id' => $se(2), 'type' => 'text', 'variant' => 'normal', 'tone' => 'dunkel', 'fields' => ['text' => ['type' => 'doc', 'content' => [
                    $hinweis($em, null),
                    $hinweis($em, 'Noch einmal'),
                    $hinweis(null, 'Ohne ID'),
                ]]]],
                ['id' => $se(3), 'type' => 'zitat', 'variant' => 'gross', 'tone' => 'hell', 'fields' => ['text' => 'Gut!']],
                ['type' => 'hero', 'variant' => 'geteilt', 'tone' => 'hell', 'fields' => ['titel' => 'Ohne ID', 'bild' => null]],
                ['id' => $se(1), 'type' => 'hero', 'variant' => 'geteilt', 'tone' => 'hell', 'fields' => ['titel' => 'Doppelt', 'bild' => null]],
                ['id' => $se(6), 'type' => 'oeffnungszeiten', 'variant' => 'tabelle', 'tone' => 'hell', 'fields' => ['titel' => null, 'zeiten' => [
                    ['id' => $it, 'fields' => ['tage' => null, 'zeit' => '7–18 Uhr']],
                    ['fields' => ['tage' => 'Sa', 'zeit' => null]],
                    ['id' => $it, 'fields' => ['tage' => 'So', 'zeit' => null]],
                ]]],
            ],
        ]);

        [$exitCode, $stdout, $stderr] = $this->leporello(['check']);

        self::assertSame('', $stderr);
        self::assertSame(1, $exitCode);
        self::assertSame([
            $this->problem('inhalt', '[3]: a Section needs an id, se_ and a ULID, got null'),
            $this->problem("inhalt/{$se(1)}", 'is the ID of two Sections; each needs its own'),
            $this->problem("inhalt/{$se(1)}/\$variant", 'the Section type hero has no Variant "breit"; Variants: geteilt, schlicht'),
            $this->problem("inhalt/{$se(2)}/\$tone", 'the Section type text does not accept the Tone "dunkel"; Tones: hell'),
            $this->problem("inhalt/{$se(2)}/text/$em/text", 'is required'),
            $this->problem("inhalt/{$se(2)}/text/$em", 'is the ID of two Embeds; each needs its own'),
            $this->problem("inhalt/{$se(2)}/text", 'content[2]: an Embed needs an id, em_ and a ULID, got null'),
            $this->problem("inhalt/{$se(3)}", '"zitat" is not allowed in inhalt; allowed: hero, oeffnungszeiten, text'),
            $this->problem("inhalt/{$se(6)}/zeiten", '[1]: a list item needs an id, it_ and a ULID, got null'),
            $this->problem("inhalt/{$se(6)}/zeiten/$it", 'is the ID of two list items; each needs its own'),
            $this->problem("inhalt/{$se(6)}/zeiten/$it/tage", 'is required'),
        ], self::decode($stdout)['content']);
    }

    /** @return iterable<string, array{list<array{string, mixed, mixed}>, list<string>}> each change as path, before and after, and the Sections it leaves */
    public static function sectionChanges(): iterable
    {
        $new = ['id' => self::NEW, 'type' => 'hero', 'variant' => 'schlicht', 'tone' => 'hell', 'fields' => ['titel' => 'Neu im Laden', 'bild' => null]];
        yield 'add a Section, placed by the order listed before it' => [
            [
                ['inhalt/$order', [self::HER, self::ZTS, self::TXT], [self::HER, self::NEW, self::ZTS, self::TXT]],
                ['inhalt/' . self::NEW, null, $new],
            ],
            ['HER hero geteilt dunkel Brot vom Hafen', 'NEW hero schlicht hell Neu im Laden', 'ZTS oeffnungszeiten tabelle hell Öffnungszeiten', 'TXT text normal hell'],
        ];
        yield 'reorder the Sections' => [
            [['inhalt/$order', [self::HER, self::ZTS, self::TXT], [self::TXT, self::HER, self::ZTS]]],
            ['TXT text normal hell', 'HER hero geteilt dunkel Brot vom Hafen', 'ZTS oeffnungszeiten tabelle hell Öffnungszeiten'],
        ];
        yield 'switch the Variant and the Tone' => [
            [
                ['inhalt/' . self::HER . '/$variant', 'geteilt', 'schlicht'],
                ['inhalt/' . self::HER . '/$tone', 'dunkel', 'hell'],
            ],
            ['HER hero schlicht hell Brot vom Hafen', 'ZTS oeffnungszeiten tabelle hell Öffnungszeiten', 'TXT text normal hell'],
        ];
        yield 'edit a Field inside a Section' => [
            [['inhalt/' . self::HER . '/titel', 'Brot vom Hafen', 'Frisches Brot']],
            ['HER hero geteilt dunkel Frisches Brot', 'ZTS oeffnungszeiten tabelle hell Öffnungszeiten', 'TXT text normal hell'],
        ];
    }

    /**
     * @param list<array{string, mixed, mixed}> $changes
     * @param list<string> $sections
     */
    #[DataProvider('sectionChanges')]
    public function testASectionChangePublishesAndRevertsToIdenticalFiles(array $changes, array $sections): void
    {
        $original = $this->read(self::PAGE_FILE);
        $this->writePending(self::FIRST, $changes);

        [$exitCode, $stdout, $stderr] = $this->leporello(['publish', self::FIRST]);

        self::assertSame('', $stderr);
        self::assertSame(['result' => 'live', 'id' => self::FIRST, 'seq' => 1], self::decode($stdout));
        self::assertSame(0, $exitCode);
        self::assertSame($sections, $this->sections());
        $this->assertCheckIsClean();

        $this->writePending(self::SECOND, array_map(static fn (array $change) => [$change[0], $change[2], $change[1]], $changes), ['reverts' => self::FIRST]);
        [$exitCode, $stdout] = $this->leporello(['publish', self::SECOND]);

        self::assertSame(['result' => 'live', 'id' => self::SECOND, 'seq' => 2], self::decode($stdout));
        self::assertSame(0, $exitCode);
        self::assertSame($original, $this->read(self::PAGE_FILE));
        $this->assertCheckIsClean();
    }

    public function testMovingOneSectionAndEditingAnotherFromTheSameHeadBothPublish(): void
    {
        $this->writePending(self::FIRST, [['inhalt/$order', [self::HER, self::ZTS, self::TXT], [self::ZTS, self::HER, self::TXT]]]);
        $this->writePending(self::SECOND, [['inhalt/' . self::ZTS . '/titel', 'Öffnungszeiten', 'Wann wir backen']]);

        [, $first] = $this->leporello(['publish', self::FIRST]);
        [, $second] = $this->leporello(['publish', self::SECOND]);

        self::assertSame(['result' => 'live', 'id' => self::FIRST, 'seq' => 1], self::decode($first));
        self::assertSame(['result' => 'live', 'id' => self::SECOND, 'seq' => 2], self::decode($second));
        self::assertSame(['ZTS oeffnungszeiten tabelle hell Wann wir backen', 'HER hero geteilt dunkel Brot vom Hafen', 'TXT text normal hell'], $this->sections());
        $this->assertCheckIsClean();
    }

    public function testAListRoundTripsWithItsItemIdsKept(): void
    {
        $original = $this->read(self::PAGE_FILE);
        $before = $this->zeiten();
        $after = [
            ['id' => 'it_01JFQA0Z2T0000000000000000', 'fields' => ['tage' => 'So', 'zeit' => '8–11 Uhr']],
            ['id' => 'it_01JFQA0Z1T0000000000000000', 'fields' => ['tage' => 'Mo–Fr', 'zeit' => '7–18 Uhr']],
            ['id' => 'it_01JFQA0Z3T0000000000000000', 'fields' => ['tage' => 'Sa', 'zeit' => '7–14 Uhr']],
        ];
        $this->writePending(self::FIRST, [['inhalt/' . self::ZTS . '/zeiten', $before, $after]]);

        [$exitCode] = $this->leporello(['publish', self::FIRST]);

        self::assertSame(0, $exitCode);
        self::assertSame($after, $this->zeiten());
        $this->assertCheckIsClean();

        $this->writePending(self::SECOND, [['inhalt/' . self::ZTS . '/zeiten', $after, $before]], ['reverts' => self::FIRST]);
        $this->leporello(['publish', self::SECOND]);

        self::assertSame($original, $this->read(self::PAGE_FILE));
    }

    public function testRemovingASectionSupersedesEarlierEditsInsideIt(): void
    {
        $this->writePending(self::FIRST, [['inhalt/' . self::HER . '/titel', 'Brot vom Hafen', 'Frisches Brot']]);
        $this->leporello(['publish', self::FIRST]);
        $this->writePending(self::SECOND, [['inhalt/' . self::HER, $this->section(self::HER), null]]);

        [$exitCode, $stdout] = $this->leporello(['publish', self::SECOND]);

        self::assertSame(['result' => 'live', 'id' => self::SECOND, 'seq' => 2], self::decode($stdout));
        self::assertSame(0, $exitCode);
        self::assertSame(['ZTS oeffnungszeiten tabelle hell Öffnungszeiten', 'TXT text normal hell'], $this->sections());
        $this->assertCheckIsClean();
    }

    public function testLaterChangesInsideALoggedPathAreNoDrift(): void
    {
        $third = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y2B';
        $new = ['id' => self::NEW, 'type' => 'hero', 'variant' => 'schlicht', 'tone' => 'hell', 'fields' => ['titel' => 'Neu', 'bild' => null]];
        $this->writePending(self::FIRST, [['inhalt/$order', [self::HER, self::ZTS, self::TXT], [self::TXT, self::ZTS, self::HER]]]);
        $this->leporello(['publish', self::FIRST]);
        $this->writePending(self::SECOND, [['inhalt/' . self::NEW, null, $new]]);
        $this->leporello(['publish', self::SECOND]);
        $this->writePending($third, [['inhalt/' . self::NEW . '/titel', 'Neu', 'Neu im Laden']]);

        [$exitCode] = $this->leporello(['publish', $third]);

        self::assertSame(0, $exitCode);
        self::assertSame(['TXT text normal hell', 'ZTS oeffnungszeiten tabelle hell Öffnungszeiten', 'HER hero geteilt dunkel Brot vom Hafen', 'NEW hero schlicht hell Neu im Laden'], $this->sections());
        $this->assertCheckIsClean();
    }

    public function testCheckReportsAHandEditInsideASectionAsDrift(): void
    {
        $this->writePending(self::FIRST, [['inhalt/' . self::HER . '/titel', 'Brot vom Hafen', 'Frisches Brot']]);
        $this->leporello(['publish', self::FIRST]);
        file_put_contents($this->site . '/' . self::PAGE_FILE, str_replace('"Frisches Brot"', '"Brot von Hand"', $this->read(self::PAGE_FILE)));

        [$exitCode, $stdout] = $this->leporello(['check']);

        self::assertSame(1, $exitCode);
        self::assertSame([[
            'path' => self::PAGE_FILE,
            'page' => self::PAGE,
            'field' => 'inhalt/' . self::HER . '/titel',
            'lang' => 'de',
            'now' => 'Brot von Hand',
            'after' => 'Frisches Brot',
            'seq' => 1,
            'id' => self::FIRST,
        ]], self::decode($stdout)['drift']);
    }

    public function testPublishRefusesASectionChangeAndNamesEveryProblemByItsPath(): void
    {
        $original = $this->read(self::PAGE_FILE);
        $zeiten = $this->zeiten();
        $item = 'it_01JFQA0Z3T0000000000000000';
        $this->writePending(self::FIRST, [
            ['inhalt/' . self::HER . '/$variant', 'geteilt', 'breit'],
            ['inhalt/$order', [self::HER, self::ZTS, self::TXT], [self::HER, self::TXT]],
            ['inhalt/' . self::ZTS . '/zeiten', $zeiten, [['id' => $item, 'fields' => ['tage' => null, 'zeit' => '9 Uhr']]]],
        ]);

        [$exitCode, $stdout] = $this->leporello(['publish', self::FIRST]);

        self::assertSame(1, $exitCode);
        self::assertSame(['result' => 'invalid', 'id' => self::FIRST, 'problems' => [
            ['page' => self::PAGE, 'field' => 'inhalt/$order', 'message' => 'must list each Section of inhalt once; missing ' . self::ZTS, 'code' => 'invalidValue'],
            ['page' => self::PAGE, 'field' => 'inhalt/' . self::HER . '/$variant', 'message' => 'the Section type hero has no Variant "breit"; Variants: geteilt, schlicht', 'code' => 'invalidValue'],
            ['page' => self::PAGE, 'field' => 'inhalt/' . self::ZTS . "/zeiten/$item/tage", 'message' => 'is required', 'code' => 'invalidValue'],
        ]], self::decode($stdout));
        self::assertSame($original, $this->read(self::PAGE_FILE));
    }

    public function testAnEditInsideASectionThatIsGoneConflicts(): void
    {
        $this->writePending(self::FIRST, [['inhalt/' . self::NEW . '/titel', null, 'Neu']]);

        [$exitCode, $stdout] = $this->leporello(['publish', self::FIRST]);

        self::assertSame(1, $exitCode);
        self::assertSame(
            ['result' => 'conflicted', 'id' => self::FIRST, 'conflicts' => [['page' => self::PAGE, 'field' => 'inhalt/' . self::NEW . '/titel', 'now' => null]]],
            self::decode($stdout),
        );
    }

    private function assertCheckIsClean(): void
    {
        [$exitCode, $stdout] = $this->leporello(['check']);
        self::assertSame(['config' => [], 'schema' => [], 'phpstan' => [], 'content' => [], 'drift' => [], 'render' => [], 'clockReads' => [], 'pending' => [], 'stale' => []], self::decode($stdout));
        self::assertSame(0, $exitCode);
    }

    /** @return list<string> each Section of the fixture Page as its ID's middle, type, Variant, Tone and titel */
    private function sections(): array
    {
        $summary = [];
        foreach ($this->inhalt() as $id => $section) {
            $fields = $section['fields'] ?? null;
            self::assertIsArray($fields);
            $titel = $fields['titel'] ?? '';
            self::assertIsString($titel);
            $summary[] = trim(sprintf('%s %s %s %s %s', substr($id, 10, 3), self::string($section['type']), self::string($section['variant']), self::string($section['tone']), $titel));
        }

        return $summary;
    }

    /** @return array<mixed> */
    private function section(string $id): array
    {
        return $this->inhalt()[$id] ?? self::fail("No Section $id");
    }

    private function zeiten(): mixed
    {
        $fields = $this->section(self::ZTS)['fields'];
        self::assertIsArray($fields);

        return $fields['zeiten'];
    }

    /** @return array<string, array<mixed>> each Section of the fixture Page by ID, in order */
    private function inhalt(): array
    {
        $fields = self::decode($this->read(self::PAGE_FILE))['fields'];
        self::assertIsArray($fields);
        $inhalt = $fields['inhalt'];
        self::assertIsArray($inhalt);
        $byId = [];
        foreach ($inhalt as $section) {
            self::assertIsArray($section);
            $byId[self::string($section['id'])] = $section;
        }

        return $byId;
    }

    private static function string(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }

    /**
     * Written without the lock, as the panel and the MCP server create pending Change sets.
     *
     * @param list<array{string, mixed, mixed}> $changes path, before and after
     * @param array<string, string> $extra
     */
    private function writePending(string $id, array $changes, array $extra = []): void
    {
        @mkdir($this->site . '/content/.changes/pending');
        file_put_contents($this->site . "/content/.changes/pending/$id.json", json_encode([
            'id' => $id,
            'status' => 'editing',
            'format' => 2,
            'author' => 'user:anna',
            ...$extra,
            'changes' => array_map(static fn (array $change) => ['page' => self::PAGE, 'field' => $change[0], 'lang' => 'de', 'before' => $change[1], 'after' => $change[2]], $changes),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
    }

    /** @param array<string, mixed> $fields */
    private function writePage(string $file, string $id, array $fields): void
    {
        mkdir(dirname($this->site . '/' . $file), 0777, true);
        file_put_contents($this->site . '/' . $file, json_encode(
            ['format' => 2, 'id' => $id, 'template' => 'abschnitte', 'status' => 'listed', 'fields' => $fields],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        ) . "\n");
    }

    /** @return array{file: string, page: string, field: string, message: string} */
    private function problem(string $field, string $message): array
    {
        return ['file' => self::FILE, 'page' => self::BAD, 'field' => $field, 'message' => $message];
    }
}
