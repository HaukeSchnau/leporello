<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Seam 1: Translations through `leporello publish` and `leporello check`. */
final class TranslationsTest extends TestCase
{
    use FixtureSite;

    private const string PAGE = 'pg_01JFQ9ABSCHN1TTE0000000000';
    private const string PAGE_FILE = 'content/backstube/page.json';
    private const string KURS = 'pg_01JFQ9BR0T0000000000000000';
    private const string KURS_FILE = 'content/termine/brotbackkurs/page.json';
    private const string HER = 'se_01JFQA0HER0000000000000000';
    private const string ZTS = 'se_01JFQA0ZTS0000000000000000';
    private const string MO_FR = 'it_01JFQA0Z1T0000000000000000';
    private const string SO = 'it_01JFQA0Z2T0000000000000000';
    private const string FIRST = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z';
    private const string SECOND = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y1A';

    /** @return iterable<string, array{string, string, string}> a Field path, its German value and the new German value */
    public static function sourceFields(): iterable
    {
        yield 'a top-level Field' => ['title', 'Über die Backstube', 'Über uns'];
        yield 'a Field inside a Section' => ['inhalt/' . self::HER . '/titel', 'Brot vom Hafen', 'Frisches Brot'];
    }

    #[DataProvider('sourceFields')]
    public function testChangingTheGermanAndTheEnglishTogetherLeavesTheEnglishCurrent(string $field, string $german, string $newGerman): void
    {
        // The author hashed the German it saw, as the MCP spike did. Publish hashes what this set publishes.
        $english = ['value' => 'About us', 'source' => self::source($german)];
        $this->writePending(self::FIRST, [
            [self::PAGE, $field, 'de', $german, $newGerman],
            [self::PAGE, $field, 'en', null, $english],
        ]);

        [$exitCode, $stdout, $stderr] = $this->leporello(['publish', self::FIRST]);

        self::assertSame('', $stderr);
        self::assertSame(['result' => 'live', 'id' => self::FIRST, 'seq' => 1], self::decode($stdout));
        self::assertSame(0, $exitCode);
        $current = ['value' => 'About us', 'source' => self::source($newGerman)];
        self::assertSame([$field => $current], $this->translations(self::PAGE_FILE)['en']);
        $changes = self::decode($this->read('content/.changes/log/0000/00000001.json'))['changes'];
        self::assertIsArray($changes);
        self::assertSame(['page' => self::PAGE, 'field' => $field, 'lang' => 'en', 'before' => null, 'after' => $current], $changes[1]);
        $this->assertCheckIsClean();
    }

    public function testAPageCreatedWithItsTranslationsHasThemCurrent(): void
    {
        $new = 'pg_01JFQ9NEW00000000000000000';
        $page = [
            'format' => 1, 'id' => $new, 'template' => 'seite', 'status' => 'draft',
            'fields' => ['title' => 'Öffnungszeiten'],
            'translations' => ['en' => ['title' => ['value' => 'Opening hours', 'source' => self::source('Zeiten')]]],
        ];
        $this->writePending(self::FIRST, [[$new, '$path', null, null, 'oeffnungszeiten'], [$new, '$page', null, null, $page]]);

        [$exitCode, $stdout] = $this->leporello(['publish', self::FIRST]);

        self::assertSame(0, $exitCode, $stdout);
        self::assertSame(
            ['en' => ['title' => ['value' => 'Opening hours', 'source' => self::source('Öffnungszeiten')]]],
            $this->translations('content/oeffnungszeiten/page.json'),
        );
        $this->assertCheckIsClean();
    }

    public function testATranslationPublishesAndRevertsToIdenticalFiles(): void
    {
        $original = $this->read(self::PAGE_FILE);
        $english = ['value' => 'About the bakery', 'source' => self::source('Über die Backstube')];
        $this->writePending(self::FIRST, [[self::PAGE, 'title', 'en', null, $english]]);

        [$exitCode] = $this->leporello(['publish', self::FIRST]);

        self::assertSame(0, $exitCode);
        self::assertSame(['en' => ['title' => $english]], $this->translations(self::PAGE_FILE));
        $this->assertCheckIsClean();

        $this->writePending(self::SECOND, [[self::PAGE, 'title', 'en', $english, null]], ['reverts' => self::FIRST]);
        [$exitCode] = $this->leporello(['publish', self::SECOND]);

        self::assertSame(0, $exitCode);
        self::assertSame($original, $this->read(self::PAGE_FILE));
        $this->assertCheckIsClean();
    }

