<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Seam 1: the Site Fields, what belongs to the Site and to no Page, in the Schema, in Content and in the Change log. */
final class SiteFieldsTest extends TestCase
{
    use DeclaresSiteFields;
    use FixtureSite {
        setUp as private setUpFixtureSite;
    }

    private const string FIRST = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y01';
    private const string SECOND = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y02';
    private const string BACKSTUBE = 'pg_01JFQ9ABSCHN1TTE0000000000';
    private const string PHOTO = 'md_01JFQB00000000000000000000';

    protected function setUp(): void
    {
        $this->setUpFixtureSite();
        self::declareSiteFields($this->site);
    }

    public function testTheSiteFieldsAreEmptyWithoutAFileAndTheFirstChangeCreatesIt(): void
    {
        self::assertSame([0, []], $this->problems());

        $this->publish(self::FIRST, [self::change('telefon', null, '04651 000000')]);

        self::assertSame(
            ['format' => 2, 'id' => self::SITE, 'template' => 'site', 'status' => 'unlisted', 'fields' => ['telefon' => '04651 000000']],
            self::decode($this->read(self::SITE_FILE)),
        );
        $this->publish(self::SECOND, [self::change('telefon', '04651 000000', '04651 111111'), self::change('slogan', null, 'Brot & Meer')]);
        self::assertSame(['telefon' => '04651 111111', 'slogan' => 'Brot & Meer'], self::decode($this->read(self::SITE_FILE))['fields']);
        self::assertSame([0, []], $this->problems(), 'No drift either.');
    }

    public function testARequiredOneIsNamedOnlyOnceTheFileIsThere(): void
    {
        self::replaceIn("$this->site/site/schema.php", "->site(\n", "->site(\n        Text::make('name', 'Name')->required(),\n");
        self::assertSame([0, []], $this->problems(), 'The Site had no such Fields when it went online.');

        $this->publish(self::FIRST, [self::change('telefon', null, '04651 000000')]);

        self::assertSame([['file' => self::SITE_FILE, 'page' => self::SITE, 'field' => 'name', 'message' => 'is required']], $this->check()['content']);
    }

    public function testEveryPageShowsThemInItsLanguageAndTheyHaveNoUrlOfTheirOwn(): void
    {
        $this->publish(self::FIRST, [
            self::change('slogan', null, 'Brot & Meer'),
            ['lang' => 'en'] + self::change('slogan', null, ['value' => 'Bread & sea', 'source' => '']),
            ['page' => self::BACKSTUBE, 'field' => 'title', 'lang' => 'en', 'before' => null, 'after' => ['value' => 'Our bakery', 'source' => '0123456789abcdef']],
            self::change('impressum', null, 'pg_01JFQ9K0NTAKT0000000000000'),
            self::change('siegel', null, self::PHOTO),
            self::change('profile', null, [['id' => 'it_01JFQA0Z1T0000000000000000', 'fields' => ['name' => 'Mastodon']]]),
        ]);

        $this->leporello(['build']);
        self::assertSame(0, $this->leporello(['export'])[0]);

        foreach (['', 'kontakt/', 'termine/brotbackkurs/'] as $path) {
            $html = $this->read("public/{$path}index.html");
            foreach (['Slogan: Brot &amp; Meer.', 'Tel: .', 'Impressum: /kontakt/.', 'Profil: Mastodon.', '/media/' . self::PHOTO . '/'] as $shown) {
                self::assertStringContainsString($shown, $html);
            }
        }
        self::assertStringContainsString('Slogan: Bread &amp; sea.', $this->read('public/en/backstube/index.html'));
        self::assertNotSame([], glob("$this->site/public/media/" . self::PHOTO . '/*') ?: []);
        self::assertDirectoryDoesNotExist("$this->site/public/site");
        self::assertStringNotContainsString('/site/', $this->read('public/sitemap.xml'));
        self::assertStringNotContainsString('href="/site/"', $this->read('public/index.html'));
        self::assertSame([], self::decode($this->leporello(['search', 'Meer'])[1])['hits'], 'The search finds Pages, and this is on every one.');
    }

