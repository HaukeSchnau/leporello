<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Seams 1 and 2: a list that each language has of its own, `Items::make(…)->perLanguage()`. Its English side is
 * one Translation: the whole list, with other items in another order. The fixture's opening hours are the list.
 */
final class PerLanguageListTest extends TestCase
{
    use SecondFactorLogin;
    use FirstAdmin;
    use McpCalls;
    use Webspace {
        setUp as private setUpWebspace;
    }

    private const string PAGE = 'pg_01JFQ9ABSCHN1TTE0000000000';
    private const string FILE = 'content/backstube/page.json';
    private const string LIST = 'inhalt/se_01JFQA0ZTS0000000000000000/zeiten';
    private const string MO_FR = 'it_01JFQA0Z1T0000000000000000';
    private const string SO = 'it_01JFQA0Z2T0000000000000000';
    private const string SAT = 'it_01JFQA0Z3T0000000000000000';
    private const string PHOTO = 'md_01JFQB00000000000000000000';
    private const string FIRST = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z';
    private const string SECOND = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y1A';
    private const string THIRD = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y2B';
    private const string SHARED = "Items::make('zeiten', 'Zeiten')->fields(";
    private const string OWN = "Items::make('zeiten', 'Zeiten')->perLanguage()->fields(";

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->editSchema(self::SHARED, self::OWN);
    }

    public function testTheEnglishPageShowsItsOwnItemsInItsOwnOrder(): void
    {
        $this->publish(self::FIRST, [['title', 'en', null, self::translation('About the bakery', 'Über die Backstube')]]);
        // Both are in the cache before the English list goes live.
        self::assertSame(['Mo–Fr', 'So'], $this->shown('/backstube/'));
        self::assertSame(['Mo–Fr', 'So'], $this->shown('/en/backstube/'), 'Until English has a list of its own, it shows the German one.');

        $this->publish(self::SECOND, [[self::LIST, 'en', null, self::translation($this->english(), $this->german())]]);

        self::assertSame(['Mo–Fr', 'So'], $this->shown('/backstube/'));
        self::assertSame(['Saturdays', 'Mon–Fri'], $this->shown('/en/backstube/'));
        self::assertSame(['/en/backstube/'], $this->hits('Saturdays', 'en'));
        self::assertSame([], $this->hits('Saturdays', 'de'));
        $this->assertCheck([], []);
    }

    public function testAChangedGermanListMakesTheEnglishStaleAndKeepsItOnline(): void
    {
        $german = $this->german();
        $this->publish(self::FIRST, [[self::LIST, 'en', null, self::translation($this->english(), $german)]]);
        $before = $this->read(self::FILE);

        $this->publish(self::SECOND, [[self::LIST, null, $german, [...$german, self::item(self::SAT, 'Sa', '8–12 Uhr')]]]);

        self::assertSame(['Mo–Fr', 'So', 'Sa'], $this->shown('/backstube/'));
        self::assertSame(['Saturdays', 'Mon–Fri'], $this->shown('/en/backstube/'));
        $this->assertCheck([], [['file' => self::FILE, 'page' => self::PAGE, 'lang' => 'en', 'field' => self::LIST]]);

        // "Rückgängig" puts back every byte, and with it the English list is current again.
        $this->publish(self::THIRD, [[self::LIST, null, [...$german, self::item(self::SAT, 'Sa', '8–12 Uhr')], $german]], ['reverts' => self::SECOND]);
        self::assertSame($before, $this->read(self::FILE));
        $this->assertCheck([], []);
    }

    public function testAnEditOfAListAColleagueChangedConflicts(): void
    {
        $this->publish(self::FIRST, [[self::LIST, 'en', null, self::translation($this->english(), $this->german())]]);
        $this->writePending(self::SECOND, [[self::LIST, 'en', null, self::translation([self::item(self::SO, 'Sun', null)], $this->german())]]);

        [$exitCode, $stdout] = $this->leporello(['publish', self::SECOND]);

        self::assertSame(1, $exitCode);
        self::assertSame('conflicted', self::decode($stdout)['result'], $stdout);
        self::assertSame(['Saturdays', 'Mon–Fri'], $this->shown('/en/backstube/'));
    }

    public function testAnItemOfTheEnglishListIsHeldToTheSchemaAtItsOwnPath(): void
    {
        $this->writePending(self::FIRST, [[self::LIST, 'en', null, self::translation([self::item(self::SAT, null, null)], $this->german())]]);

        [$exitCode, $stdout] = $this->leporello(['publish', self::FIRST]);

        self::assertSame(1, $exitCode);
        self::assertSame([['page' => self::PAGE, 'field' => self::LIST . '/' . self::SAT . '/tage', 'lang' => 'en', 'message' => 'is required', 'code' => 'invalidValue']], self::decode($stdout)['problems']);
    }

    /** What a Site's Content holds when its Schema gets the switch: a Translation inside each item. */
    public function testOldTranslationsOfSingleItemsShowUntilEnglishHasItsOwnList(): void
    {
        $this->editSchema(self::OWN, self::SHARED);
        $item = self::LIST . '/' . self::MO_FR . '/tage';
        $this->publish(self::FIRST, [[$item, 'en', null, self::translation('Weekdays', 'Mo–Fr')]]);
        $this->leporello(['build']);
        $this->editSchema(self::SHARED, self::OWN);

        $message = 'has no Translation of its own: each language has its own list zeiten, translated as a whole';
        self::assertSame(['orphaned' => [], 'missing' => [], 'stale' => [], 'orphanedTranslations' => [
            ['schema' => 'sectionTypes/oeffnungszeiten/zeiten', 'message' => $message, 'pages' => [['file' => self::FILE, 'page' => self::PAGE, 'lang' => 'en', 'field' => $item]]],
        ], 'pending' => []], self::decode($this->leporello(['schema:diff'])[1]));
        self::assertSame(['Weekdays', 'So'], $this->shown('/en/backstube/'), 'Nothing a visitor reads is lost.');
        $this->assertCheck([['file' => self::FILE, 'page' => self::PAGE, 'field' => $item, 'lang' => 'en', 'message' => $message]], []);

        // The whole list takes their place, in one Change set, as the panel and an Assistant's Proposal do it.
        $this->connectAssistant('anna@backstube-moewe.test', 'Sauerteig seit 1987');
        self::assertStringContainsString('change nothing', $this->toolError('propose_change', ['note' => 'Keine', 'changes' => [['op' => 'set', 'page' => 'backstube', 'field' => self::LIST, 'lang' => 'en', 'value' => null]]]), 'No list of its own takes no place.');
        $result = $this->tool('propose_change', ['note' => 'Englische Zeiten', 'changes' => [['op' => 'set', 'page' => 'backstube', 'field' => self::LIST, 'lang' => 'en', 'value' => $this->english()]]]);
        $id = self::str($result['id']);
        $file = "$this->site/content/.changes/pending/$id.json";
        file_put_contents($file, str_replace('"status": "proposed"', '"status": "approved"', (string) file_get_contents($file)));
        self::assertSame(0, $this->leporello(['publish', $id])[0]);

        self::assertSame(['Saturdays', 'Mon–Fri'], $this->shown('/en/backstube/'));
        self::assertSame([], $this->hits('Weekdays', 'en'));
        $this->assertCheck([], []);
    }

    public function testTakingBackTheFirstOwnListBringsTheOldTranslationsBack(): void
    {
        $this->editSchema(self::OWN, self::SHARED);
        $item = self::LIST . '/' . self::MO_FR . '/tage';
        $old = self::translation('Weekdays', 'Mo–Fr');
        $this->publish(self::FIRST, [[$item, 'en', null, $old]]);
        $this->editSchema(self::SHARED, self::OWN);
        $own = self::translation($this->english(), $this->german());
        $this->publish(self::SECOND, [[self::LIST, 'en', null, $own], [$item, 'en', $old, null]]);
        self::assertSame(['Saturdays', 'Mon–Fri'], $this->shown('/en/backstube/'));

        $this->publish(self::THIRD, [[self::LIST, 'en', $own, null], [$item, 'en', null, $old]], ['reverts' => self::SECOND]);

        self::assertSame(['Weekdays', 'So'], $this->shown('/en/backstube/'));
    }

    /** As a hand edit or an import may leave them. */
    public function testATranslationOfASingleItemCountsForNothingBesideTheOwnList(): void
    {
        $page = self::decode($this->read(self::FILE));
        $page['translations'] = ['en' => [
            self::LIST => self::translation($this->english(), $this->german()),
            self::LIST . '/' . self::MO_FR . '/tage' => self::translation('Weekdays', 'Mo–Fr'),
        ]];
        file_put_contents("$this->site/" . self::FILE, json_encode($page, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        self::assertSame(['Saturdays', 'Mon–Fri'], $this->shown('/en/backstube/'));
        $this->leporello(['export']);
        self::assertSame([], $this->hits('Weekdays', 'en'));
        self::assertSame(['/en/backstube/'], $this->hits('Saturdays', 'en'));
    }

    public function testWithoutTheSwitchTheOldEnglishListCountsNoMore(): void
    {
        $this->publish(self::FIRST, [['title', 'en', null, self::translation('About the bakery', 'Über die Backstube')], [self::LIST, 'en', null, self::translation($this->english(), $this->german())]]);
        $this->leporello(['build']);
        $this->editSchema(self::OWN, self::SHARED);

        self::assertSame([
            ['schema' => 'sectionTypes/oeffnungszeiten/zeiten', 'message' => 'is not translatable', 'pages' => [['file' => self::FILE, 'page' => self::PAGE, 'lang' => 'en', 'field' => self::LIST]]],
        ], self::decode($this->leporello(['schema:diff'])[1])['orphanedTranslations']);
        $this->assertCheck([['file' => self::FILE, 'page' => self::PAGE, 'field' => self::LIST, 'lang' => 'en', 'message' => 'is not translatable']], []);
        // Otherwise the English items a client translates now would never show.
        $this->publish(self::SECOND, [[self::LIST . '/' . self::MO_FR . '/tage', 'en', null, self::translation('Weekdays', 'Mo–Fr')]]);
        self::assertSame(['Weekdays', 'So'], $this->shown('/en/backstube/'));
        self::assertSame(['/en/backstube/'], $this->hits('Weekdays', 'en'));
        self::assertSame([], $this->hits('Saturdays', 'en'));
    }

    public function testSchemaDiffReadsTheItemsOfTheEnglishListToo(): void
    {
        $this->publish(self::FIRST, [[self::LIST, 'en', null, self::translation([self::item(self::SAT, 'Saturdays', null)], $this->german())]]);
        $this->leporello(['build']);
        $this->editSchema("Text::make('tage', 'Tage')->required(),", "Text::make('wann', 'Wann')->required(),");

        $diff = self::decode($this->leporello(['schema:diff'])[1]);

        $english = ['file' => self::FILE, 'page' => self::PAGE, 'lang' => 'en', 'field' => self::LIST . '/' . self::SAT];
        self::assertContains([...$english, 'field' => "$english[field]/tage"], self::pagesOf($diff['orphaned'] ?? null));
        self::assertContains([...$english, 'field' => "$english[field]/wann"], self::pagesOf($diff['missing'] ?? null));
    }

    /** @return iterable<string, array{bool}> */
    public static function whoStillShowsAPhoto(): iterable
    {
        yield 'the file deleted' => [true];
        yield 'its alt text emptied' => [false];
    }

    #[DataProvider('whoStillShowsAPhoto')]
    public function testAPhotoOnTheEnglishListAloneCountsAsUsed(bool $deleted): void
    {
        $this->editSchema("Text::make('zeit', 'Uhrzeit')", "Image::make('bild', 'Bild')->requireAlt(), Text::make('zeit', 'Uhrzeit')");
        // Nothing else on the Site shows it.
        file_put_contents("$this->site/" . self::FILE, str_replace('"bild": "' . self::PHOTO . '"', '"bild": null', $this->read(self::FILE)));
        $kurs = 'content/termine/brotbackkurs/page.json';
        file_put_contents("$this->site/$kurs", str_replace(self::PHOTO, 'md_01JFQD00000000000000000000', $this->read($kurs)));
        $photo = ['id' => self::SAT, 'fields' => ['tage' => 'Saturdays', 'bild' => self::PHOTO, 'zeit' => null]];
        $alt = self::at(self::decode($this->read('media/' . self::PHOTO . '/media.json')), 'fields', 'alt');
        self::assertIsString($alt);
        $this->publish(self::FIRST, [[self::LIST, 'en', null, self::translation([$photo], $this->german())]]);

        if ($deleted) {
            [$exitCode, $stdout] = $this->leporello(['media:delete', self::PHOTO]);
        } else {
            $this->writePending(self::SECOND, [['alt', null, $alt, null]], [], self::PHOTO);
            [$exitCode, $stdout] = $this->leporello(['publish', self::SECOND]);
        }

        self::assertSame(1, $exitCode, $stdout);
        self::assertStringContainsString(self::LIST . '/' . self::SAT . '/bild', $stdout);
    }

    public function testAnAssistantReadsAndProposesTheWholeEnglishList(): void
    {
        $this->connectAssistant('anna@backstube-moewe.test', 'Sauerteig seit 1987');
        $fields = $this->tool('get_page', ['page' => 'backstube'])['fields'];
        self::assertIsArray($fields);
        $fields = array_column($fields, null, 'path');
        $entry = $fields[self::LIST] ?? null;
        self::assertIsArray($entry);
        self::assertStringContainsString('translatable as a whole', self::str($entry['rules']));
        self::assertSame(['en' => ['state' => 'missing']], $entry['translations']);
        self::assertArrayNotHasKey(self::LIST . '/' . self::MO_FR . '/tage', $fields, 'Nothing inside the list is translated alone.');

        $set = fn (string $field, mixed $value): array => ['note' => 'Englische Zeiten', 'changes' => [['op' => 'set', 'page' => 'backstube', 'field' => $field, 'lang' => 'en', 'value' => $value]]];
        $error = $this->toolError('propose_change', $set(self::LIST . '/' . self::MO_FR . '/tage', 'Mon–Fri'));
        self::assertStringContainsString('has no Translation of its own: each language has its own list zeiten', $error);

        $result = $this->tool('propose_change', $set(self::LIST, [['fields' => ['tage' => 'Saturdays', 'zeit' => '8–12']], self::item(self::MO_FR, 'Mon–Fri', '7–18')]));

        $change = self::at($result, 'changes', 0);
        $id = self::str(self::at($change, 'after', 'value', 0, 'id'));
        self::assertMatchesRegularExpression('/\Ait_[0-9A-Z]{26}\z/', $id, 'The server mints the new item\'s ID.');
        self::assertSame(self::translation([['id' => $id, 'fields' => ['tage' => 'Saturdays', 'zeit' => '8–12']], self::item(self::MO_FR, 'Mon–Fri', '7–18')], $this->german()), self::at($change, 'after'));
        self::assertArrayNotHasKey('translations', self::decode($this->read(self::FILE)), 'Live Content stays as it was.');
    }

    /** @return list<array{id: string, fields: array<string, ?string>}> */
    private function english(): array
    {
        return [self::item(self::SAT, 'Saturdays', '8–12'), self::item(self::MO_FR, 'Mon–Fri', '7–18')];
    }

    /** @return list<mixed> */
    private function german(): array
    {
        $list = self::at(self::decode($this->read(self::FILE)), 'fields', 'inhalt', 1, 'fields', 'zeiten');
        self::assertIsArray($list);

        return array_values($list);
    }

    /** @return array{id: string, fields: array<string, ?string>} */
    private static function item(string $id, ?string $tage, ?string $zeit): array
    {
        return ['id' => $id, 'fields' => ['tage' => $tage, 'zeit' => $zeit]];
    }

    /** @return array{value: mixed, source: string} */
    private static function translation(mixed $value, mixed $german): array
    {
        return ['value' => $value, 'source' => substr(hash('sha256', json_encode(self::sorted($german), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)), 0, 16)];
    }

    private static function sorted(mixed $value): mixed
    {
        if (is_array($value)) {
            array_is_list($value) || ksort($value);
            $value = array_map(self::sorted(...), $value);
        }

        return $value;
    }

    /** @return list<string> the days the opening hours show, in order */
    private function shown(string $path): array
    {
        $page = $this->get($path);
        self::assertSame(200, $page['status'], $page['body']);
        preg_match_all('~<dt[^>]*>([^<]*)</dt>~', $page['body'], $days);

        return $days[1];
    }

    /** @return list<mixed> the URLs `leporello search` finds */
    private function hits(string $word, string $lang): array
    {
        [$exitCode, $stdout] = $this->leporello(['search', '--lang', $lang, $word]);
        self::assertSame(0, $exitCode, $stdout);
        $hits = self::decode($stdout)['hits'];
        self::assertIsArray($hits);

        return array_column($hits, 'url');
    }

    /** @return list<mixed> */
    private static function pagesOf(mixed $groups): array
    {
        self::assertIsArray($groups);

        return array_merge(...array_map(static fn (mixed $pages): array => is_array($pages) ? array_values($pages) : [], array_column($groups, 'pages')));
    }

    /**
     * @param list<mixed> $content
     * @param list<mixed> $stale
     */
    private function assertCheck(array $content, array $stale): void
    {
        $check = self::decode($this->leporello(['check'])[1]);
        self::assertSame([$content, $stale, []], [$check['content'], $check['stale'], $check['drift']]);
    }

    private function editSchema(string $before, string $after): void
    {
        $file = $this->release() . '/site/schema.php';
        $schema = (string) file_get_contents($file);
        self::assertSame(1, substr_count($schema, $before), $before);
        file_put_contents($file, str_replace($before, $after, $schema));
    }

    /**
     * @param list<array{string, ?string, mixed, mixed}> $changes path, lang, before and after
     * @param array<string, string> $extra
     */
    private function publish(string $id, array $changes, array $extra = []): void
    {
        $this->writePending($id, $changes, $extra);
        [$exitCode, $stdout] = $this->leporello(['publish', $id]);
        self::assertSame(0, $exitCode, $stdout);
    }

    /**
     * @param list<array{string, ?string, mixed, mixed}> $changes path, lang, before and after
     * @param array<string, string> $extra
     */
    private function writePending(string $id, array $changes, array $extra = [], string $record = self::PAGE): void
    {
        @mkdir("$this->site/content/.changes/pending");
        file_put_contents("$this->site/content/.changes/pending/$id.json", json_encode(['id' => $id, 'status' => 'approved', 'format' => 2, 'author' => 'user:anna', ...$extra, 'changes' => array_map(
            static fn (array $change): array => ['page' => $record, 'field' => $change[0]] + ($change[1] === null ? [] : ['lang' => $change[1]]) + ['before' => $change[2], 'after' => $change[3]],
            $changes,
        )], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /** The value at $keys inside decoded JSON, each step of which must be there. */
    private static function at(mixed $value, string|int ...$keys): mixed
    {
        foreach ($keys as $key) {
            self::assertIsArray($value);
            self::assertArrayHasKey($key, $value);
            $value = $value[$key];
        }

        return $value;
    }
}