    public function testTheScheduledRevertOfAGermanAndEnglishChangeRestoresTheStaleEnglishByteForByte(): void
    {
        // Stale before the set: a revert that hashed the German again would make it current.
        $stale = ['value' => 'About the bakehouse', 'source' => self::source('Die Backstube')];
        $this->writeTranslations(self::PAGE_FILE, ['en' => ['title' => $stale]]);
        $original = $this->read(self::PAGE_FILE);
        $this->writePending(self::FIRST, [
            [self::PAGE, 'title', 'de', 'Über die Backstube', 'Über uns'],
            [self::PAGE, 'title', 'en', $stale, ['value' => 'About us', 'source' => $stale['source']]],
        ], ['revertAt' => '2028-01-02T00:00:00Z']);
        $this->leporello(['publish', self::FIRST]);
        self::assertSame(['en' => ['title' => ['value' => 'About us', 'source' => self::source('Über uns')]]], $this->translations(self::PAGE_FILE));

        [$exitCode, $stdout] = $this->leporello(['due'], ['LEPORELLO_TEST_NOW' => '2028-01-02T00:00:00Z']);

        $revert = ['result' => 'live', 'id' => 'rv_' . substr(self::FIRST, 3), 'seq' => 2];
        self::assertSame(['applied' => [$revert], 'nextWakeUp' => null], self::decode($stdout));
        self::assertSame(0, $exitCode);
        self::assertSame($original, $this->read(self::PAGE_FILE));
    }

    public function testChangingOnlyTheGermanMakesTheEnglishStale(): void
    {
        $this->writePending(self::FIRST, [[self::PAGE, 'title', 'en', null, ['value' => 'About the bakery', 'source' => self::source('Über die Backstube')]]]);
        $this->leporello(['publish', self::FIRST]);
        $this->writePending(self::SECOND, [[self::PAGE, 'title', 'de', 'Über die Backstube', 'Über uns']]);
        $this->leporello(['publish', self::SECOND]);

        [$exitCode, $stdout] = $this->leporello(['check']);

        self::assertSame(
            ['schema' => [], 'phpstan' => [], 'content' => [], 'drift' => [], 'render' => [], 'clockReads' => [], 'pending' => [], 'stale' => [['file' => self::PAGE_FILE, 'page' => self::PAGE, 'lang' => 'en', 'field' => 'title']]],
            self::decode($stdout),
        );
        // A Stale translation is work to do, not a broken Site.
        self::assertSame(0, $exitCode);
    }

    public function testAListItemTranslationIsAddressedByItemIdAndAReorderKeepsItAttached(): void
    {
        $field = 'inhalt/' . self::ZTS . '/zeiten/' . self::SO . '/tage';
        $english = ['value' => 'Sun', 'source' => self::source('So')];
        $this->writePending(self::FIRST, [[self::PAGE, $field, 'en', null, $english]]);
        [$exitCode] = $this->leporello(['publish', self::FIRST]);
        self::assertSame(0, $exitCode);

        $zeiten = $this->zeiten();
        self::assertIsArray($zeiten);
        $this->writePending(self::SECOND, [[self::PAGE, 'inhalt/' . self::ZTS . '/zeiten', 'de', $zeiten, array_reverse($zeiten)]]);
        [$exitCode] = $this->leporello(['publish', self::SECOND]);

        self::assertSame(0, $exitCode);
        self::assertSame([self::SO, self::MO_FR], array_map(static fn (mixed $item) => is_array($item) ? $item['id'] : null, (array) $this->zeiten()));
        self::assertSame(['en' => [$field => $english]], $this->translations(self::PAGE_FILE));
        $this->assertCheckIsClean();
    }