    public function testATranslationGoesStaleWhenTheGermanChanges(): void
    {
        $this->publish(self::FIRST, [self::change('slogan', null, 'Brot'), ['lang' => 'en'] + self::change('slogan', null, ['value' => 'Bread', 'source' => ''])]);
        self::assertSame([], $this->check()['stale']);

        $this->publish(self::SECOND, [self::change('slogan', 'Brot', 'Kuchen')]);

        self::assertSame([['file' => self::SITE_FILE, 'page' => self::SITE, 'lang' => 'en', 'field' => 'slogan']], $this->check()['stale']);
    }

    public function testAScheduledChangeGoesLiveAndIsTakenBack(): void
    {
        $this->pending(self::FIRST, [self::change('slogan', null, 'Frohe Weihnachten')], ['status' => 'approved', 'publishAt' => '2027-12-20T00:00:00Z', 'revertAt' => '2028-01-02T00:00:00Z']);

        $this->leporello(['due'], ['LEPORELLO_TEST_NOW' => '2027-12-20T00:00:00Z']);
        self::assertSame(['slogan' => 'Frohe Weihnachten'], self::decode($this->read(self::SITE_FILE))['fields']);

        $this->leporello(['due'], ['LEPORELLO_TEST_NOW' => '2028-01-02T00:00:00Z']);
        self::assertSame(['slogan' => null], self::decode($this->read(self::SITE_FILE))['fields']);
        self::assertSame([0, []], $this->problems());
    }

    public function testARollbackMakesThemADraftWithEveryValueAndTheStepUpBringsThemBack(): void
    {
        $this->publish(self::FIRST, [self::change('telefon', null, '04651 000000'), self::change('slogan', null, 'Brot'), ['lang' => 'en'] + self::change('slogan', null, ['value' => 'Bread', 'source' => ''])]);
        $before = $this->read(self::SITE_FILE);
        $kontakt = $this->read('content/kontakt/page.json');

        self::assertSame(0, $this->leporello(['migrate', '1'])[0]);

        // The older release knows no Page without an address, and gives a draft none.
        self::assertSame(str_replace(['"format": 2', '"unlisted"'], ['"format": 1', '"draft"'], $before), $this->read(self::SITE_FILE));
        self::assertSame(str_replace('"format": 2', '"format": 1', $kontakt), $this->read('content/kontakt/page.json'));

        self::assertSame(0, $this->leporello(['migrate'])[0]);
        self::assertSame([$before, $kontakt], [$this->read(self::SITE_FILE), $this->read('content/kontakt/page.json')]);
        self::assertSame([0, []], $this->problems());
    }

    /** @return iterable<string, array{list<array<string, mixed>>, string}> */
    public static function refused(): iterable
    {
        $page = static fn (string $id, string $template, string $path): array => [
            ['page' => $id, 'field' => '$page', 'before' => null, 'after' => ['format' => 2, 'id' => $id, 'template' => $template, 'status' => 'listed', 'fields' => ['title' => 'Neu']]],
            ['page' => $id, 'field' => '$path', 'before' => null, 'after' => $path],
        ];
        yield 'an address' => [[self::change('$path', 'site', 'ueberall')], 'have no address'];
        yield 'an English address' => [[['lang' => 'en'] + self::change('$slug', null, ['value' => 'everywhere', 'source' => '0123456789abcdef'])], 'have no address'];
        yield 'a place' => [[self::change('$sort', null, 1)], 'no place'];
        yield 'deleting them' => [[self::change('$page', ['format' => 2, 'id' => self::SITE, 'template' => 'site', 'status' => 'unlisted', 'fields' => ['telefon' => '04651 000000']], null), self::change('$path', 'site', null)], 'stay on the Site'];
        yield 'a second set of them' => [$page('pg_01JFQ9ZWE1TE0000000000000X', 'site', 'zweite'), 'which a Site has once'];
        yield 'a Page at their folder' => [$page('pg_01JFQ9ZWE1TE0000000000000X', 'seite', 'site'), 'holds the Site Fields'];
        yield 'a Page below it' => [$page('pg_01JFQ9ZWE1TE0000000000000X', 'seite', 'site/unten'), 'holds the Site Fields'];
        yield 'a Page moved there' => [[['page' => self::BACKSTUBE, 'field' => '$path', 'before' => 'backstube', 'after' => 'site']], 'holds the Site Fields'];
        yield 'a value its Field refuses' => [[self::change('slogan', null, str_repeat('Brot', 11))], 'at most 40 characters'];
    }

