<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Seam 2: a Field that shows only at some values of another, and a select with several options, for `check`,
 * Publish, a visitor in both languages and an Assistant over `/mcp`, who also learns of colours and of Sections
 * without Tones here. ColoursTest covers those for everyone else.
 */
final class ConditionalFieldsTest extends TestCase
{
    use SecondFactorLogin;
    use FirstAdmin;
    use McpCalls;
    use SearchPages;
    use Webspace {
        setUp as private setUpWebspace;
    }

    private const string KURS = 'pg_01JFQ9BR0T0000000000000000';
    private const string HERO = 'inhalt/se_01JFQA0HER0000000000000000';
    private const string SET = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z';
    private const string FIELDS = "Select::make('ort', 'Ort')->options(backstube: 'Backstube', anderer: 'Anderer Ort'), Text::make('ortsname', 'Name des Ortes')->required()->when('ort', 'anderer'), Toggle::make('mitPlan', 'Mit Plan')->when('ort', 'anderer'), Text::make('weg', 'Weg')->when('mitPlan', true), Select::make('tage', 'Tage')->options(mo: 'Montag', mi: 'Mittwoch', fr: 'Freitag')->multiple(),";

    /** How many Change sets the test published. */
    private int $sets = 0;

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $release = $this->release();
        self::replaceIn("$release/site/schema.php", "Template::make('termin', 'Termin')->fields(\n            \$titel(),", "Template::make('termin', 'Termin')->fields(\n            \$titel(), " . self::FIELDS);
        self::replaceIn("$release/site/schema.php", "Image::make('bild', 'Bild'),\n            ),", "Image::make('bild', 'Bild'), " . self::FIELDS . "\n            ),");
        file_put_contents("$release/site/templates/termin.php", <<<'PHP'
            <?php /** @var \Site\TerminPage $page */ ?>
            <p>Ort: <?= $page->ort?->label() ?>/<?= $page->ortsname ?>/<?= $page->mitPlan ? 'Plan' : 'ohne' ?>/<?= $page->weg ?>.</p>
            <p>Tage: <?= implode(', ', array_map(static fn (\Site\TerminPageTageOption $tag): string => $tag->label(), $page->tage)) ?>.</p>
            PHP);
        $this->rebuild();
    }

    public function testAHiddenFieldKeepsItsValueButNoTemplateAndNoVisitorSeesIt(): void
    {
        $this->kurs(['ort' => 'backstube', 'ortsname' => 'Rathaus', 'mitPlan' => true, 'weg' => 'Über den Hof'], ['ortsname' => 'Town hall']);
        self::assertSame([[], []], $this->check(), 'A hidden Field is not required, and its Translation is not stale.');
        self::assertStringContainsString('<p>Ort: Backstube//ohne/.</p>', $this->get('/termine/brotbackkurs/')['body']);
        self::assertStringContainsString('<p>Ort: Backstube//ohne/.</p>', $this->get('/en/termine/brotbackkurs/')['body']);

        $this->publish([[self::KURS, 'ort', 'backstube', 'anderer']]);

        self::assertStringContainsString('<p>Ort: Anderer Ort/Rathaus/Plan/Über den Hof.</p>', $this->get('/termine/brotbackkurs/')['body']);
        self::assertStringContainsString('<p>Ort: Anderer Ort/Town hall/Plan/', $this->get('/en/termine/brotbackkurs/')['body']);
    }

    public function testTheSearchFindsAFieldsTextOnlyWhileItShows(): void
    {
        $this->kurs(['ort' => 'anderer', 'ortsname' => 'Rathaussaal'], ['ortsname' => 'Town hall']);
        $hero = 'content/backstube/page.json';
        file_put_contents("$this->site/$hero", str_replace('"titel": "Brot vom Hafen"', '"ort": "anderer", "ortsname": "Bürgerhalle", "titel": "Brot vom Hafen"', $this->read($hero)));

        $this->publish([[self::KURS, 'tage', null, ['mo']]]);
        self::assertSame(['/termine/brotbackkurs/'], array_column($this->search('Rathaussaal')['hits'], 'url'));
        self::assertSame(['/en/termine/brotbackkurs/'], array_column($this->search('Town hall', 'en')['hits'], 'url'));
        self::assertSame(['/backstube/'], array_column($this->search('Bürgerhalle')['hits'], 'url'));

        $this->publish([[self::KURS, 'ort', 'anderer', 'backstube'], ['pg_01JFQ9ABSCHN1TTE0000000000', self::HERO . '/ort', 'anderer', 'backstube']]);
        self::assertSame([0, 0, 0], [$this->search('Rathaussaal')['total'], $this->search('Town hall', 'en')['total'], $this->search('Bürgerhalle')['total']]);

        // Nor does the list of Pages name the Section by it.
        $this->connectAssistant('anna@backstube-moewe.test', 'Sauerteig ruht 24h');
        $pages = self::decode($this->request('GET', '/panel/api/pages', ['Cookie' => $this->owner['cookie']])['body'])['pages'];
        self::assertIsArray($pages);
        self::assertStringNotContainsString('Bürgerhalle', (string) json_encode($pages, JSON_UNESCAPED_UNICODE));
        self::assertStringContainsString('Brot vom Hafen', (string) json_encode($pages, JSON_UNESCAPED_UNICODE));
    }

    public function testAValueThatMakesARequiredFieldShowNeedsItFilled(): void
    {
        $this->kurs(['ort' => 'backstube', 'ortsname' => null]);
        self::assertSame([[], []], $this->check());

        self::assertSame(
            [['page' => self::KURS, 'field' => 'ortsname', 'message' => 'is required', 'code' => 'invalidValue']],
            $this->publishAnswer([[self::KURS, 'ort', 'backstube', 'anderer']])['problems'] ?? null,
        );
        self::assertSame('live', $this->publishAnswer([[self::KURS, 'ort', 'backstube', 'anderer'], [self::KURS, 'ortsname', null, 'Rathaus']])['result']);
        self::assertSame(
            [['page' => self::KURS, 'field' => 'ortsname', 'message' => 'is required', 'code' => 'invalidValue']],
            $this->publishAnswer([[self::KURS, 'ortsname', 'Rathaus', null]])['problems'] ?? null,
        );
        self::assertSame('live', $this->publishAnswer([[self::KURS, 'ort', 'anderer', 'backstube'], [self::KURS, 'ortsname', 'Rathaus', null]])['result']);
    }

    /** @return iterable<string, array{string, string}> a Field and a value of it */
    public static function filled(): iterable
    {
        yield 'a link' => ["Link::make('video', 'Video')", 'https://video.example/fest'];
        yield 'an image' => ["Image::make('video', 'Standbild')", 'md_01JFQB00000000000000000000'];
        yield 'a file' => ["\\Leporello\\Schema\\File::make('video', 'Video')", 'md_01JFQB00000000000000000000'];
    }

    #[DataProvider('filled')]
    public function testAFieldShowsOnceAnotherIsFilled(string $video, string $value): void
    {
        $release = $this->release();
        self::replaceIn("$release/site/schema.php", "Template::make('termin', 'Termin')->fields(\n            \$titel(),", "Template::make('termin', 'Termin')->fields(\n            \$titel(), $video, Select::make('format', 'Format des Videos')->options(breit: 'Quer', hoch: 'Hochkant')->required()->whenFilled('video'), Text::make('hinweis', 'Hinweis')->when('format', 'hoch'),");
        file_put_contents("$release/site/templates/termin.php", '<?php /** @var \Site\TerminPage $page */ ?><p>Format: <?= $page->format?->label() ?>/<?= $page->hinweis ?>.</p>');
        $this->rebuild();
        $this->kurs(['video' => null, 'format' => 'hoch', 'hinweis' => 'Am Handy']);
        self::assertSame([[], []], $this->check());
        self::assertStringContainsString('<p>Format: /.</p>', $this->get('/termine/brotbackkurs/')['body'], 'What follows a hidden Field is hidden too.');

        $this->publish([[self::KURS, 'video', null, $value]]);
        self::assertStringContainsString('<p>Format: Hochkant/Am Handy.</p>', $this->get('/termine/brotbackkurs/')['body']);

        $this->publish([[self::KURS, 'video', $value, null], [self::KURS, 'format', 'hoch', null]]);
        self::assertSame(
            [['page' => self::KURS, 'field' => 'format', 'message' => 'is required', 'code' => 'invalidValue']],
            $this->publishAnswer([[self::KURS, 'video', null, $value]])['problems'] ?? null,
        );
        $this->connectAssistant('anna@backstube-moewe.test', 'Sauerteig seit 1987');
        self::assertSame('one of breit (Quer), hoch (Hochkant), required, shown and settable only while video is filled', self::at(array_column(self::array($this->tool('get_page', ['page' => self::KURS])['fields']), 'rules', 'path'), 'format'));
        self::assertStringContainsString('is hidden', $this->refusal([['op' => 'set', 'page' => self::KURS, 'field' => 'format', 'value' => 'breit']]));
        $this->tool('propose_change', ['note' => 'Video', 'changes' => [
            ['op' => 'set', 'page' => self::KURS, 'field' => 'video', 'value' => $value],
            ['op' => 'set', 'page' => self::KURS, 'field' => 'format', 'value' => 'breit'],
        ]]);
    }

    public function testPagesAreOneOrderedValueInEveryLanguageAndProposal(): void
    {
        $schema = $this->release() . '/site/schema.php';
        $field = "\\Leporello\\Schema\\Pages::make('ziele', 'Ziele')->of('seite')->max(2)->required()->when('ort', 'anderer')";
        self::replaceIn($schema, "Text::make('raum', 'Raum')", "$field, Text::make('zusatz', 'Zusatz')->whenFilled('ziele'), Text::make('raum', 'Raum')");
        $this->rebuild();
        $this->kurs(['ort' => 'anderer', 'ortsname' => 'Hafen']);
        self::assertStringContainsString('ziele', (string) json_encode($this->check()[0]));
        $this->connectAssistant('anna@backstube-moewe.test', 'Sauerteig seit 1987');
        $rules = self::at($this->tool('get_schema', ['template' => 'termin']), 'schema', 'properties', 'ziele');
        self::assertSame(2, self::at($rules, 'anyOf', 0, 'maxItems'));
        self::assertSame(true, self::at($rules, 'anyOf', 0, 'uniqueItems'));
        self::assertStringContainsString('seite', self::str(self::at($rules, 'description')));
        $set = ['op' => 'set', 'page' => self::KURS, 'field' => 'ziele'];
        $kontakt = 'pg_01JFQ9K0NTAKT0000000000000';
        $termine = 'pg_01JFQ9TERM0000000000000000';
        foreach ([[], $kontakt, ['pg_bad'], [$kontakt, $kontakt], [$kontakt, $termine, self::KURS]] as $invalid) {
            $this->refusal([$set + ['value' => $invalid]]);
        }
        self::assertStringContainsString('expected seite', $this->refusal([$set + ['value' => [self::KURS]]]));
        $ids = [$termine, $kontakt];
        $this->refusal([$set + ['lang' => 'en', 'value' => $ids]]);
        $this->publish([[self::KURS, 'ziele', null, $ids]]);
        $proposal = $this->tool('propose_change', ['note' => 'Kontakt zuerst', 'changes' => [$set + ['value' => array_reverse($ids)]]]);
        self::assertSame($ids, self::at($proposal, 'changes', 0, 'before'));
        self::assertSame(array_reverse($ids), self::at($proposal, 'changes', 0, 'after'));
    }

    public function testAnAssistantIsToldWhenAFieldShowsAndCannotFillAHiddenOne(): void
    {
        $this->kurs(['ort' => 'backstube', 'ortsname' => null]);
        $this->connectAssistant('anna@backstube-moewe.test', 'Sauerteig seit 1987');

        $fields = array_column(self::array($this->tool('get_page', ['page' => self::KURS])['fields']), null, 'path');
        self::assertSame('text, one line, required, shown and settable only while ort is anderer, translatable', self::at($fields, 'ortsname', 'rules'));
        self::assertSame('a list of any of mo (Montag), mi (Mittwoch), fr (Freitag)', self::at($fields, 'tage', 'rules'));
        self::assertSame([], (array) self::at($fields, 'ortsname', 'translations'), 'Nothing to translate while it is hidden.');
        $schema = $this->tool('get_schema', ['template' => 'termin']);
        self::assertSame(['type' => 'null'], self::at($schema, 'schema', 'properties', 'ortsname', 'anyOf', 1), 'It may be empty.');

        self::assertSame(
            'changes[0].field (Name des Ortes): is hidden, so no visitor would see the value: its rules in get_page say when it shows; change that Field too, or leave this one out',
            $this->refusal([['op' => 'set', 'page' => self::KURS, 'field' => 'ortsname', 'value' => 'Rathaus']]),
        );
        self::assertSame('changes[0].fields.ortsname (Name des Ortes): is hidden, so no visitor would see the value: its rules in get_page say when it shows; change that Field too, or leave this one out', $this->refusal([
            ['op' => 'add_section', 'page' => 'backstube', 'type' => 'hero', 'variant' => 'schlicht', 'tone' => 'hell', 'fields' => ['titel' => 'Neu', 'ortsname' => 'Rathaus']],
        ]));
        self::assertSame('changes[0]: ' . self::HERO . '/ortsname is required', $this->refusal([['op' => 'set', 'page' => 'backstube', 'field' => self::HERO . '/ort', 'value' => 'anderer']]));

        $proposal = $this->tool('propose_change', ['note' => 'Neuer Ort', 'changes' => [
            ['op' => 'set', 'page' => self::KURS, 'field' => 'ortsname', 'value' => 'Rathaus'],
            ['op' => 'set', 'page' => self::KURS, 'field' => 'ort', 'value' => 'anderer'],
            ['op' => 'set', 'page' => self::KURS, 'field' => 'tage', 'value' => ['fr', 'mo']],
        ]]);
        self::assertSame(['mo', 'fr'], self::at($proposal, 'changes', 2, 'after'), "In the Schema's order.");
    }

    /** @return iterable<string, array{array<string, mixed>, string}> an operation, and where it fills what nobody sees */
    public static function hiddenValues(): iterable
    {
        $rows = [['fields' => ['art' => 'x', 'notiz' => 'Verdeckt']]];
        yield 'in a list' => [['op' => 'set', 'page' => self::KURS, 'field' => 'reihen', 'value' => $rows], '~changes\[0\]\.value/it_\w+/notiz \(Notiz\): is hidden~'];
        yield 'in a list of a new Section' => [['op' => 'add_section', 'page' => 'backstube', 'type' => 'hero', 'variant' => 'schlicht', 'tone' => 'hell', 'fields' => ['titel' => 'Neu', 'reihen' => $rows]], '~changes\[0\]\.fields\.reihen/it_\w+/notiz \(Notiz\): is hidden~'];
        $new = ['op' => 'create_page', 'template' => 'termin', 'path' => 'termine/neu'];
        $fields = ['title' => 'Neu', 'bild' => 'md_01JFQB00000000000000000000', 'start' => '2027-03-27T10:00', 'ort' => 'backstube'];
        yield 'on a new Page' => [$new + ['fields' => ['ortsname' => 'Rathaus'] + $fields], '~changes\[0\]\.fields\.ortsname \(Name des Ortes\): is hidden~'];
        yield 'in a list on a new Page' => [$new + ['fields' => ['reihen' => $rows] + $fields], '~changes\[0\]\.fields\.reihen/it_\w+/notiz \(Notiz\): is hidden~'];
        yield 'in a Translation of a new Page' => [$new + ['fields' => $fields, 'translations' => ['en' => ['ortsname' => 'Town hall']]], '~changes\[0\]\.translations\.en\.ortsname \(Name des Ortes\): is hidden~'];
    }

    /** @param array<string, mixed> $change */
    #[DataProvider('hiddenValues')]
    public function testAnAssistantFillsNoHiddenFieldWhereverItLies(array $change, string $message): void
    {
        $this->withRows();

        self::assertMatchesRegularExpression($message, $this->refusal([$change]));
    }

    public function testAnAssistantSetsAListAroundAValueThatWasHiddenBefore(): void
    {
        $this->withRows();
        $row = static fn (string $art, string $notiz): array => [['id' => 'it_01JFQ9R0W00000000000000000', 'fields' => ['art' => $art, 'notiz' => $notiz]]];
        $this->kurs(['ort' => 'backstube', 'reihen' => $row('y', 'Alt')]);
        $set = ['op' => 'set', 'page' => self::KURS, 'field' => 'reihen'];

        self::assertStringContainsString('is hidden', $this->refusal([$set + ['value' => $row('x', 'Neu')]]));
        $this->tool('propose_change', ['note' => 'Andere Art', 'changes' => [$set + ['value' => $row('x', 'Alt')]]]);
        // A Field that starts with a value holds it on a new Page too, though it is hidden there.
        $this->tool('propose_change', ['note' => 'Neu', 'changes' => [['op' => 'create_page', 'template' => 'termin', 'path' => 'termine/neu', 'fields' => ['title' => 'Neu', 'bild' => 'md_01JFQB00000000000000000000', 'start' => '2027-03-27T10:00', 'ort' => 'backstube']]]]);
    }

    /** What rests in a hidden Field is nobody's concern until it shows, and then Publish names it. */
    public function testAHiddenValueThatBreaksARuleIsRefusedOnceItShows(): void
    {
        $this->kurs(['ort' => 'backstube', 'ortsname' => 12345]);
        self::assertSame([[], []], $this->check());
        self::assertStringContainsString('<p>Ort: Backstube//ohne/.</p>', $this->get('/termine/brotbackkurs/')['body']);

        self::assertSame(
            [['page' => self::KURS, 'field' => 'ortsname', 'message' => 'must be a string, got 12345', 'code' => 'invalidValue']],
            $this->publishAnswer([[self::KURS, 'ort', 'backstube', 'anderer']])['problems'] ?? null,
        );
    }

    /** Gives the course and the hero a list whose entries have a Field that shows by another, and the course one that starts with a value. */
    private function withRows(): void
    {
        $schema = $this->release() . '/site/schema.php';
        $rows = "\\Leporello\\Schema\\Items::make('reihen', 'Reihen')->fields(Select::make('art', 'Art')->options(x: 'X', y: 'Y'), Text::make('notiz', 'Notiz')->when('art', 'y')),";
        self::replaceIn($schema, "Text::make('raum', 'Raum')", "$rows Text::make('gruss', 'Gruß')->default('Moin')->when('ort', 'anderer'), Text::make('raum', 'Raum')");
        self::replaceIn($schema, "Text::make('titel', 'Überschrift')->required()->maxLength(70),", "Text::make('titel', 'Überschrift')->required()->maxLength(70), $rows");
        $this->rebuild();
        $this->connectAssistant('anna@backstube-moewe.test', 'Sauerteig seit 1987');
    }

    public function testAnAssistantSetsAColourAndLeavesTheToneOfASectionThatHasNoneOfItsOwn(): void
    {
        $schema = $this->release() . '/site/schema.php';
        self::replaceIn($schema, "->variants(normal: 'Normal', zentriert: 'Zentriert')\n            ->tones('hell')", "->variants(normal: 'Normal', zentriert: 'Zentriert')");
        self::replaceIn($schema, '    ->kit(', "    ->colours(blau: '#1e3a4c')\n    ->kit(");
        self::replaceIn($schema, "Text::make('titel', 'Überschrift')->required()->maxLength(70),", "Text::make('titel', 'Überschrift')->required()->maxLength(70), \\Leporello\\Schema\\Colour::make('farbe', 'Farbe')->options(blau: 'Blau')->free(),");
        $this->rebuild();
        $this->connectAssistant('anna@backstube-moewe.test', 'Sauerteig seit 1987');
        $text = 'inhalt/se_01JFQA0TXT0000000000000000';

        $page = $this->tool('get_page', ['page' => 'backstube']);
        self::assertSame([null, []], [self::at($page, 'sections', 2, 'tone'), self::at($page, 'sections', 2, 'tones')]);
        self::assertSame('one of the colours blau (Blau), or a colour as #rrggbb', self::at(array_column(self::array($page['fields']), null, 'path'), self::HERO . '/farbe', 'rules'));
        self::assertSame(['type' => 'null', 'description' => 'It takes the tone of its page.'], self::at($this->tool('get_schema', ['sectionType' => 'text']), 'schema', 'properties', 'tone'));

        $refused = 'the Section type has no Tones of its own: its Sections take the Tone of the Page';
        self::assertSame("changes[0].field: $refused", $this->refusal([['op' => 'set', 'page' => 'backstube', 'field' => "$text/\$tone", 'value' => 'hell']]));
        self::assertSame("changes[0].tone: $refused", $this->refusal([['op' => 'add_section', 'page' => 'backstube', 'type' => 'text', 'variant' => 'normal', 'tone' => 'hell', 'fields' => ['text' => 'Neu']]]));
        self::assertSame('changes[0].value (Farbe): must be one of blau or a colour as #rrggbb, got "rot"', $this->refusal([['op' => 'set', 'page' => 'backstube', 'field' => self::HERO . '/farbe', 'value' => 'rot']]));
        $proposal = $this->tool('propose_change', ['note' => 'Farbe', 'changes' => [
            ['op' => 'set', 'page' => 'backstube', 'field' => self::HERO . '/farbe', 'value' => 'blau'],
            ['op' => 'add_section', 'page' => 'backstube', 'type' => 'text', 'variant' => 'normal', 'fields' => ['text' => 'Neu']],
        ]]);
        self::assertSame(['blau', null], [self::at($proposal, 'changes', 0, 'after'), self::at($proposal, 'changes', 1, 'after', 'tone')]);
    }

    public function testSeveralOptionsReachTheTemplateAsAList(): void
    {
        $this->kurs(['tage' => ['mo', 'fr']]);

        self::assertStringContainsString('<p>Tage: Montag, Freitag.</p>', $this->get('/termine/brotbackkurs/')['body']);
        self::assertSame(0, $this->leporello(['check'], self::REAL_PHPSTAN)[0], 'PHPStan knows the list and its enum.');
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function wrongOptions(): iterable
    {
        yield 'one alone' => ['mo', 'must be a list of options of mo, mi, fr, got "mo"'];
        yield 'one it does not have' => [['mo', 'so'], 'may hold only mo, mi, fr, got "so"'];
        yield 'one twice' => [['mo', 'mo'], 'holds an option twice'];
    }

    #[DataProvider('wrongOptions')]
    public function testCheckNamesOptionsTheSelectDoesNotTake(mixed $value, string $message): void
    {
        $this->kurs(['tage' => $value]);

        self::assertSame([$message], array_column($this->check()[0], 'message'));
    }

    /** @return iterable<string, array{string, string}> a Field and what is wrong with when it shows */
    public static function wrongConditions(): iterable
    {
        yield 'a Field below it' => ["Text::make('neu', 'Neu')->when('ort', 'anderer')", 'shows by ort, which is no select and no toggle above it among the same Fields'];
        yield 'a text' => ["Text::make('neu', 'Neu')->when('title', 'anderer')", 'shows by title, which is no select and no toggle above it among the same Fields'];
        yield 'a value it never has' => ["Toggle::make('an', 'An'), Text::make('neu', 'Neu')->when('an', 'ja')", 'shows when an is "ja", which it never is'];
        yield 'no value' => ["Toggle::make('an', 'An'), Text::make('neu', 'Neu')->when('an')", "names no value of an to show at, as in when('an', true)"];
        yield 'a filled Field below it' => ["Text::make('neu', 'Neu')->whenFilled('anmeldung')", 'shows once anmeldung is filled, which is no link, pages, image or file above it among the same Fields'];
        yield 'a filled text' => ["Text::make('neu', 'Neu')->whenFilled('title')", 'shows once title is filled, which is no link, pages, image or file above it among the same Fields'];
        yield 'one value of a link' => ["Link::make('video', 'Video'), Text::make('neu', 'Neu')->when('video', 'https://example.org')", 'shows by video, which is no select and no toggle above it among the same Fields'];
        yield 'a stack of Sections' => ["Toggle::make('an', 'An'), Sections::make('neu', 'Neu')->allow('text')->when('an', true)", 'is a sections Field, which always shows: call when() on the Fields of its Section types'];
    }

    #[DataProvider('wrongConditions')]
    public function testCheckNamesAConditionThatCannotBe(string $fields, string $message): void
    {
        self::replaceIn($this->release() . '/site/schema.php', "Template::make('termin', 'Termin')->fields(\n            \$titel(),", "Template::make('termin', 'Termin')->fields(\n            \$titel(), $fields,");

        self::assertSame([['path' => 'templates/termin/neu', 'message' => $message]], self::decode($this->leporello(['check'])[1])['schema']);
    }

    public function testAFieldNewlyRequiredIsMissingOnlyWhereItShows(): void
    {
        self::replaceIn($this->release() . '/site/schema.php', "Template::make('termin', 'Termin')->fields(\n            \$titel(),", "Template::make('termin', 'Termin')->fields(\n            \$titel(), Toggle::make('an', 'An'), Text::make('neu', 'Neu')->required()->when('an', true), Text::make('immer', 'Immer')->required(),");

        self::assertSame(['templates/termin/immer'], array_column(self::array(self::decode($this->leporello(['schema:diff'])[1])['missing']), 'schema'));
    }

    /**
     * Gives the course these values, and Translations made from them.
     *
     * @param array<string, mixed> $values
     * @param array<string, string> $english
     */
    private function kurs(array $values, array $english = []): void
    {
        $file = 'content/termine/brotbackkurs/page.json';
        $page = self::decode($this->read($file));
        $page['fields'] = $values + self::array($page['fields']);
        $page['translations'] = ['en' => array_map(static fn (string $value): array => ['value' => $value, 'source' => '0123456789abcdef'], $english)];
        if ($english === []) {
            unset($page['translations']);
        }
        file_put_contents("$this->site/$file", json_encode($page, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT) . "\n");
    }

    /** @return array{list<array<mixed>>, list<array<mixed>>} what `check` says of the Content, and which Translations are stale */
    private function check(): array
    {
        $found = self::decode($this->leporello(['check'])[1]);
        self::assertIsArray($found['content'] ?? null, (string) json_encode($found));

        /** @var array{list<array<mixed>>, list<array<mixed>>} */
        return [$found['content'], $found['stale'] ?? []];
    }

    /** @param list<array{string, string, mixed, mixed}> $changes each a Page, a Field, and its value before and after */
    private function publish(array $changes): void
    {
        self::assertSame('live', $this->publishAnswer($changes)['result']);
    }

    /**
     * @param list<array{string, string, mixed, mixed}> $changes
     * @return array<mixed>
     */
    private function publishAnswer(array $changes): array
    {
        $id = substr(self::SET, 0, -2) . sprintf('%02d', ++$this->sets);
        @mkdir("$this->site/content/.changes/pending", 0777, true);
        file_put_contents("$this->site/content/.changes/pending/$id.json", json_encode([
            'id' => $id, 'status' => 'approved', 'format' => $this->siteFormat(), 'author' => 'user:us_01JFQ8M3XK7T9V2B5N4R6W8Y0Z', 'createdAt' => '2027-12-18T09:12:00Z',
            'changes' => array_map(static fn (array $change): array => array_combine(['page', 'field', 'before', 'after'], $change), $changes),
        ], JSON_THROW_ON_ERROR));

        return self::decode($this->leporello(['publish', $id])[1]);
    }

    /** @param list<array<string, mixed>> $changes */
    private function refusal(array $changes): string
    {
        $result = $this->callTool('propose_change', ['note' => 'Ort', 'changes' => $changes]);
        self::assertTrue($result['isError'] ?? false, (string) json_encode($result));

        return str_replace("Nothing was proposed. Fix these and call propose_change again:\n- ", '', self::str(self::at($result, 'content', 0, 'text')));
    }

    private static function replaceIn(string $file, string $before, string $after): void
    {
        $text = (string) file_get_contents($file);
        self::assertSame(1, substr_count($text, $before), "$before in $file");
        file_put_contents($file, str_replace($before, $after, $text));
    }

    /** @return array<mixed> */
    private static function array(mixed $value): array
    {
        self::assertIsArray($value);

        return $value;
    }

    private static function at(mixed $value, string|int ...$path): mixed
    {
        foreach ($path as $key) {
            $value = self::array($value)[$key] ?? null;
        }

        return $value;
    }

    private function rebuild(): void
    {
        [$exitCode, $stdout] = $this->leporello(['build']);
        self::assertSame(0, $exitCode, $stdout);
    }
}