    public function testATranslationAddressedByPositionIsRefused(): void
    {
        $field = 'inhalt/' . self::ZTS . '/zeiten/1/tage';
        $this->writePending(self::FIRST, [[self::PAGE, $field, 'en', null, ['value' => 'Sun', 'source' => self::source('So')]]]);

        [$exitCode, $stdout] = $this->leporello(['publish', self::FIRST]);

        self::assertSame(1, $exitCode);
        self::assertSame(['result' => 'invalid', 'id' => self::FIRST, 'problems' => [[
            'page' => self::PAGE, 'field' => $field, 'lang' => 'en',
            'message' => 'is not a Translation path: it names a Field, and inside sections and lists a Section or list item by its se_ or it_ ID', 'code' => 'invalidValue',
        ]]], self::decode($stdout));
    }

    public function testAnEnglishValueForAFieldThatOptedOutIsRefusedWithItsPath(): void
    {
        $original = $this->read(self::KURS_FILE);
        $this->writePending(self::FIRST, [[self::KURS, 'raum', 'en', null, ['value' => 'Bakehouse', 'source' => self::source('Backstube')]]]);

        [$exitCode, $stdout] = $this->leporello(['publish', self::FIRST]);

        self::assertSame(1, $exitCode);
        self::assertSame(['result' => 'invalid', 'id' => self::FIRST, 'problems' => [
            ['page' => self::KURS, 'field' => 'raum', 'lang' => 'en', 'message' => 'is not translatable', 'code' => 'invalidValue'],
        ]], self::decode($stdout));
        self::assertSame($original, $this->read(self::KURS_FILE));
    }

    public function testCheckNamesEachBadTranslationByItsPath(): void
    {
        $missing = 'se_01JFQA0G0NE000000000000000';
        $this->writeTranslations(self::KURS_FILE, [
            'en' => [
                'raum' => ['value' => 'Bakehouse', 'source' => self::source('Backstube')],
                'title' => ['value' => str_repeat('x', 71), 'source' => self::source('Brotbackkurs')],
                'untertitel' => 'Sourdough',
                'nichts' => ['value' => 'Nothing', 'source' => self::source(null)],
                'teaser' => ['value' => null, 'source' => 'not-a-hash'],
            ],
            'fr' => ['title' => ['value' => 'Cours de pain', 'source' => self::source('Brotbackkurs')]],
        ]);
        $this->writeTranslations(self::PAGE_FILE, ['en' => [
            "inhalt/$missing/titel" => ['value' => 'Gone', 'source' => self::source(null)],
        ]]);

        [$exitCode, $stdout] = $this->leporello(['check']);

        self::assertSame(1, $exitCode);
        self::assertSame([
            ['file' => self::PAGE_FILE, 'page' => self::PAGE, 'field' => "inhalt/$missing/titel", 'lang' => 'en', 'message' => "has nothing to translate: inhalt has no Section $missing"],
            ['file' => self::KURS_FILE, 'page' => self::KURS, 'field' => 'raum', 'lang' => 'en', 'message' => 'is not translatable'],
            ['file' => self::KURS_FILE, 'page' => self::KURS, 'field' => 'title', 'lang' => 'en', 'message' => 'at most 70 characters, got 71'],
            ['file' => self::KURS_FILE, 'page' => self::KURS, 'field' => 'untertitel', 'lang' => 'en', 'message' => 'a Translation is {"value", "source"}, got "Sourdough"'],
            ['file' => self::KURS_FILE, 'page' => self::KURS, 'field' => 'nichts', 'lang' => 'en', 'message' => 'is not a Field of the Template termin'],
            ['file' => self::KURS_FILE, 'page' => self::KURS, 'field' => 'teaser', 'lang' => 'en', 'message' => 'source must be 16 lowercase hex characters, got "not-a-hash"'],
            ['file' => self::KURS_FILE, 'page' => self::KURS, 'field' => 'teaser', 'lang' => 'en', 'message' => 'value is empty; remove the Translation instead'],
            ['file' => self::KURS_FILE, 'page' => self::KURS, 'lang' => 'fr', 'message' => 'the Site does not translate into fr; it translates into en'],
        ], self::decode($stdout)['content']);
    }

