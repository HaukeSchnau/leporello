<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Seam 2, and seam 1 for `schema:diff`: an update of the Site removes a Field, a Section type or a list's
 * sub-field that Content and pending Change sets still hold a value for. What lies on the live Page anyway
 * keeps nobody from editing what is around it, and what someone typed there is named and never goes live unseen.
 */
final class RemovedFieldTest extends TestCase
{
    use Editors;
    use FirstAdmin;
    use PanelClient;
    use SecondFactorLogin;
    use Webspace {
        setUp as private setUpWebspace;
    }

    private const string BACKSTUBE = 'pg_01JFQ9ABSCHN1TTE0000000000';
    private const string HERO = 'inhalt/se_01JFQA0HER0000000000000000';
    private const string ZEITEN = 'inhalt/se_01JFQA0ZTS0000000000000000/zeiten';
    private const string TEXT = 'inhalt/se_01JFQA0TXT0000000000000000/text';
    private const string MO_FR = 'it_01JFQA0Z1T0000000000000000';
    private const string SO = 'it_01JFQA0Z2T0000000000000000';

    /** What the update removes: each a piece of the fixture's schema.php and what stands there afterwards. */
    private const array RAUM = ["            Text::make('raum', 'Raum')->translatable(false),\n", ''];
    private const array ZEIT = ["Text::make('zeit', 'Uhrzeit')->help('Leer heißt geschlossen.'),\n", ''];
    private const array ZIEL = ["Link::make('ziel', 'Mehr dazu'),\n", ''];
    private const array EMBEDS = ["->headingLevels(2, 3)->embeds('hinweis')", '->headingLevels(2, 3)'];
    private const array HERO_TYPE = ["allow('hero', 'oeffnungszeiten', 'text')", "allow('oeffnungszeiten', 'text')"];

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->createFirstAdmin(self::EMAIL, self::PASSWORD);
        $this->anna = $this->logIn();
    }

    public function testAListAndARichTextAroundALeftoverCanStillBeEditedAndPublished(): void
    {
        $this->update(self::ZEIT, self::ZIEL);
        $times = [self::item(self::MO_FR, 'Montag bis Freitag', '7–18 Uhr'), self::item(self::SO, 'So', null), ['id' => 'it_01JFQZ00000000000000000001', 'fields' => ['tage' => 'Sa']]];
        $text = $this->valueOf(self::TEXT);
        $text['content'] = [...(array) $text['content'], ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Und Kuchen.']]]];

        $saved = $this->save([self::ZEITEN => $times, self::TEXT => $text]);

        self::assertSame(200, $saved['status'], $saved['body']);
        $published = $this->api('POST', 'pages/' . self::BACKSTUBE . '/change-set/publish', ['rev' => 1]);
        self::assertSame(200, $published['status'], $published['body']);
        self::assertSame([['tage' => 'Montag bis Freitag', 'zeit' => '7–18 Uhr'], ['tage' => 'So', 'zeit' => null], ['tage' => 'Sa']], array_column($this->valueOf(self::ZEITEN), 'fields'));
    }

    public function testATextIsEditedAroundAnEmbedItsFieldTakesNoMore(): void
    {
        $this->update(self::EMBEDS);
        $text = $this->valueOf(self::TEXT);
        $text['content'] = [...(array) $text['content'], ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Und Kuchen.']]]];

        $saved = $this->save([self::TEXT => $text]);

        self::assertSame(200, $saved['status'], $saved['body']);
        $published = $this->api('POST', 'pages/' . self::BACKSTUBE . '/change-set/publish', ['rev' => 1]);
        self::assertSame(200, $published['status'], $published['body']);
        self::assertEquals($text, $this->valueOf(self::TEXT));

        // A second one is not on the Page yet, so it is refused at its place.
        $text['content'][] = ['type' => 'embed', 'attrs' => ['id' => 'em_01JFQZ00000000000000000001', 'type' => 'hinweis', 'fields' => ['text' => 'Neu']]];
        $refused = $this->save([self::TEXT => $text]);
        self::assertSame([[self::TEXT . '/em_01JFQZ00000000000000000001', 'unknownField']], array_map(static fn (mixed $problem): array => is_array($problem) ? [$problem['field'], $problem['code']] : [], (array) (self::body($refused)['problems'] ?? [])));
    }

    public function testWhatSomeoneTypesInASubFieldThatIsGoneIsRefusedAtItsPlace(): void
    {
        $this->update(self::ZEIT);

        $saved = $this->save([self::ZEITEN => [self::item(self::MO_FR, 'Mo–Fr', '7–18 Uhr'), self::item(self::SO, 'So', '9–12 Uhr')]]);

        self::assertSame(422, $saved['status'], 'A tab from before the update hears of it instead of losing it.');
        self::assertSame([[self::ZEITEN . '/' . self::SO . '/zeit', 'unknownField']], array_map(static fn (mixed $problem): array => is_array($problem) ? [$problem['field'], $problem['code']] : [], (array) self::body($saved)['problems']));
    }

    public function testAPageKeepsASectionWhoseTypeIsGoneWhileTheOthersAreEdited(): void
    {
        $this->update(self::HERO_TYPE);

        $saved = $this->save(['inhalt/$order' => ['se_01JFQA0ZTS0000000000000000', 'se_01JFQA0HER0000000000000000', 'se_01JFQA0TXT0000000000000000'], 'inhalt/se_01JFQA0ZTS0000000000000000/titel' => 'Geöffnet']);

        self::assertSame(200, $saved['status'], $saved['body']);
        self::assertSame(200, $this->api('POST', 'pages/' . self::BACKSTUBE . '/change-set/publish', ['rev' => 1])['status']);
    }

    /** @return iterable<string, array{array{string, string}, array<string, mixed>, list<string>}> what goes, what a set holds and what is lost of it */
    public static function lost(): iterable
    {
        yield 'a Field of a Section type that is gone' => [self::HERO_TYPE, [self::HERO . '/titel' => 'Kuchen vom Hafen'], ['hero']];
        yield 'a sub-field' => [self::ZEIT, [self::ZEITEN => [self::item(self::MO_FR, 'Mo–Fr', '6–18 Uhr'), self::item(self::SO, 'So', null)]], ['zeit']];
        yield 'nothing' => [self::ZEIT, [self::ZEITEN => [self::item(self::MO_FR, 'Werktags', '7–18 Uhr')]], []];
    }

    /**
     * @param array{string, string} $update
     * @param array<string, mixed> $after
     * @param list<string> $lost
     */
    #[DataProvider('lost')]
    public function testAScheduledSetAProposalAndSchemaDiffNameWhatIsLost(array $update, array $after, array $lost): void
    {
        $changes = array_map(fn (string $field, mixed $value): array => ['page' => self::BACKSTUBE, 'field' => $field, 'before' => $field === self::ZEITEN ? $this->valueOf($field) : 'Brot vom Hafen', 'after' => $value], array_keys($after), $after);
        $this->pending('cs_01JFQC0THER000000000000001', ['status' => 'approved', 'author' => 'user:ben', 'publishAt' => '2099-01-01T00:00:00Z'], $changes);
        $this->pending('cs_01JFQC0THER000000000000002', ['status' => 'proposed', 'author' => 'mcp:at_01JFQC0THER000000000000001', 'note' => 'Neu'], $changes);

        $diff = $this->schemaDiff($update);
        $this->update($update);

        self::assertSame($lost, self::first($this->api('GET', 'scheduled'), 'scheduled')['lost']);
        $proposal = self::body($this->api('GET', 'proposals/cs_01JFQC0THER000000000000002'))['proposal'];
        self::assertIsArray($proposal);
        self::assertSame(array_map(static fn (string $name): string => "„{$name}“ gibt es auf der Website nicht mehr. So kann der Vorschlag nicht online gehen: Lehn ihn ab und bitte deinen Assistenten um einen neuen.", $lost), $proposal['obstacles']);
        self::assertSame($lost === [] ? [] : ['approved', 'proposed'], array_column($diff, 'status'));
        self::assertSame($lost === [] ? [] : ['content/.changes/pending/cs_01JFQC0THER000000000000001.json', 'content/.changes/pending/cs_01JFQC0THER000000000000002.json'], array_column($diff, 'file'));
    }

    public function testALanguageThatGoesIsNamedForPagesAndFiles(): void
    {
        $english = static fn (string $record, string $field): array => ['page' => $record, 'field' => $field, 'lang' => 'en', 'before' => null, 'after' => ['value' => 'Bread', 'source' => '0123456789abcdef']];
        foreach ([1 => $english(self::BACKSTUBE, 'title'), 2 => $english('md_01JFQB00000000000000000000', 'alt')] as $n => $change) {
            $this->pending("cs_01JFQC0THER00000000000000$n", ['status' => 'approved', 'author' => 'user:ben', 'publishAt' => '2099-01-01T00:00:00Z'], [$change]);
        }
        $update = ["->languages('de', 'en')", "->languages('de')"];

        self::assertSame(['title', 'alt'], array_column($this->schemaDiff($update), 'field'));
        $this->update($update);
        $scheduled = self::body($this->api('GET', 'scheduled'))['scheduled'];
        self::assertIsArray($scheduled);
        self::assertSame([['Englisch'], ['Englisch']], array_column($scheduled, 'lost'));
    }

    public function testSchemaDiffNamesTheDraftsAnUpdateTakesSomethingFrom(): void
    {
        self::assertSame(200, $this->autosave(0, ['raum' => 'Hafenspeicher', 'title' => 'Kurs am Hafen'])['status']);
        $file = 'content/.changes/pending/' . $this->pendingFiles()[0];

        self::assertSame([['file' => $file, 'status' => 'editing', 'page' => self::KURS, 'field' => 'raum']], $this->schemaDiff(self::RAUM));
    }

    public function testAnAutosaveOfAnotherFieldKeepsWhatIsHeldOfARemovedField(): void
    {
        self::assertSame(200, $this->autosave(0, ['raum' => 'Hafenspeicher', 'title' => 'Kurs am Hafen'])['status']);
        $this->update(self::RAUM);

        // A browser that can keep nothing itself sends the whole draft along, and another Field.
        $saved = $this->autosave(1, ['raum' => 'Hafenspeicher', 'title' => 'Kurs am Hafen', 'untertitel' => 'Mit Blick aufs Wasser']);

        self::assertSame(200, $saved['status'], $saved['body']);
        self::assertSame(['raum' => 'Hafenspeicher', 'title' => 'Kurs am Hafen', 'untertitel' => 'Mit Blick aufs Wasser'], $this->held());
        self::assertSame(422, $this->api('POST', 'pages/' . self::KURS . '/change-set/publish', ['rev' => 2])['status'], 'It never goes live unseen.');
        // What was never saved there is refused as before.
        self::assertSame(422, $this->autosave(2, ['raum' => 'Hafenspeicher', 'preisalt' => 'x'])['status']);

        // Dismissed, it is gone, and the rest goes online.
        $dismissed = $this->autosave(2, ['title' => 'Kurs am Hafen', 'untertitel' => 'Mit Blick aufs Wasser']);
        self::assertSame(200, $dismissed['status'], $dismissed['body']);
        $published = $this->api('POST', 'pages/' . self::KURS . '/change-set/publish', ['rev' => 3]);
        self::assertSame(200, $published['status'], $published['body']);
    }

    public function testAnAutosaveKeepsWhatIsHeldOfATextThatBecameAList(): void
    {
        $this->publishAsAnna(['raum' => null]);
        self::assertSame(200, $this->autosave(0, ['raum' => 'Hafenspeicher'])['status']);
        $this->update([self::RAUM[0], "            Items::make('raum', 'Raum')->fields(Text::make('name', 'Name')),\n"]);

        self::assertSame(200, $this->autosave(1, ['raum' => 'Hafenspeicher', 'untertitel' => 'Mit Blick aufs Wasser'])['status']);
        self::assertSame(['raum' => 'Hafenspeicher', 'untertitel' => 'Mit Blick aufs Wasser'], $this->held());
        self::assertSame(422, $this->api('POST', 'pages/' . self::KURS . '/change-set/publish', ['rev' => 2])['status']);
    }

    public function testANewPageKeepsWhatItsDraftHoldsOfARemovedField(): void
    {
        $created = self::body($this->api('POST', 'pages', ['template' => 'termin', 'path' => 'termine/osterbacken', 'fields' => ['title' => 'Osterbacken', 'raum' => 'Hafenspeicher']]));
        $page = self::stringAt($created, 'id');
        $this->update(self::RAUM);

        $saved = $this->api('PUT', "pages/$page/change-set", ['rev' => 1, 'changes' => [['field' => '$path', 'after' => 'termine/osterbacken'], ['field' => 'title', 'after' => 'Osterbacken'], ['field' => 'raum', 'after' => 'Hafenspeicher'], ['field' => 'untertitel', 'after' => 'Mit Eiern']]]);

        self::assertSame(200, $saved['status'], $saved['body']);
        $held = json_encode($this->held(), JSON_THROW_ON_ERROR);
        self::assertStringContainsString('Hafenspeicher', $held);
        self::assertStringContainsString('Mit Eiern', $held);
        self::assertSame(422, $this->api('POST', "pages/$page/change-set/publish", ['rev' => 2])['status'], 'It never goes live unseen.');
    }

    /** @return array<string, mixed> what the one pending set holds, Field => value */
    private function held(): array
    {
        self::assertCount(1, $this->pendingFiles());
        $held = array_column((array) self::decode($this->read('content/.changes/pending/' . $this->pendingFiles()[0]))['changes'], 'after', 'field');
        ksort($held);

        return array_combine(array_map(strval(...), array_keys($held)), $held);
    }

    /** @param array{string, string} ...$updates */
    private function update(array ...$updates): void
    {
        $file = $this->release() . '/site/schema.php';
        file_put_contents($file, self::changed((string) file_get_contents($file), $updates));
    }

    /**
     * What `schema:diff` says of the pending sets before the update is built.
     *
     * @param array{string, string} $update
     * @return list<array<mixed>>
     */
    private function schemaDiff(array $update): array
    {
        // The builder's repository holds the Schema in site/ and the last build beside it.
        foreach (['site', 'build'] as $folder) {
            symlink($this->release() . "/$folder", "$this->site/$folder");
        }
        $file = $this->release() . '/site/schema.php';
        $php = (string) file_get_contents($file);
        file_put_contents($file, self::changed($php, [$update]));
        [$exitCode, $stdout] = $this->leporello(['schema:diff']);
        file_put_contents($file, $php);
        unlink("$this->site/site");
        unlink("$this->site/build");
        self::assertSame(0, $exitCode, $stdout);

        return array_values(array_filter((array) self::decode($stdout)['pending'], is_array(...)));
    }

    /** @param array<array{string, string}> $updates */
    private static function changed(string $php, array $updates): string
    {
        foreach ($updates as [$before, $after]) {
            self::assertSame(1, substr_count($php, $before), $before);
            $php = str_replace($before, $after, $php);
        }

        return $php;
    }

    /**
     * @param array<string, mixed> $after Field path => value
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function save(array $after): array
    {
        $changes = array_map(static fn (string $field, mixed $value): array => ['field' => $field, 'after' => $value], array_keys($after), $after);

        return $this->api('PUT', 'pages/' . self::BACKSTUBE . '/change-set', ['rev' => 0, 'changes' => $changes]);
    }

    /** @return array{id: string, fields: array<string, ?string>} */
    private static function item(string $id, string $tage, ?string $zeit): array
    {
        return ['id' => $id, 'fields' => ['tage' => $tage, 'zeit' => $zeit]];
    }

    /** @return array<mixed> the live value at a path of the Page with Sections */
    private function valueOf(string $path): array
    {
        [, $section, $part] = explode('/', $path);
        $fields = self::decode($this->read('content/backstube/page.json'))['fields'];
        self::assertIsArray($fields);
        $value = array_column((array) $fields['inhalt'], 'fields', 'id')[$section] ?? null;
        self::assertIsArray($value);

        return (array) $value[$part];
    }

    /**
     * @param array<string, string> $set
     * @param list<array<string, mixed>> $changes
     */
    private function pending(string $id, array $set, array $changes): void
    {
        @mkdir("$this->site/content/.changes/pending");
        file_put_contents("$this->site/content/.changes/pending/$id.json", (string) json_encode(['id' => $id, 'format' => 2] + $set + ['createdAt' => '2027-12-18T09:12:00Z', 'changes' => $changes]));
    }

    /**
     * @param array{status: int, headers: array<string, string>, body: string} $answer
     * @return array<mixed>
     */
    private static function first(array $answer, string $list): array
    {
        self::assertSame(200, $answer['status'], $answer['body']);
        $first = ((array) self::body($answer)[$list])[0] ?? null;
        self::assertIsArray($first);

        return $first;
    }
}
