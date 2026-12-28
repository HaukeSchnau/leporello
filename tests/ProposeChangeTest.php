<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Seam 2: `propose_change` over `/mcp`. An Assistant's operations become one pending Change set
 * with the status `proposed`, and live Content stays as it was.
 */
final class ProposeChangeTest extends TestCase
{
    use SecondFactorLogin;
    use FirstAdmin;
    use McpCalls;
    use Webspace {
        setUp as private setUpWebspace;
    }

    private const string HOME = 'pg_01JFQ9H0ME0000000000000000';
    private const string BACKSTUBE = 'pg_01JFQ9ABSCHN1TTE0000000000';
    private const string KURS = 'pg_01JFQ9BR0T0000000000000000';
    private const string HERO = 'se_01JFQA0HER0000000000000000';
    private const string HOURS = 'se_01JFQA0ZTS0000000000000000';
    private const string TEXT = 'se_01JFQA0TXT0000000000000000';
    private const string MONDAY = 'it_01JFQA0Z1T0000000000000000';
    private const string SUNDAY = 'it_01JFQA0Z2T0000000000000000';
    private const string PHOTO = 'md_01JFQB00000000000000000000';

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->connectAssistant('anna@backstube-moewe.test', 'Sauerteig seit 1987');
    }

    public function testEveryOperationBecomesOneProposedChangeSetWithServerStampedValuesAndLiveContentStaysAsItWas(): void
    {
        $live = $this->liveContent();

        $result = $this->tool('propose_change', [
            'note' => 'Backstube neu sortiert, Osterbacken als Termin',
            'changes' => [
                ['op' => 'set', 'page' => 'backstube', 'field' => 'title', 'value' => 'Unsere Backstube'],
                ['op' => 'add_section', 'page' => self::BACKSTUBE, 'type' => 'text', 'variant' => 'normal', 'tone' => 'hell', 'fields' => ['text' => "## Neu\n\nFrisch aus dem **Ofen**"], 'after' => self::HERO],
                ['op' => 'remove_section', 'page' => 'backstube', 'section' => self::HOURS],
                ['op' => 'move_section', 'page' => 'backstube', 'section' => self::TEXT, 'after' => '$start'],
                ['op' => 'create_page', 'template' => 'termin', 'path' => 'termine/osterbacken', 'fields' => [
                    'title' => 'Osterbacken für Kinder',
                    'teaser' => 'Mit *bunten* Hasen',
                    'bild' => self::PHOTO,
                    'start' => '2027-03-27T10:00',
                ], 'translations' => ['en' => ['title' => 'Easter baking for kids']]],
            ],
        ]);

        $pending = $this->pending();
        self::assertCount(1, $pending, 'One Proposal, one pending file.');
        $id = self::str($result['id']);
        self::assertMatchesRegularExpression('/\Acs_[0-9A-Z]{26}\z/', $id);
        $set = $pending[$id];
        self::assertSame(['id', 'status', 'format', 'author', 'createdAt', 'note', 'changes'], array_keys($set));
        self::assertSame([$id, 'proposed', 2, "mcp:$this->tokenId", 'Backstube neu sortiert, Osterbacken als Termin'], [$set['id'], $set['status'], $set['format'], $set['author'], $set['note']]);
        self::assertMatchesRegularExpression('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ\z/', self::str($set['createdAt']));

        $changes = self::array($set['changes']);
        self::assertCount(6, $changes);
        $new = self::str(self::at($changes, 1, 'after', 'id'));
        $page = self::str(self::at($changes, 3, 'page'));
        self::assertMatchesRegularExpression('/\Ase_[0-9A-Z]{26}\z/', $new, 'The server mints the new Section\'s ID.');
        self::assertMatchesRegularExpression('/\Apg_[0-9A-Z]{26}\z/', $page, 'The server mints the new Page\'s ID.');
        $text = static fn (string $text, string ...$marks): array => ['type' => 'text', ...($marks === [] ? [] : ['marks' => array_map(static fn (string $mark): array => ['type' => $mark], $marks)]), 'text' => $text];
        $hours = self::at(json_decode($live['backstube/page.json'], true), 'fields', 'inhalt', 1);
        $termin = array_fill_keys(['title', 'untertitel', 'raum', 'teaser', 'bild', 'anmeldung', 'start', 'ende', 'einlass', 'preis', 'plaetze', 'kategorie', 'ausgebucht', 'telefon', 'email'], null);
        self::assertSame([
            ['page' => self::BACKSTUBE, 'field' => 'title', 'before' => 'Über die Backstube', 'after' => 'Unsere Backstube'],
            ['page' => self::BACKSTUBE, 'field' => "inhalt/$new", 'before' => null, 'after' => [
                'id' => $new, 'type' => 'text', 'variant' => 'normal', 'tone' => 'hell',
                'fields' => ['text' => ['type' => 'doc', 'content' => [
                    ['type' => 'heading', 'attrs' => ['level' => 2], 'content' => [$text('Neu')]],
                    ['type' => 'paragraph', 'content' => [$text('Frisch aus dem '), $text('Ofen', 'bold')]],
                ]]],
            ]],
            ['page' => self::BACKSTUBE, 'field' => 'inhalt/' . self::HOURS, 'before' => $hours, 'after' => null],
            ['page' => $page, 'field' => '$page', 'before' => null, 'after' => [
                'format' => 2, 'id' => $page, 'template' => 'termin', 'status' => 'listed',
                'fields' => array_replace($termin, [
                    'title' => 'Osterbacken für Kinder',
                    'teaser' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [$text('Mit '), $text('bunten', 'italic'), $text(' Hasen')]]]],
                    'bild' => self::PHOTO,
                    'start' => '2027-03-27T10:00',
                ]),
                'translations' => ['en' => ['title' => ['value' => 'Easter baking for kids', 'source' => self::source('Osterbacken für Kinder')]]],
            ]],
            ['page' => $page, 'field' => '$path', 'before' => null, 'after' => 'termine/osterbacken'],
            ['page' => self::BACKSTUBE, 'field' => 'inhalt/$order', 'before' => [self::HERO, self::HOURS, self::TEXT], 'after' => [self::TEXT, self::HERO, $new]],
        ], $changes);

        self::assertSame($live, $this->liveContent(), 'A Proposal never touches live Content.');
        $backstube = array_column(self::array($this->tool('get_page', ['page' => 'backstube'])['fields']), 'value', 'path');
        self::assertSame('Über die Backstube', $backstube['title']);
        self::assertSame([$id], $this->tool('get_page', ['page' => 'backstube'])['pendingProposals']);
    }

    public function testAProposalPublishesAsItWasProposed(): void
    {
        $id = self::str($this->tool('propose_change', ['note' => 'Neuer Abschnitt', 'changes' => [
            ['op' => 'add_section', 'page' => 'backstube', 'type' => 'hero', 'variant' => 'schlicht', 'tone' => 'hell', 'fields' => ['titel' => 'Willkommen']],
            ['op' => 'move_section', 'page' => 'backstube', 'section' => self::HERO, 'after' => self::TEXT],
        ]])['id']);

        [$exitCode, $stdout] = $this->leporello(['publish', $id]);

        self::assertSame(0, $exitCode, $stdout);
        self::assertSame('live', self::decode($stdout)['result'] ?? null, $stdout);
        $sections = self::array($this->tool('get_page', ['page' => 'backstube'])['sections']);
        self::assertSame([self::HOURS, self::TEXT, self::HERO], array_slice(array_column($sections, 'id'), 0, 3));
        self::assertSame(['hero', 'schlicht', 'hell'], [self::at($sections, 3, 'type'), self::at($sections, 3, 'variant'), self::at($sections, 3, 'tone')], 'A Section added with no after goes last.');
    }

    public function testAPageThatChangedSinceTheAssistantReadItIsReadAgainBeforeAnythingIsProposed(): void
    {
        $version = self::str($this->tool('get_page', ['page' => 'backstube'])['version']);
        $set = ['op' => 'set', 'page' => 'backstube', 'field' => 'title', 'value' => 'Unsere Backstube am Hafen', 'version' => $version];
        $file = "$this->site/content/backstube/page.json";
        file_put_contents($file, str_replace('"Über die Backstube"', '"Über uns"', (string) file_get_contents($file)));

        $error = $this->toolError('propose_change', ['note' => 'Neuer Titel', 'changes' => [
            $set,
            ['op' => 'move_section', 'page' => 'backstube', 'section' => self::TEXT, 'after' => '$start', 'version' => $version],
        ]]);

        self::assertSame("Nothing was proposed. Fix these and call propose_change again:\n- changes[0].version: the page backstube changed since you read it; call get_page again and propose on what it says now", $error, 'Once per page.');
        self::assertSame([], $this->pending());

        $again = self::str($this->tool('get_page', ['page' => 'backstube'])['version']);
        self::assertNotSame($version, $again);
        $result = $this->tool('propose_change', ['note' => 'Neuer Titel', 'changes' => [['version' => $again] + $set]]);
        self::assertSame('Über uns', self::at($result, 'changes', 0, 'before'));
    }

    public function testAChangeOfAPageTheAssistantNeverReadIsRefused(): void
    {
        $response = $this->mcp('tools/call', ['name' => 'propose_change', 'arguments' => ['note' => 'Neuer Titel', 'changes' => [['op' => 'set', 'page' => 'backstube', 'field' => 'title', 'value' => 'Backstube']]]]);

        self::assertTrue(self::at($response, 'result', 'isError'));
        self::assertStringContainsString('- changes[0].version: the version get_page gave with the page', self::str(self::at($response, 'result', 'content', 0, 'text')));
        self::assertSame([], $this->pending());
    }

    public function testTheResultCarriesTheReviewUrlAndAGermanMessageThatSaysDu(): void
    {
        $response = $this->callTool('propose_change', ['note' => 'Kürzerer Titel', 'changes' => [['op' => 'set', 'page' => 'home', 'field' => 'title', 'value' => 'Backstube Möwe']]]);

        self::assertFalse($response['isError']);
        $result = self::array($response['structuredContent']);
        $id = self::str($result['id']);
        $url = "https://backstube-moewe.test/panel/vorschlaege/$id";
        self::assertSame($url, $result['reviewUrl']);
        self::assertSame("Ich habe deinen Vorschlag gespeichert. Auf der Website ändert sich erst etwas, wenn du ihn freigibst: $url", $result['message']);
        self::assertSame(['proposed', 'Kürzerer Titel', null, null], [$result['status'], $result['note'], $result['publishAt'], $result['revertAt']]);
        self::assertSame([['page' => self::HOME, 'field' => 'title', 'label' => 'Titel', 'before' => 'Backstube Möwe – Brot & Kuchen', 'after' => 'Backstube Möwe']], $result['changes']);
        self::assertSame([['type' => 'text', 'text' => json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION)]], $response['content']);
    }

    public function testAScheduledProposalSaysWhenItGoesLiveAndWhenItIsUndone(): void
    {
        $result = $this->tool('propose_change', [
            'note' => 'Weihnachtsöffnungszeiten',
            'publishAt' => '2027-12-20T00:00:00+01:00',
            'revertAt' => '2028-01-02T00:00:00Z',
            'changes' => [['op' => 'set', 'page' => 'home', 'field' => 'title', 'value' => 'Frohe Weihnachten']],
        ]);

        $set = $this->pending()[self::str($result['id'])];
        self::assertSame(['2027-12-19T23:00:00Z', '2028-01-02T00:00:00Z'], [$set['publishAt'], $set['revertAt']], 'Stored in UTC.');
        self::assertSame(['2027-12-19T23:00:00Z', '2028-01-02T00:00:00Z'], [$result['publishAt'], $result['revertAt']]);
        self::assertStringEndsWith('Nimmt ihn jemand an, geht er am 20.12.2027 um 00:00 Uhr live und wird am 02.01.2028 um 01:00 Uhr wieder zurückgenommen.', self::str($result['message']));

        $error = $this->toolError('propose_change', [
            'note' => 'Falsch herum',
            'publishAt' => '2027-12-20T00:00:00Z',
            'revertAt' => '2027-12-19T00:00:00Z',
            'changes' => [['op' => 'set', 'page' => 'home', 'field' => 'title', 'value' => 'Frohe Weihnachten']],
        ]);
        self::assertStringContainsString('- revertAt: must come after publishAt', $error);
        self::assertStringContainsString('- publishAt: must be in the future', $this->toolError('propose_change', [
            'note' => 'Vorbei', 'publishAt' => '2020-01-01T00:00:00Z', 'changes' => [['op' => 'set', 'page' => 'home', 'field' => 'title', 'value' => 'Alt']],
        ]));
        self::assertStringContainsString('- publishAt: a date and time with its offset', $this->toolError('propose_change', [
            'note' => 'Ohne Zone', 'publishAt' => '2027-12-20T00:00', 'changes' => [['op' => 'set', 'page' => 'home', 'field' => 'title', 'value' => 'Neu']],
        ]));
    }

    public function testFourBadChangesComeBackAsOneErrorListAndNothingIsWritten(): void
    {
        $live = $this->liveContent();

        $error = $this->toolError('propose_change', ['note' => 'Vier Fehler', 'changes' => [
            ['op' => 'set', 'page' => 'home', 'field' => 'title', 'value' => str_repeat('Brot ', 15)],
            ['op' => 'set', 'page' => 'termine/brotbackkurs', 'field' => 'teaser', 'value' => "1. Mehl\n2. Wasser"],
            ['op' => 'add_section', 'page' => 'backstube', 'type' => 'zitat', 'variant' => 'gross', 'tone' => 'hell', 'fields' => ['text' => 'Gutes Brot braucht Zeit.']],
            ['op' => 'set', 'page' => self::KURS, 'field' => 'start', 'lang' => 'en', 'value' => '2027-02-14T10:00'],
        ]]);

        self::assertSame(<<<'TEXT'
            Nothing was proposed. Fix these and call propose_change again:
            - changes[0].value (Titel): at most 70 characters, got 75
            - changes[1].value (Kurztext): block 1: "1. " lists are not allowed here; allowed: paragraphs, # headings, "- " lists
            - changes[2].type: "zitat" is not allowed in inhalt; allowed: hero, oeffnungszeiten, text
            - changes[3]: "start" is not translatable; it is the same in every language
            TEXT, $error);
        self::assertSame([], $this->pending(), 'Nothing is written.');
        self::assertSame($live, $this->liveContent());
    }

    public function testEveryProblemNamesWhereItIs(): void
    {
        $error = $this->toolError('propose_change', ['note' => '', 'publishAt' => 'morgen', 'extra' => 1, 'changes' => [
            ['op' => 'rename', 'page' => 'home'],
            ['op' => 'set', 'page' => 'gibt-es-nicht', 'field' => 'title', 'value' => 'x'],
            ['op' => 'set', 'page' => 'home', 'field' => 'titel', 'value' => 'x'],
            ['op' => 'set', 'page' => 'home', 'field' => 'title', 'lang' => 'fr', 'value' => 'Boulangerie'],
            ['op' => 'set', 'page' => 'backstube', 'field' => 'inhalt', 'value' => []],
            ['op' => 'set', 'page' => 'backstube', 'field' => 'inhalt/' . self::HOURS . '/zeiten/' . self::MONDAY . '/tage', 'value' => 'Mo–Sa'],
            ['op' => 'set', 'page' => 'home', 'field' => 'title', 'value' => 'Eins', 'colour' => 'rot'],
            ['op' => 'remove_section', 'page' => 'backstube', 'section' => 'se_01JFQA0N1CHTDA000000000000'],
            ['op' => 'move_section', 'page' => 'backstube', 'section' => self::TEXT, 'after' => 'se_01JFQA0N1CHTDA000000000000'],
            ['op' => 'create_page', 'template' => 'termin', 'path' => 'termine', 'fields' => []],
            ['op' => 'create_page', 'template' => 'seite', 'path' => 'nirgends/neu', 'fields' => ['title' => 'Neu']],
            ['op' => 'create_page', 'template' => 'gibt-es-nicht', 'path' => 'neu', 'fields' => []],
            ['op' => 'set', 'page' => 'termine/brotbackkurs', 'field' => 'teaser', 'value' => '**offen'],
        ]]);

        foreach ([
            '- note: one sentence for the person who reviews the Proposal, at most 200 characters',
            '- publishAt: a date and time with its offset, such as 2027-12-20T00:00:00+01:00',
            '- propose_change takes note, changes, publishAt and revertAt, not extra',
            '- changes[0].op: one of set, add_section, remove_section, move_section, create_page',
            '- changes[1].page: no page has the id or path gibt-es-nicht; get_site lists every page',
            '- changes[2].field: titel is not a Field of the Template seite',
            '- changes[3].lang: the Site is in de and translates into en',
            '- changes[4].field: a sections Field changes through add_section, remove_section and move_section',
            '- changes[5].field: inhalt/' . self::HOURS . '/zeiten/' . self::MONDAY . '/tage is not a Field path: a list inside a Section is set as one value, and only Translations address its items.',
            '- changes[6]: set takes op, page, version, field, lang and value, not colour',
            '- changes[7].section: inhalt holds no Section se_01JFQA0N1CHTDA000000000000',
            '- changes[8].after: inhalt holds no Section se_01JFQA0N1CHTDA000000000000; give a Section ID, $start or $end',
            '- changes[9].path: a page at termine exists already',
            '- changes[10].path: no page at nirgends to hold it',
            '- changes[11].template: one of seite, termin, abschnitte, angebot, artikel',
            '- changes[12].value (Kurztext): ',
        ] as $line) {
            self::assertStringContainsString($line, $error);
        }
        self::assertSame([], $this->pending());
    }

    public function testANewPageTakesAnEnglishSlugAsItsTranslation(): void
    {
        $this->tool('propose_change', ['note' => 'Osterbacken auf Englisch', 'changes' => [
            ['op' => 'create_page', 'template' => 'seite', 'path' => 'termine/osterbacken', 'fields' => ['title' => 'Osterbacken'],
                'translations' => ['en' => ['title' => 'Easter baking', '$slug' => 'easter-baking']]],
        ]]);
        $error = $this->toolError('propose_change', ['note' => 'Kaputt', 'changes' => [
            ['op' => 'create_page', 'template' => 'seite', 'path' => 'neu', 'fields' => ['title' => 'Neu'], 'translations' => ['en' => ['$slug' => 'Easter Baking']]],
        ]]);

        $page = self::at(array_values($this->pending())[0], 'changes', 0, 'after');
        $source = static fn (string $german): string => substr(hash('sha256', (string) json_encode($german, JSON_UNESCAPED_UNICODE)), 0, 16);
        self::assertSame(['en' => [
            'title' => ['value' => 'Easter baking', 'source' => $source('Osterbacken')],
            '$slug' => ['value' => 'easter-baking', 'source' => $source('osterbacken')],
        ]], self::at($page, 'translations'), 'A slug\'s source is the German slug it stands for.');
        self::assertStringContainsString('- changes[0].translations.en.$slug: a slug is lower-case letters and digits joined by single hyphens, such as easter-baking', $error);
    }

    public function testMarkdownIsCheckedAgainstTheFieldsNodesMarksHeadingLevelsAndLinkSchemes(): void
    {
        $text = 'inhalt/' . self::TEXT . '/text';
        foreach ([
            '*kursiv*' => 'block 1: *italic* is not allowed here; allowed: **bold**, [links](url)',
            '# Eins' => 'block 1: # headings are not allowed; allowed: ## ###',
            "- eins\n- zwei" => 'block 1: "- " lists are not allowed here; allowed: paragraphs, # headings, ```embed blocks',
            '[Klick](javascript:alert(1))' => 'block 1: only http, https, mailto and tel links, or a pg_ or md_ ID with an optional #fragment, are allowed, got "javascript:alert(1)"',
            "```embed\n{\"type\": \"knopf\", \"fields\": {\"text\": \"Los\", \"ziel\": \"pg_01JFQ9H0ME0000000000000000\"}}\n```" => '"knopf" is not allowed in text; allowed: hinweis',
        ] as $markdown => $problem) {
            $error = $this->toolError('propose_change', ['note' => 'Markdown', 'changes' => [['op' => 'set', 'page' => 'backstube', 'field' => $text, 'value' => $markdown]]]);

            self::assertMatchesRegularExpression('~^- changes\[0\]\.value(/em_[0-9A-Z]{26})? \(Text\): ' . preg_quote($problem, '~') . '$~m', $error, $markdown);
        }
        self::assertStringContainsString(
            '- changes[0].value (Kurztext): at most 280 characters, got 300',
            $this->toolError('propose_change', ['note' => 'Zu lang', 'changes' => [['op' => 'set', 'page' => 'termine/brotbackkurs', 'field' => 'teaser', 'value' => str_repeat('Brot ', 60)]]]),
        );
        self::assertSame([], $this->pending());
    }

    public function testAnEmbedFenceRoundTripsAndANewEmbedGetsAnId(): void
    {
        $existing = '{"type":"hinweis","id":"em_01JFQA0H1NWE1S000000000000","fields":{"text":"Montags backen wir nur Brot.","ziel":null}}';
        $markdown = "## Unser Brot\n\n```embed\n$existing\n```\n\n```embed\n{\"type\": \"hinweis\", \"fields\": {\"text\": \"Dienstags Kuchen.\", \"ziel\": \"pg_01JFQ9H0ME0000000000000000\"}}\n```\n\nMit **Sauerteig** und [Liebe](https://example.org/liebe)";

        $result = $this->tool('propose_change', ['note' => 'Hinweis ergänzt', 'changes' => [['op' => 'set', 'page' => 'backstube', 'field' => 'inhalt/' . self::TEXT . '/text', 'value' => $markdown]]]);

        $stored = self::array(self::at($this->pending()[self::str($result['id'])], 'changes', 0, 'after', 'content'));
        $minted = self::str(self::at($stored, 2, 'attrs', 'id'));
        self::assertMatchesRegularExpression('/\Aem_[0-9A-Z]{26}\z/', $minted);
        self::assertSame(['id' => 'em_01JFQA0H1NWE1S000000000000', 'type' => 'hinweis', 'fields' => ['text' => 'Montags backen wir nur Brot.', 'ziel' => null]], self::at($stored, 1, 'attrs'), 'An Embed keeps the id it came with.');
        self::assertSame(
            "## Unser Brot\n\n```embed\n$existing\n```\n\n```embed\n{\"type\":\"hinweis\",\"id\":\"$minted\",\"fields\":{\"text\":\"Dienstags Kuchen.\",\"ziel\":\"pg_01JFQ9H0ME0000000000000000\"}}\n```\n\nMit **Sauerteig** und [Liebe](https://example.org/liebe)",
            self::at($result, 'changes', 0, 'after'),
            'The result shows the stored document as Markdown, which reads back as what was sent plus the new id.',
        );
    }

    public function testSettingGermanAndEnglishTogetherLeavesTheEnglishCurrent(): void
    {
        $result = $this->tool('propose_change', ['note' => 'Titel in beiden Sprachen', 'changes' => [
            ['op' => 'set', 'page' => 'termine/brotbackkurs', 'field' => 'title', 'lang' => 'en', 'value' => 'Sourdough class'],
            ['op' => 'set', 'page' => 'termine/brotbackkurs', 'field' => 'title', 'value' => 'Sauerteigkurs'],
        ]]);

        $changes = self::array(self::at($this->pending()[self::str($result['id'])], 'changes'));
        self::assertSame(['page' => self::KURS, 'field' => 'title', 'lang' => 'en', 'before' => null, 'after' => ['value' => 'Sourdough class', 'source' => self::source('Sauerteigkurs')]], $changes[0], 'The source hash is of the German this Proposal publishes.');

        [$exitCode, $stdout] = $this->leporello(['publish', self::str($result['id'])]);
        self::assertSame(0, $exitCode, $stdout);
        $title = array_column(self::array($this->tool('get_page', ['page' => self::KURS])['fields']), null, 'path')['title'];
        self::assertSame(['en' => ['state' => 'current', 'value' => 'Sourdough class']], self::at($title, 'translations'));
    }

    public function testAListInASectionKeepsItsItemIdsAndDroppedItemsTakeTheirTranslations(): void
    {
        $this->translate('backstube', ['inhalt/' . self::HOURS . '/zeiten/' . self::SUNDAY . '/tage' => ['Sun', 'So']]);
        $zeiten = 'inhalt/' . self::HOURS . '/zeiten';

        $result = $this->tool('propose_change', ['note' => 'Samstag statt Sonntag', 'changes' => [['op' => 'set', 'page' => 'backstube', 'field' => $zeiten, 'value' => [
            ['id' => self::MONDAY, 'fields' => ['tage' => 'Mo–Fr', 'zeit' => '7–18 Uhr']],
            ['fields' => ['tage' => 'Sa', 'zeit' => '8–12 Uhr']],
        ]]]]);

        $changes = self::array(self::at($this->pending()[self::str($result['id'])], 'changes'));
        $items = self::array(self::at($changes, 0, 'after'));
        self::assertSame(['id' => self::MONDAY, 'fields' => ['tage' => 'Mo–Fr', 'zeit' => '7–18 Uhr']], $items[0], 'An item keeps its ID.');
        self::assertMatchesRegularExpression('/\Ait_[0-9A-Z]{26}\z/', self::str(self::at($items, 1, 'id')), 'A new item gets one.');
        self::assertSame(['id', 'fields'], array_keys(self::array($items[1])));
        self::assertSame(['page' => self::BACKSTUBE, 'field' => "$zeiten/" . self::SUNDAY . '/tage', 'lang' => 'en', 'before' => ['value' => 'Sun', 'source' => self::source('So')], 'after' => null], $changes[1], "A dropped item's Translation goes with it.");
        [$exitCode, $stdout] = $this->leporello(['publish', self::str($result['id'])]);
        self::assertSame(0, $exitCode, $stdout);
    }

    public function testFiftyOneChangesAreRefused(): void
    {
        $set = static fn (int $i): array => ['op' => 'set', 'page' => 'home', 'field' => 'title', 'value' => "Titel $i"];

        $error = $this->toolError('propose_change', ['note' => 'Zu viel', 'changes' => array_map($set, range(1, 51))]);

        self::assertSame("Nothing was proposed. Fix these and call propose_change again:\n- changes: 1 to 50 operations, got 51; split the work into several Proposals", $error);
        self::assertSame([], $this->pending());
    }

    public function testTheToolListShowsTemplatesAndSectionTypesAsEnums(): void
    {
        $tools = $this->request('POST', '/mcp', [
            'Content-Type' => 'application/json',
            'Authorization' => "Bearer $this->token",
            'MCP-Protocol-Version' => '2026-07-28',
            'Mcp-Method' => 'tools/list',
        ], (string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => ['_meta' => ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => new \stdClass()]]]));
        $propose = self::array(array_column(self::array(self::at(self::decode($tools['body']), 'result', 'tools')), null, 'name')['propose_change']);

        self::assertSame(['readOnlyHint' => false, 'destructiveHint' => false, 'idempotentHint' => false, 'openWorldHint' => false], $propose['annotations']);
        $operations = array_column(array_map(static fn (mixed $op): array => self::array(self::at($op, 'properties')), self::array(self::at($propose, 'inputSchema', 'properties', 'changes', 'items', 'anyOf'))), null);
        self::assertSame(['hero', 'oeffnungszeiten', 'text', 'zitat'], self::at($operations, 1, 'type', 'enum'));
        self::assertSame(['seite', 'termin', 'abschnitte', 'angebot', 'artikel'], self::at($operations, 4, 'template', 'enum'));
        self::assertSame(50, self::at($propose, 'inputSchema', 'properties', 'changes', 'maxItems'));
    }

    /**
     * Every pending Change set, decoded, by ID.
     *
     * @return array<string, array<mixed>>
     */
    private function pending(): array
    {
        $sets = [];
        foreach (glob("$this->site/content/.changes/pending/*.json") ?: [] as $file) {
            $sets[basename($file, '.json')] = self::decode((string) file_get_contents($file));
        }

        return $sets;
    }

    /**
     * Every file of live Content and the Change log, by path under `content/`.
     *
     * @return array<string, string>
     */
    private function liveContent(): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$this->site/content", \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            $path = substr($file->getPathname(), strlen("$this->site/content/"));
            if (!str_starts_with($path, '.changes/pending/') && !str_starts_with($path, '.changes/tmp/') && $path !== '.changes/lock') {
                $files[$path] = (string) file_get_contents($file->getPathname());
            }
        }
        ksort($files);

        return $files;
    }

    /**
     * Writes Translations into a Page of the fixture, which has none.
     *
     * @param array<string, array{string, string}> $translations path => [English value, the German value it was made from]
     */
    private function translate(string $path, array $translations): void
    {
        $file = "$this->site/content/$path/page.json";
        $page = self::array(json_decode((string) file_get_contents($file), true));
        $page['translations'] = ['en' => array_map(static fn (array $translation): array => ['value' => $translation[0], 'source' => self::source($translation[1])], $translations)];
        file_put_contents($file, (string) json_encode($page, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /** The `source` hash of a German string, as Translations record it. */
    private static function source(string $value): string
    {
        return substr(hash('sha256', (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)), 0, 16);
    }

    /** The value at $path inside decoded JSON, which must be there. */
    private static function at(mixed $value, int|string ...$path): mixed
    {
        foreach ($path as $key) {
            self::assertIsArray($value);
            self::assertArrayHasKey($key, $value);
            $value = $value[$key];
        }

        return $value;
    }

    /** @return array<mixed> */
    private static function array(mixed $value): array
    {
        self::assertIsArray($value);

        return $value;
    }
}