    public function testRemovingASectionMustRemoveItsTranslations(): void
    {
        $field = 'inhalt/' . self::HER . '/titel';
        $english = ['value' => 'Bread from the harbour', 'source' => self::source('Brot vom Hafen')];
        $this->writePending(self::FIRST, [[self::PAGE, $field, 'en', null, $english]]);
        $this->leporello(['publish', self::FIRST]);
        $hero = $this->inhalt()[0];
        $order = [self::HER, self::ZTS, 'se_01JFQA0TXT0000000000000000'];
        $removal = [
            [self::PAGE, 'inhalt/' . self::HER, 'de', $hero, null],
            [self::PAGE, 'inhalt/$order', 'de', $order, array_slice($order, 1)],
        ];
        $this->writePending(self::SECOND, $removal);

        [$exitCode, $stdout] = $this->leporello(['publish', self::SECOND]);

        self::assertSame(1, $exitCode);
        self::assertSame(['result' => 'invalid', 'id' => self::SECOND, 'problems' => [
            ['page' => self::PAGE, 'field' => $field, 'lang' => 'en', 'message' => 'has nothing to translate: inhalt has no Section ' . self::HER, 'code' => 'invalidValue'],
        ]], self::decode($stdout));

        $this->writePending(self::SECOND, [...$removal, [self::PAGE, $field, 'en', $english, null]]);
        [$exitCode] = $this->leporello(['publish', self::SECOND]);

        self::assertSame(0, $exitCode);
        self::assertSame([], $this->translations(self::PAGE_FILE));
        $this->assertCheckIsClean();
    }

    public function testAHandEditedTranslationIsDriftThatAdoptRecords(): void
    {
        $english = ['value' => 'About the bakery', 'source' => self::source('Über die Backstube')];
        $this->writePending(self::FIRST, [[self::PAGE, 'title', 'en', null, $english]]);
        $this->leporello(['publish', self::FIRST]);
        $edited = ['value' => 'About our bakery', 'source' => $english['source']];
        $this->writeTranslations(self::PAGE_FILE, ['en' => ['title' => $edited]]);

        [$exitCode, $stdout] = $this->leporello(['check']);

        self::assertSame(1, $exitCode);
        self::assertSame([[
            'path' => self::PAGE_FILE, 'page' => self::PAGE, 'field' => 'title', 'lang' => 'en',
            'now' => $edited, 'after' => $english, 'seq' => 1, 'id' => self::FIRST,
        ]], self::decode($stdout)['drift']);

        [$exitCode] = $this->leporello(['adopt']);

        self::assertSame(0, $exitCode);
        self::assertSame(['en' => ['title' => $edited]], $this->translations(self::PAGE_FILE));
        $this->assertCheckIsClean();
    }

    public function testATranslationAddedAndRemovedAfterAPageWasCreatedIsNoDrift(): void
    {
        $new = 'pg_01JFQ9NEW00000000000000000';
        $page = ['format' => 1, 'id' => $new, 'template' => 'seite', 'status' => 'draft', 'fields' => ['title' => 'Öffnungszeiten']];
        $this->writePending(self::FIRST, [[$new, '$path', null, null, 'oeffnungszeiten'], [$new, '$page', null, null, $page]]);
        $this->leporello(['publish', self::FIRST]);
        $english = ['value' => 'Opening hours', 'source' => self::source('Öffnungszeiten')];
        $this->writePending(self::SECOND, [[$new, 'title', 'en', null, $english]]);

        [$exitCode, $stdout] = $this->leporello(['publish', self::SECOND]);

        self::assertSame(0, $exitCode, $stdout);
        self::assertSame(['en' => ['title' => $english]], $this->translations('content/oeffnungszeiten/page.json'));
        $this->assertCheckIsClean();

        $third = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y2B';
        $this->writePending($third, [[$new, 'title', 'en', $english, null]]);
        [$exitCode, $stdout] = $this->leporello(['publish', $third]);

        self::assertSame(0, $exitCode, $stdout);
        self::assertSame([], $this->translations('content/oeffnungszeiten/page.json'));
        $this->assertCheckIsClean();
    }

