<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Seam 2: Translations in the panel's JSON API. The panel sends an English value without its source,
 * the server says which German it was made from, and every answer lists the state of each Translation
 * as Publish would leave it: current, stale or missing.
 */
final class PanelTranslationsTest extends TestCase
{
    use FirstAdmin;
    use SecondFactorLogin;
    use PanelClient;
    use Webspace {
        setUp as private setUpWebspace;
    }

    private const string BACKSTUBE = 'pg_01JFQ9ABSCHN1TTE0000000000';
    private const string BACKSTUBE_FILE = 'content/backstube/page.json';
    private const string HERO = 'inhalt/se_01JFQA0HER0000000000000000/titel';
    private const string ZEITEN = 'inhalt/se_01JFQA0ZTS0000000000000000';
    private const string TEXT = 'inhalt/se_01JFQA0TXT0000000000000000/text';
    private const string MO_FR = 'it_01JFQA0Z1T0000000000000000';
    private const string SO = 'it_01JFQA0Z2T0000000000000000';

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->createFirstAdmin(self::EMAIL, self::PASSWORD);
        $this->anna = $this->logIn();
    }

    public function testAPageListsWhatToTranslateAndAnEnglishValueIsMadeFromTheGermanItIsSavedWith(): void
    {
        $missing = array_fill_keys(['title', self::HERO, self::ZEITEN . '/titel', self::ZEITEN . '/zeiten/' . self::MO_FR . '/tage', self::ZEITEN . '/zeiten/' . self::MO_FR . '/zeit', self::ZEITEN . '/zeiten/' . self::SO . '/tage', self::TEXT], 'missing');
        self::assertSame(['en' => $missing], self::body($this->api('GET', 'pages/' . self::BACKSTUBE))['translations'], 'An empty German value needs no Translation.');

        $saved = $this->save(0, [
            [self::HERO, null, 'Brot vom Deich'],
            [self::HERO, 'en', ['value' => 'Bread from the dyke']],
            [self::ZEITEN . '/zeiten/' . self::SO . '/tage', 'en', ['value' => 'Sun']],
        ]);

        self::assertSame(['value' => 'Bread from the dyke', 'source' => self::source('Brot vom Deich')], self::after($saved, self::HERO, 'en'));
        self::assertSame(['value' => 'Sun', 'source' => self::source('So')], self::after($saved, self::ZEITEN . '/zeiten/' . self::SO . '/tage', 'en'));
        $states = [...$missing, self::HERO => 'current', self::ZEITEN . '/zeiten/' . self::SO . '/tage' => 'current'];
        self::assertSame(['en' => $states], $saved['translations']);
        self::assertSame(['en' => $states], self::body($this->api('GET', 'pages/' . self::BACKSTUBE . '/change-set'))['translations']);
        self::assertSame(['en' => ['current' => 2, 'stale' => 0, 'missing' => 5]], $this->summary(self::BACKSTUBE)['translations'], 'The list counts the draft too.');
    }

    public function testAListOfTheLanguagesOwnIsOneTranslationMadeFromTheGermanListItIsSavedWith(): void
    {
        $file = $this->release() . '/site/schema.php';
        file_put_contents($file, str_replace("Items::make('zeiten', 'Zeiten')->", "Items::make('zeiten', 'Zeiten')->perLanguage()->", (string) file_get_contents($file)));
        $list = self::ZEITEN . '/zeiten';
        $states = self::body($this->api('GET', 'pages/' . self::BACKSTUBE))['translations'];
        self::assertSame(['en' => array_fill_keys(['title', self::HERO, self::ZEITEN . '/titel', $list, self::TEXT], 'missing')], $states);

        $saved = $this->save(0, [[$list, 'en', ['value' => [['id' => self::SO, 'fields' => ['tage' => 'Sun', 'zeit' => null]]]]]]);

        self::assertSame('current', self::state($saved, $list));
        $edited = $this->save(1, [
            [$list, 'en', ['value' => [['id' => self::SO, 'fields' => ['tage' => 'Sun', 'zeit' => null]]]]],
            [$list, null, [['id' => self::SO, 'fields' => ['tage' => 'Sonntag', 'zeit' => null]]]],
        ]);
        self::assertSame('current', self::state($edited, $list), 'Both go live together.');
    }

    public function testEditingTheGermanMakesTheEnglishStaleAndEditingTheEnglishMakesItCurrent(): void
    {
        $this->translate(['title' => ['value' => 'About the bakery', 'source' => self::source('Über die Backstube')]]);

        $german = $this->save(0, [['title', null, 'Unsere Backstube']]);
        self::assertSame('stale', self::state($german, 'title'));

        // An English value that still fits is sent again as it is: it is made from the new German now.
        $english = $this->save(1, [['title', null, 'Unsere Backstube'], ['title', 'en', ['value' => 'About the bakery']]]);
        self::assertSame(['value' => 'About the bakery', 'source' => self::source('Unsere Backstube')], self::after($english, 'title', 'en'));
        self::assertSame('current', self::state($english, 'title'));

        // Publish restamps a Translation that goes live with its German, so the panel calls it current too.
        $source = ['value' => 'About the bakery', 'source' => self::source('Unsere Backstube')];
        $again = $this->save(2, [['title', null, 'Die Backstube'], ['title', 'en', $source]]);
        self::assertSame('current', self::state($again, 'title'));
        self::assertSame(200, $this->api('POST', 'pages/' . self::BACKSTUBE . '/change-set/publish', ['rev' => 3])['status']);
        self::assertSame(['en' => ['title' => ['value' => 'About the bakery', 'source' => self::source('Die Backstube')]]], self::decode($this->read(self::BACKSTUBE_FILE))['translations']);
        self::assertSame('current', self::state(self::body($this->api('GET', 'pages/' . self::BACKSTUBE)), 'title'));
    }

    public function testAnEnglishValueWhoseGermanIsEmptiedIsStale(): void
    {
        $field = self::ZEITEN . '/zeiten/' . self::MO_FR . '/zeit';
        $this->translate([$field => ['value' => '7am to 6pm', 'source' => self::source('7–18 Uhr')]]);
        $zeiten = [
            ['id' => self::MO_FR, 'fields' => ['tage' => 'Mo–Fr', 'zeit' => null]],
            ['id' => self::SO, 'fields' => ['tage' => 'So', 'zeit' => null]],
        ];

        self::assertSame('stale', self::state($this->save(0, [[self::ZEITEN . '/zeiten', null, $zeiten]]), $field));
    }

    public function testANewPagesTranslationsAreMadeFromItsOwnFields(): void
    {
        $created = $this->api('POST', 'pages', ['template' => 'seite', 'path' => 'anfahrt', 'fields' => ['title' => 'Anfahrt']]);
        self::assertSame(201, $created['status'], $created['body']);
        $id = self::body($created)['id'];
        self::assertIsString($id);

        $saved = $this->save(1, [['$path', null, 'anfahrt'], ['title', null, 'So findest du uns'], ['title', 'en', ['value' => 'How to find us']]], $id);

        self::assertSame(['value' => 'How to find us', 'source' => self::source('So findest du uns')], self::after($saved, 'title', 'en'));
        self::assertSame(['en' => ['title' => 'current']], $saved['translations']);
    }

    public function testAMediaFilesStaleEnglishBecomesCurrentWhenItIsEdited(): void
    {
        $file = 'media/md_01JFQB00000000000000000000';
        $record = self::decode($this->read("$file/media.json"));
        $record['translations'] = ['en' => ['alt' => ['value' => 'A loaf', 'source' => self::source('Ein altes Brot')]]];
        file_put_contents("$this->site/$file/media.json", json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");

        $saved = self::body($this->api('PUT', "$file/change-set", ['rev' => 0, 'changes' => [['field' => 'alt', 'lang' => 'en', 'after' => ['value' => 'A loaf of bread']]]]));

        self::assertSame(['value' => 'A loaf of bread', 'source' => self::source('Ein Laib Brot')], self::after($saved, 'alt', 'en'));
    }

    public function testThePreviewRendersThePageInEnglishWithTheGermanWhereATranslationIsMissing(): void
    {
        $this->save(0, [[self::HERO, 'en', ['value' => 'Bread from the harbour']]]);

        $english = $this->api('GET', 'pages/' . self::BACKSTUBE . '/preview?lang=en');

        self::assertSame(200, $english['status'], $english['body']);
        self::assertStringContainsString('<html lang="en">', $english['body']);
        self::assertStringContainsString('Bread from the harbour', $english['body']);
        self::assertStringNotContainsString('Brot vom Hafen', $english['body']);
        self::assertStringContainsString('Mo–Fr', $english['body'], 'A missing Translation shows the German, as the live English Page does.');
        self::assertStringContainsString('Brot vom Hafen', $this->api('GET', 'pages/' . self::BACKSTUBE . '/preview')['body']);
        self::assertSame(400, $this->api('GET', 'pages/' . self::BACKSTUBE . '/preview?lang=fr')['status'], 'The Site does not translate into French.');
    }

    /**
     * Autosaves the changes, each `[field, lang, after]`, and returns the decoded answer.
     *
     * @param list<array{string, ?string, mixed}> $changes
     * @return array<mixed>
     */
    private function save(int $rev, array $changes, string $page = self::BACKSTUBE): array
    {
        $saved = $this->api('PUT', "pages/$page/change-set", ['rev' => $rev, 'changes' => array_map(
            static fn (array $change): array => ['field' => $change[0]] + ($change[1] === null ? [] : ['lang' => $change[1]]) + ['after' => $change[2]],
            $changes,
        )]);
        self::assertSame(200, $saved['status'], $saved['body']);

        return self::body($saved);
    }

    /** @param array<string, array{value: string, source: string}> $english the live Page's English */
    private function translate(array $english): void
    {
        $page = self::decode($this->read(self::BACKSTUBE_FILE));
        $page['translations'] = ['en' => $english];
        file_put_contents("$this->site/" . self::BACKSTUBE_FILE, json_encode($page, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    }

    /** @param array<mixed> $answer */
    private static function after(array $answer, string $field, string $lang): mixed
    {
        self::assertIsArray($answer['changeSet']);
        self::assertIsArray($answer['changeSet']['changes']);
        foreach ($answer['changeSet']['changes'] as $change) {
            if (is_array($change) && $change['field'] === $field && ($change['lang'] ?? null) === $lang) {
                return $change['after'];
            }
        }
        self::fail("The set holds no change of $field in $lang.");
    }

    /** @param array<mixed> $answer */
    private static function state(array $answer, string $field): mixed
    {
        self::assertIsArray($answer['translations']);
        self::assertIsArray($answer['translations']['en']);

        return $answer['translations']['en'][$field] ?? null;
    }

    /** @return array<mixed> */
    private function summary(string $id): array
    {
        $pages = self::body($this->api('GET', 'pages'))['pages'];
        self::assertIsArray($pages);
        foreach ($pages as $page) {
            if (is_array($page) && $page['id'] === $id) {
                return $page;
            }
        }
        self::fail("The list has no Page $id.");
    }

    private static function source(string $german): string
    {
        return substr(hash('sha256', (string) json_encode($german, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)), 0, 16);
    }
}
