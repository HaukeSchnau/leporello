<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Seam 2: what isn't online on Pages that are not hers tells Rita nothing of what is in it, in no answer of the panel or
 * her Assistant, and nothing she sends reaches them or their addresses. That such a Page is there is no secret.
 */
final class AreasContentsTest extends TestCase
{
    use DeclaresSiteFields;
    use FirstAdmin;
    use McpCalls;
    use NewsRoom, Webspace {
        NewsRoom::startServer insteadof Webspace;
        Webspace::startServer as private startWebspace;
        Webspace::setUp as private setUpWebspace;
    }
    use PanelClient;
    use SecondFactorLogin;

    private const string ABSCHNITTE = 'content/backstube/page.json';

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->openNewsRoom();
        $this->anna = $this->as['areas'];
    }

    public function testHerAssistantReadsOfSomebodyElsesPageWhatVisitorsSee(): void
    {
        $schema = $this->release() . '/site/schema.php';
        file_put_contents($schema, str_replace("Text::make('raum', 'Raum')->translatable(false),", '', str_replace("Toggle::make('ausgebucht', 'Ausgebucht'),", "Toggle::make('ausgebucht', 'Ausgebucht'), Text::make('raum', 'Raum')->when('ausgebucht', true),", (string) file_get_contents($schema))));
        $this->changeFile(self::KURS_FILE, ['raum' => 'Geheimer Raum', 'ausgebucht' => false]);
        $page = self::decode($this->read(self::ABSCHNITTE));
        self::assertIsArray($page['fields']);
        self::assertIsArray($page['fields']['inhalt']);
        $page['fields']['inhalt'][] = ['id' => 'se_01JFQA0H1DDEN0000000000000', 'type' => 'hero', 'variant' => 'schlicht', 'tone' => 'hell', 'hidden' => true, 'fields' => ['titel' => 'Schließung zum Jahresende', 'bild' => null]];
        file_put_contents("$this->site/" . self::ABSCHNITTE, json_encode($page));
        $read = function (string $role): string {
            $email = $role === 'areas' ? self::RITA : self::BEN;
            $this->token = $this->createToken(as: ['account' => $this->ids[$role], 'email' => $email, 'password' => self::THEIR_PASSWORD] + $this->as[$role])[0];

            return (string) json_encode([$this->tool('get_page', ['page' => 'backstube']), $this->tool('get_page', ['page' => self::KURS])], JSON_UNESCAPED_UNICODE);
        };

        foreach (['Schließung', 'se_01JFQA0H1DDEN0000000000000', 'Geheimer Raum'] as $hidden) {
            self::assertStringNotContainsString($hidden, $read('areas'));
            self::assertStringContainsString($hidden, $read('editor'), 'Whoever may change it reads it.');
        }
    }

    public function testAnAssistantOfSomeoneWhoMayLessNowReadsNothingOfWhatItProposed(): void
    {
        $this->token = $this->createToken(publish: true, as: ['account' => $this->ids['editor'], 'email' => self::BEN, 'password' => self::THEIR_PASSWORD] + $this->as['editor'])[0];
        $id = self::text($this->tool('propose_change', ['note' => 'Neuer Titel', 'changes' => [['op' => 'set', 'page' => self::HIDDEN, 'field' => 'title', 'value' => 'Meyer geht']]]), 'id');
        $this->publishes('admin', self::HIDDEN, ['title' => 'Abfindung 40.000 Euro']);
        $hash = self::text(self::body($this->being('admin', fn (): array => $this->api('GET', "proposals/$id"))), 'proposal', 'hash');
        self::assertSame(409, $this->being('admin', fn (): int => $this->api('POST', "proposals/$id/accept", ['hash' => $hash])['status']));

        $this->become($this->ids['editor'], 'areas');

        self::assertStringNotContainsString('Abfindung', $this->toolError('get_proposal', ['id' => $id]));
        self::assertSame([], $this->tool('get_site', new \stdClass())['openProposals'] ?? null);
        $version = ['note' => 'Test', 'changes' => [['op' => 'set', 'page' => self::HIDDEN, 'version' => 'geraten', 'field' => 'gibt-es-nicht', 'value' => 'x']]];
        self::assertStringContainsString('Nothing was changed', $this->toolError('propose_change', $version), 'Asked before the Page is read.');
    }

    public function testUndoingWhatIsPartlyHersTellsAndStoresNothing(): void
    {
        $secret = $this->newPhoto('editor');
        $this->writePage('akte', 'pg_01JFQ9AKTE0000000000000000', 'termin', 'draft', ['title' => 'Akte', 'bild' => $secret, 'start' => '2027-05-01T10:00']);
        $credit = $this->says(self::OFEN_PHOTO, 'credit');
        $described = $this->being('editor', fn (): array => $this->api('POST', 'media/details', ['changes' => [['file' => self::OFEN_PHOTO, 'field' => 'credit', 'before' => $credit, 'after' => 'Ben'], ['file' => $secret, 'field' => 'credit', 'before' => null, 'after' => 'Ben']]]));
        self::assertSame(200, $described['status'], $described['body']);
        $this->publishes('editor', $secret, ['credit' => 'Detektei Krause']);
        $id = self::text(self::body($described), 'id');

        $undone = $this->api('POST', 'media/' . self::OFEN_PHOTO . '/revert', ['id' => $id, 'resolutions' => [['field' => 'credit', 'keep' => 'mine', 'now' => 'geraten']]]);

        self::assertNotTheirs($undone);
        self::assertSame([], $this->pendingFiles());
        // Someone who began that as an editor hears no more of it either.
        self::assertSame(409, $this->being('editor', fn (): int => $this->api('POST', 'media/' . self::OFEN_PHOTO . '/revert', ['id' => $id])['status']));
        $this->become($this->ids['editor'], 'areas');
        self::assertStringNotContainsString('Krause', $this->being('editor', fn (): string => $this->api('GET', 'media/' . self::OFEN_PHOTO)['body']));
        self::assertSame(200, $this->api('POST', 'media/' . self::OFEN_PHOTO . '/revert', ['id' => $id, 'alone' => true])['status'], 'Her part of it.');
        self::assertSame([$credit, 'Detektei Krause'], [$this->says(self::OFEN_PHOTO, 'credit'), $this->says($secret, 'credit')]);
    }

    public function testHerOlderDraftTellsNothingNewOfAPhotoThatIsElsewhereNow(): void
    {
        $photo = $this->newPhoto('areas');
        $this->publishes('areas', self::OFEN, ['foto' => $photo]);
        $saved = $this->api('PUT', 'pages/' . self::OFEN . '/change-set', ['rev' => 0, 'changes' => [['field' => 'title', 'after' => 'Ofen'], ['page' => $photo, 'field' => 'caption', 'before' => null, 'after' => 'Von Rita']]]);
        self::assertSame(200, $saved['status'], $saved['body']);
        $this->publishes('editor', self::OFEN, ['foto' => self::OFEN_PHOTO]);
        $this->writePage('akte', 'pg_01JFQ9AKTE0000000000000000', 'termin', 'draft', ['title' => 'Akte', 'bild' => $photo, 'start' => '2027-05-01T10:00']);
        $this->publishes('editor', $photo, ['caption' => 'Beweisfoto Krause']);

        foreach (['', '/change-set'] as $route) {
            self::assertStringNotContainsString('Krause', $this->api('GET', 'pages/' . self::OFEN . $route)['body'], $route);
        }
        // What she wrote about the photo is her draft of the photo, which her Page shows no more, so the Page goes online without it.
        self::assertSame(200, $this->api('POST', 'pages/' . self::OFEN . '/change-set/publish', ['rev' => 1])['status']);
        self::assertSame('Beweisfoto Krause', $this->says($photo, 'caption'), 'Nothing of hers went onto the photo that is elsewhere now.');
        self::assertNotTheirs($this->api('POST', "media/$photo/change-set/publish", ['rev' => 1]), 'And it never will.');
    }

    public function testAnAddressAnotherPageOnceHadIsTakenForHer(): void
    {
        file_put_contents($this->release() . '/site/redirects.php', "<?php\n\nreturn ['/altes-fest' => 'pg_01JFQ9H0ME0000000000000000', '/alter-ofen' => '" . self::OFEN . "'];\n");
        $this->publishes('editor', self::KURS, ['$path' => 'sauerteig']);
        $news = $this->brings('areas', 'neuigkeit', 'fest', ['title' => 'Fest']);
        $this->publishes('areas', $news, ['$path' => 'feier']);
        $at = fn (string $path): array => $this->api('POST', 'pages', ['template' => 'neuigkeit', 'path' => $path, 'fields' => ['title' => 'x']]);

        foreach (['termine/brotbackkurs', 'altes-fest'] as $path) {
            $refused = $at($path);
            self::assertSame([422, 'urlClash'], [$refused['status'], self::rows(self::body($refused)['problems'])[0]['code'] ?? null], $refused['body']);
        }
        self::assertSame(422, $this->api('PUT', 'pages/' . self::OFEN . '/change-set', ['rev' => 0, 'changes' => [['field' => '$path', 'after' => 'altes-fest']]])['status']);
        // The same address in English, which an entry gets with its first word of English. Its Page was online there.
        $this->publishes('editor', self::HIDDEN, ['$status' => 'listed']);
        $english = fn (string $title): array => [['field' => 'title', 'lang' => 'en', 'before' => null, 'after' => ['value' => $title]]];
        $moved = $this->being('editor', fn (): array => $this->api('PUT', 'pages/' . self::HIDDEN . '/change-set', ['rev' => 0, 'changes' => [...$english('Oven'), ['field' => '$slug', 'lang' => 'en', 'before' => null, 'after' => ['value' => 'ofen']]]]));
        self::assertSame(200, $moved['status'], $moved['body']);
        $this->being('editor', fn (): string => $this->publishDraftOn(self::HIDDEN));
        $this->publishes('editor', self::HIDDEN, ['$path' => 'plan']);
        $gone = $this->being('editor', fn (): array => $this->api('PUT', 'pages/' . self::HIDDEN . '/change-set', ['rev' => 0, 'changes' => [['field' => '$slug', 'lang' => 'en', 'after' => ['value' => 'plan']]]]));
        self::assertSame(200, $gone['status'], $gone['body']);
        $this->being('editor', fn (): string => $this->publishDraftOn(self::HIDDEN));
        $refused = $this->api('PUT', 'pages/' . self::OFEN . '/change-set', ['rev' => 0, 'changes' => $english('Our oven')]);
        self::assertSame([422, 'urlClash'], [$refused['status'], self::rows(self::body($refused)['problems'])[0]['code'] ?? null], $refused['body']);
        self::assertSame([201, 201], [$at('fest')['status'], $at('alter-ofen')['status']], 'Where an entry was, another may be.');
        self::assertSame([301, 201], [$this->get('/termine/brotbackkurs/')['status'], $this->being('editor', fn (): int => $at('altes-fest')['status'])]);
    }

    public function testAnEntryComesBackBesideAnAddressThatLeadsElsewhereByNow(): void
    {
        $news = $this->brings('areas', 'neuigkeit', 'fest', ['title' => 'Fest']);
        $this->removes('areas', $news, 'fest');
        $page = $this->brings('editor', 'seite', 'fest', ['title' => 'Festordnung']);
        $this->publishes('editor', $page, ['$path' => 'ordnung']);

        $back = $this->api('POST', "trash/$news", new \stdClass());
        self::assertSame([409, 'address'], [$back['status'], self::rows(self::body($back)['offers'])[0]['way'] ?? null], $back['body']);
        self::assertSame(200, $this->api('POST', "trash/$news", ['way' => 'address'])['status']);
        self::assertSame(301, $this->get('/fest/')['status']);
    }

    public function testNoBodyReachesAnotherRecord(): void
    {
        $new = static fn (string $id): array => ['format' => 2, 'id' => $id, 'template' => 'seite', 'status' => 'listed', 'fields' => ['title' => 'x']];
        $own = self::decode($this->read('media/' . self::OFEN_PHOTO . '/media.json'))['file'];
        self::assertIsArray($own);
        foreach ([
            'pages/' . self::OFEN => [
                ['page' => self::HIDDEN, 'field' => 'title', 'before' => 'x', 'after' => 'y'],
                ['page' => 'site', 'field' => 'title', 'before' => null, 'after' => 'y'],
                ['page' => 'pg_01JFQ9N1CHTS00000000000000', 'field' => '$page', 'before' => null, 'after' => $new('pg_01JFQ9N1CHTS00000000000000')],
                ['field' => '$page', 'before' => null, 'after' => $new(self::OFEN)],
                ['field' => '$sort', 'before' => null, 'after' => 1],
                ['field' => '$template', 'before' => 'neuigkeit', 'after' => 'seite'],
                ['page' => self::KURS_PHOTO, 'field' => 'alt', 'before' => null, 'after' => 'y'],
            ],
            'media/' . self::OFEN_PHOTO => [
                ['field' => '$file', 'before' => $own, 'after' => ['name' => '../' . self::KURS_PHOTO . '/' . self::text($own, 'name')] + $own],
                ['field' => '$file', 'before' => $own, 'after' => ['name' => '../../content/home/page.json'] + $own],
            ],
        ] as $at => $changes) {
            foreach ($changes as $change) {
                $answer = $this->api('PUT', "$at/change-set", ['changeSet' => null, 'rev' => 0, 'changes' => [$change]]);
                self::assertContains($answer['status'], [403, 422], json_encode($change) . $answer['body']);
            }
        }
        self::assertSame([], $this->pendingFiles());
    }

    public function testAPageOfNoAreaBelowHersStaysWhereItIs(): void
    {
        $moved = $this->publishes('areas', self::OFEN, ['$path' => 'aktuell']);
        $undone = $this->api('POST', 'pages/' . self::OFEN . '/revert', ['id' => $moved]);
        self::assertSame(200, $undone['status'], $undone['body']);
        $this->brings('editor', 'seite', 'ofen/preise', ['title' => 'Preise']);

        self::assertNotTheirs($this->api('PUT', 'pages/' . self::OFEN . '/change-set', ['rev' => 0, 'changes' => [['field' => '$path', 'after' => 'aktuell']]]));
        self::assertNotTheirs($this->api('PUT', 'pages/' . self::OFEN . '/change-set', ['rev' => 0, 'changes' => [['field' => '$slug', 'lang' => 'en', 'before' => null, 'after' => ['value' => 'oven']]]]));
        self::assertNotTheirs($this->api('POST', 'pages/' . self::OFEN . '/revert', ['id' => self::text(self::body($undone), 'id')]), 'Undoing the undoing.');
        self::assertSame(200, $this->api('POST', 'pages/' . self::OFEN . '/offline')['status']);
        self::assertSame(200, $this->get('/ofen/preise/')['status']);
    }

    public function testSheBringsNothingBackThatIsNoEntry(): void
    {
        $above = $this->brings('editor', 'seite', 'akte', ['title' => 'Akte']);
        $news = $this->brings('areas', 'neuigkeit', 'akte/fest', ['title' => 'Fest']);
        $below = $this->brings('editor', 'seite', 'akte/fest/preise', ['title' => 'Preise']);
        $this->removes('editor', $below, 'akte/fest/preise');
        $this->removes('areas', $news, 'akte/fest');
        $this->removes('editor', $above, 'akte');

        self::assertNotTheirs($this->api('POST', "trash/$news", ['way' => 'above']));
        self::assertNotTheirs($this->api('POST', "trash/$news", ['way' => 'top', 'below' => true]));
        self::assertNotTheirs($this->api('POST', "trash/$below", new \stdClass()));
        self::assertSame(200, $this->api('POST', "trash/$news", ['way' => 'top'])['status']);
    }

    public function testAFileThatATextOrTheSiteFieldsHoldIsNotHers(): void
    {
        self::declareSiteFields($this->release());
        self::assertFileDoesNotExist("$this->site/" . self::SITE_FILE);
        self::assertSame(0, $this->leporello(['build'])[0]);
        [$linked, $sealed] = [$this->newPhoto('areas'), self::OFEN_PHOTO];
        $this->writePage('vertrag', 'pg_01JFQ9AKTE0000000000000000', 'artikel', 'listed', ['title' => 'Vertrag', 'text' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Vertrag', 'marks' => [['type' => 'link', 'attrs' => ['href' => $linked]]]]]]]]]);
        $this->publishes('editor', self::SITE, ['siegel' => $sealed]);

        foreach ([$linked, $sealed] as $file) {
            self::assertNotTheirs($this->api('GET', "media/$file"));
            self::assertNotTheirs($this->api('POST', 'media/deletion', ['files' => [$file]]));
            self::assertNotTheirs($this->sends('areas', 'foto.jpg', "media/$file/file"));
        }
    }

    /** @param array<string, mixed> $fields */
    private function changeFile(string $file, array $fields): void
    {
        $page = self::decode($this->read($file));
        self::assertIsArray($page['fields']);
        file_put_contents("$this->site/$file", json_encode(['fields' => $fields + $page['fields']] + $page));
    }
}