    public function testAGermanOnlySiteThatAddsEnglishValidatesWithoutAnyContentChange(): void
    {
        $schema = $this->read('site/schema.php');
        file_put_contents($this->site . '/site/schema.php', str_replace("->languages('de', 'en')", "->languages('de')", $schema, $replaced));
        self::assertSame(1, $replaced);
        $this->assertCheckIsClean();
        $content = $this->contentFiles();

        file_put_contents($this->site . '/site/schema.php', $schema);

        $this->assertCheckIsClean();
        self::assertSame($content, $this->contentFiles());
    }

    public function testATranslatableCustomFieldHoldsItsTranslationToTheTypesShape(): void
    {
        $this->customSite();
        $frage = ['frage' => 'Wann?', 'antwort' => 'Morgens'];
        $field = 'faq/it_01JFQC00000000000000000001/eintrag';

        [$exitCode, $stdout] = $this->leporello(['build']);
        self::assertSame(0, $exitCode, $stdout);
        $fields = self::at(self::decode($this->read('build/schema.json')), 'templates', 'fragen', 'fields');
        self::assertSame(['name' => 'eintrag', 'type' => 'frage', 'label' => 'Eintrag', 'translatable' => true], self::at($fields, 1, 'fields', 0));
        self::assertSame(['name' => 'zeitraum', 'type' => 'zeitraum', 'label' => 'Zeitraum'], self::at($fields, 2));

        $this->writePending(self::FIRST, [
            ['pg_01JFQ9FRAGEN00000000000000', $field, 'en', null, ['value' => ['frage' => 'When?'], 'source' => self::source($frage)]],
            ['pg_01JFQ9FRAGEN00000000000000', 'zeitraum', 'en', null, ['value' => ['von' => '2027-01-01'], 'source' => self::source(null)]],
        ]);
        [$exitCode, $stdout] = $this->leporello(['publish', self::FIRST]);

        self::assertSame(1, $exitCode);
        self::assertSame(['result' => 'invalid', 'id' => self::FIRST, 'problems' => [
            ['page' => 'pg_01JFQ9FRAGEN00000000000000', 'field' => $field, 'lang' => 'en', 'message' => 'antwort: is required', 'code' => 'invalidValue'],
            ['page' => 'pg_01JFQ9FRAGEN00000000000000', 'field' => 'zeitraum', 'lang' => 'en', 'message' => 'is not translatable', 'code' => 'invalidValue'],
        ]], self::decode($stdout));

        $english = ['value' => ['frage' => 'When?', 'antwort' => 'In the morning'], 'source' => self::source($frage)];
        $this->writePending(self::FIRST, [['pg_01JFQ9FRAGEN00000000000000', $field, 'en', null, $english]]);
        [$exitCode, $stdout] = $this->leporello(['publish', self::FIRST]);

        self::assertSame(0, $exitCode, $stdout);
        $this->assertCheckIsClean(self::REAL_PHPSTAN);
    }