    /** @param list<array<string, mixed>> $changes */
    #[DataProvider('refused')]
    public function testWhatTheSiteFieldsCannotDoIsRefused(array $changes, string $why): void
    {
        $this->publish(self::FIRST, [self::change('telefon', null, '04651 000000')]);
        $before = $this->read(self::SITE_FILE);

        [$exitCode, $answer] = $this->publishes(self::SECOND, $changes);

        self::assertSame([1, 'invalid'], [$exitCode, $answer['result']]);
        self::assertStringContainsString($why, (string) json_encode($answer['problems']));
        self::assertSame($before, $this->read(self::SITE_FILE));
    }

    public function testAPageThatWasThereBeforeStaysOnlineAndCheckAsksToMoveIt(): void
    {
        rename("$this->site/content/kontakt", "$this->site/content/site");
        $page = $this->read(self::SITE_FILE);

        [$exitCode, $problems] = $this->problems();
        self::assertSame(1, $exitCode);
        self::assertSame(['content' => [[
            'file' => self::SITE_FILE,
            'page' => 'pg_01JFQ9K0NTAKT0000000000000',
            'message' => 'sits where the Site Fields go, so they stay empty and nobody can edit them; give this Page another address',
        ]]], $problems);
        $this->leporello(['build']);
        $this->leporello(['export']);
        self::assertStringContainsString('Tel: .', $this->read('public/site/index.html'));

        [, $answer] = $this->publishes(self::FIRST, [self::change('telefon', null, '04651 000000')]);
        self::assertSame(['conflicted', 'noPage'], [$answer['result'], self::list($answer['conflicts'])[0]['reason']]);
        self::assertSame($page, $this->read(self::SITE_FILE));

        $this->publish(self::SECOND, [['page' => 'pg_01JFQ9K0NTAKT0000000000000', 'field' => '$path', 'before' => 'site', 'after' => 'kontakt']]);
        self::assertSame([], $this->problems()[1]['content'] ?? []);
    }

    public function testCheckNamesAFileThatIsNotTheirs(): void
    {
        $write = function (string $path, string $id, string $template): void {
            @mkdir("$this->site/content/$path");
            file_put_contents("$this->site/content/$path/page.json", json_encode(['format' => 2, 'id' => $id, 'template' => $template, 'status' => 'unlisted', 'fields' => new \stdClass()], JSON_THROW_ON_ERROR));
        };
        $write('zweite', 'pg_01JFQ9ZWE1TE0000000000000X', 'site');
        $write('dritte', self::SITE, 'site');

        $messages = array_column(self::list($this->check()['content']), 'message', 'file');

        self::assertStringContainsString('has the Template of the Site Fields', self::string($messages['content/zweite/page.json']));
        self::assertStringContainsString('has the ID of the Site Fields', self::string($messages['content/dritte/page.json']));
    }