    /** A Schema with one Template whose list holds a translatable custom Field, and one Page of it. */
    private function customSite(): void
    {
        file_put_contents($this->site . '/site/schema.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            use Leporello\Schema\Custom;
            use Leporello\Schema\FieldType;
            use Leporello\Schema\Items;
            use Leporello\Schema\Site;
            use Leporello\Schema\Template;
            use Leporello\Schema\Text;

            return Site::make()
                ->hosts('backstube-moewe.test')
                ->languages('de', 'en')
                ->fieldTypes(
                    FieldType::make('frage', 'Frage')->shape([
                        'type' => 'object',
                        'properties' => ['frage' => ['type' => 'string'], 'antwort' => ['type' => 'string']],
                        'required' => ['frage', 'antwort'],
                        'additionalProperties' => false,
                    ]),
                    FieldType::make('zeitraum', 'Zeitraum')->shape([
                        'type' => 'object',
                        'properties' => ['von' => ['type' => 'string'], 'bis' => ['type' => 'string']],
                    ]),
                )
                ->templates(Template::make('fragen', 'Fragen')->fields(
                    Text::make('title', 'Titel')->required(),
                    Items::make('faq', 'Fragen')->fields(Custom::make('eintrag', 'Eintrag')->of('frage')->translatable()),
                    Custom::make('zeitraum', 'Zeitraum')->of('zeitraum'),
                ));

            PHP);
        // The fixture's templates type their values with the fixture Schema's classes, which this Schema replaces.
        foreach (['content/home', 'content/backstube', 'content/kontakt', 'content/termine', 'site/templates', 'site/sections', 'site/embeds'] as $gone) {
            self::removeTree("$this->site/$gone");
        }
        mkdir("$this->site/site/templates");
        file_put_contents("$this->site/site/templates/fragen.php", "<?php /** @var \\Site\\FragenPage \$page */ ?>\n");
        mkdir($this->site . '/content/fragen');
        file_put_contents($this->site . '/content/fragen/page.json', json_encode([
            'format' => 1, 'id' => 'pg_01JFQ9FRAGEN00000000000000', 'template' => 'fragen', 'status' => 'listed',
            'fields' => [
                'title' => 'Fragen',
                'faq' => [['id' => 'it_01JFQC00000000000000000001', 'fields' => ['eintrag' => ['frage' => 'Wann?', 'antwort' => 'Morgens']]]],
                'zeitraum' => null,
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
    }

    /** @param array<string, string> $env */
    private function assertCheckIsClean(array $env = []): void
    {
        [$exitCode, $stdout] = $this->leporello(['check'], $env);
        self::assertSame(['schema' => [], 'phpstan' => [], 'content' => [], 'drift' => [], 'render' => [], 'clockReads' => [], 'pending' => [], 'stale' => []], self::decode($stdout));
        self::assertSame(0, $exitCode);
    }

    /** The source hash as the spec defines it, for the strings, `null` and flat objects these tests hash. */
    private static function source(mixed $value): string
    {
        if (is_array($value)) {
            ksort($value);
        }

        return substr(hash('sha256', json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)), 0, 16);
    }

    /** @return array<mixed> the Page's translations block, empty when it has none */
    private function translations(string $file): array
    {
        $translations = self::decode($this->read($file))['translations'] ?? [];
        self::assertIsArray($translations);

        return $translations;
    }

    /** @param array<string, mixed> $translations replaces the Page's translations block */
    private function writeTranslations(string $file, array $translations): void
    {
        $page = self::decode($this->read($file));
        $page['translations'] = $translations;
        file_put_contents($this->site . '/' . $file, json_encode($page, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR) . "\n");
    }

    /** @return list<array<mixed>> */
    private function inhalt(): array
    {
        $inhalt = self::at(self::decode($this->read(self::PAGE_FILE)), 'fields', 'inhalt');
        self::assertIsArray($inhalt);

        return array_values(array_filter($inhalt, 'is_array'));
    }

    private function zeiten(): mixed
    {
        return self::at($this->inhalt(), 1, 'fields', 'zeiten');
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

    /** @return array<string, string> every file under content/ but the Change log's own, with its bytes */
    private function contentFiles(): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->site . '/content', \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            \assert($file instanceof \SplFileInfo);
            $files[$file->getPathname()] = (string) file_get_contents($file->getPathname());
        }
        ksort($files);

        return $files;
    }

    /**
     * Written without the lock, as the panel and the MCP server create pending Change sets.
     *
     * @param list<array{string, string, ?string, mixed, mixed}> $changes page, path, lang, before and after
     * @param array<string, string> $extra
     */
    private function writePending(string $id, array $changes, array $extra = []): void
    {
        @mkdir($this->site . '/content/.changes/pending');
        file_put_contents($this->site . "/content/.changes/pending/$id.json", json_encode([
            'id' => $id,
            'status' => 'editing',
            'format' => 1,
            'author' => 'user:anna',
            ...$extra,
            'changes' => array_map(static fn (array $change) => ['page' => $change[0], 'field' => $change[1]]
                + ($change[2] === null ? [] : ['lang' => $change[2]])
                + ['before' => $change[3], 'after' => $change[4]], $changes),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
    }
}