    public function testTheSchemaRefusesATemplateOfTheirNameAndAPageBody(): void
    {
        self::replaceIn("$this->site/site/schema.php", "Template::make('seite', 'Seite')", "Template::make('site', 'Seite')");
        self::replaceIn("$this->site/site/schema.php", "Tel::make('telefon', 'Telefon'),\n        Link", "Tel::make('telefon', 'Telefon'),\n        Sections::make('inhalt', 'Inhalt')->allow('text'),\n        Link");

        self::assertSame([
            ['path' => 'templates/site', 'message' => 'has the name of the Site Fields, which site() declares; give the Template another name'],
            ['path' => 'site/inhalt', 'message' => 'is a sections Field, which only a Page can hold'],
        ], $this->check()['schema']);
    }

    public function testPhpstanKnowsTheirTypes(): void
    {
        self::replaceIn("$this->site/site/layout.php", '<?= $site->telefon ?>', '<?= $site->telfon ?><?= $site->slogan->bold() ?>');

        $messages = implode("\n", array_map(self::string(...), array_column(self::list(self::decode($this->leporello(['check'], self::REAL_PHPSTAN)[1])['phpstan']), 'message')));

        self::assertStringContainsString('undefined property Site\SiteFields::$telfon', $messages);
        self::assertStringContainsString('undefined method Leporello\Render\Text::bold()', $messages);
    }

    public function testSchemaDiffNamesAValueWhoseSiteFieldIsGone(): void
    {
        self::assertSame(0, $this->leporello(['build'])[0]);
        $this->publish(self::FIRST, [self::change('telefon', null, '04651 000000')]);
        self::assertSame([], self::decode($this->leporello(['schema:diff'])[1])['orphaned']);

        self::replaceIn("$this->site/site/schema.php", "        Tel::make('telefon', 'Telefon'),\n        Link", '        Link');

        self::assertSame(
            [['schema' => 'site/telefon', 'pages' => [['file' => self::SITE_FILE, 'page' => self::SITE, 'field' => 'telefon']]]],
            self::decode($this->leporello(['schema:diff'])[1])['orphaned'],
        );
    }

    /** @return array{page: string, field: string, before: mixed, after: mixed} */
    private static function change(string $field, mixed $before, mixed $after): array
    {
        return ['page' => self::SITE, 'field' => $field, 'before' => $before, 'after' => $after];
    }

    /**
     * @param list<array<string, mixed>> $changes
     * @param array<string, string> $more
     */
    private function pending(string $id, array $changes, array $more = ['status' => 'editing']): void
    {
        @mkdir("$this->site/content/.changes/pending");
        file_put_contents("$this->site/content/.changes/pending/$id.json", json_encode(['id' => $id, ...$more, 'format' => 2, 'author' => 'user:anna', 'changes' => $changes], JSON_THROW_ON_ERROR));
    }

    /**
     * @param list<array<string, mixed>> $changes
     * @return array{int, array<mixed>} the exit code and the answer
     */
    private function publishes(string $id, array $changes): array
    {
        $this->pending($id, $changes);
        [$exitCode, $stdout, $stderr] = $this->leporello(['publish', $id]);
        self::assertSame('', $stderr);

        return [$exitCode, self::decode($stdout)];
    }

    /** @param list<array<string, mixed>> $changes */
    private function publish(string $id, array $changes): void
    {
        [$exitCode, $answer] = $this->publishes($id, $changes);
        self::assertSame(0, $exitCode, (string) json_encode($answer));
    }

    /** @return array<mixed> */
    private function check(): array
    {
        return self::decode($this->leporello(['check'])[1]);
    }

    /** @return array{int, array<mixed>} `check`'s exit code and the lists that hold something */
    private function problems(): array
    {
        [$exitCode, $stdout] = $this->leporello(['check']);

        return [$exitCode, array_filter(self::decode($stdout))];
    }

    /** @return list<array<mixed>> */
    private static function list(mixed $value): array
    {
        self::assertIsArray($value);

        return array_values(array_filter($value, is_array(...)));
    }

    private static function string(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }
}
