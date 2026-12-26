<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Seam 2: the media library in the panel's API. A file is edited like a Page, through its own editing
 * Change set under `media/<md_ ID>/`: its metadata in each language, a new version, its deletion.
 * A Page's set may change files too, such as deleting the files only that Page used together with it.
 */
final class MediaLibraryTest extends TestCase
{
    use FirstAdmin;
    use SecondFactorLogin;
    use TestImages;
    use TestPdfs;
    use PanelClient;
    use Webspace {
        setUp as private setUpWebspace;
    }

    private const string BROT = 'md_01JFQB00000000000000000000';
    private const string PREISLISTE = 'md_01JFQD00000000000000000000';
    private const string BACKSTUBE = 'pg_01JFQ9ABSCHN1TTE0000000000';
    private const string KONTAKT = 'pg_01JFQ9K0NTAKT0000000000000';

    private string $accountId;

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->accountId = $this->createFirstAdmin(self::EMAIL, self::PASSWORD);
        $this->anna = $this->logIn();
    }

    public function testTheLibraryListsEveryFileWithThePagesThatUseIt(): void
    {
        $media = self::body($this->api('GET', 'media'))['media'];

        self::assertIsArray($media);
        self::assertSame([self::PREISLISTE, self::BROT], array_column($media, 'id'), 'The newest comes first.');
        self::assertSame([
            ['page' => self::BACKSTUBE, 'path' => 'backstube', 'title' => 'Über die Backstube'],
            ['page' => self::KURS, 'path' => 'termine/brotbackkurs', 'title' => 'Brotbackkurs'],
        ], self::at($media, 1, 'uses'));
        self::assertSame([], self::at($media, 0, 'uses'));

        $packed = $this->request('GET', '/panel/api/media', ['Cookie' => $this->anna['cookie'], 'Accept-Encoding' => 'gzip']);
        self::assertSame(['gzip', 'Accept-Encoding'], [$packed['headers']['content-encoding'] ?? null, $packed['headers']['vary'] ?? null]);
        self::assertSame($media, self::decode((string) gzdecode($packed['body']))['media']);

        $file = self::body($this->api('GET', 'media/' . self::BROT));
        self::assertSame(self::at($media, 1, 'uses'), $file['uses']);
        self::assertSame(['title', 'alt', 'caption', 'credit'], array_column(self::list($file['fields']), 'name'));
        self::assertNull($file['changeSet']);
    }

    public function testMetadataIsEditedInGermanAndEnglishThroughTheFilesEditingSet(): void
    {
        $saved = $this->api('PUT', 'media/' . self::BROT . '/change-set', ['rev' => 0, 'changes' => [
            ['field' => 'alt', 'after' => 'Ein Laib Roggenbrot'],
            ['field' => 'caption', 'after' => 'Frisch aus dem Ofen'],
            ['field' => 'alt', 'lang' => 'en', 'after' => ['value' => 'A loaf of rye bread']],
        ]]);

        self::assertSame(200, $saved['status'], $saved['body']);
        $before = $this->read('media/' . self::BROT . '/media.json');
        self::assertStringContainsString('"alt": "Ein Laib Brot"', $before, 'an autosave changes nothing live');
        $set = self::body($saved)['changeSet'];
        self::assertIsArray($set);
        // The server gives a Translation sent without one the source it is made from: the German this set publishes.
        self::assertSame(['value' => 'A loaf of rye bread', 'source' => self::source('Ein Laib Roggenbrot')], self::at($set, 'changes', 2, 'after'));
        self::assertSame($set, self::body($this->api('GET', 'media/' . self::BROT))['changeSet'], 'the file reads back with its draft');
        self::assertSame(3, self::at(self::body($this->api('GET', 'media')), 'media', 1, 'draft', 'changes'), 'the library counts the draft\'s changes');

        $published = $this->api('POST', 'media/' . self::BROT . '/change-set/publish', ['rev' => 1]);

        self::assertSame(200, $published['status'], $published['body']);
        $record = self::decode($this->read('media/' . self::BROT . '/media.json'));
        self::assertSame(['title' => null, 'alt' => 'Ein Laib Roggenbrot', 'caption' => 'Frisch aus dem Ofen', 'credit' => null], $record['fields']);
        self::assertSame(['en' => ['alt' => ['value' => 'A loaf of rye bread', 'source' => self::source('Ein Laib Roggenbrot')]]], $record['translations']);
        $entry = $this->logEntry(1);
        self::assertIsArray($entry);
        self::assertSame("user:$this->accountId", $entry['author']);
        self::assertSame([self::BROT, self::BROT, self::BROT], array_column(self::list($entry['changes']), 'page'));
        self::assertStringContainsString('alt="Ein Laib Roggenbrot"', $this->get('/backstube/')['body']);
        // The English page shows the English alt text, once the Page is in English.
        $this->publishFromCli('cs_01JFQC011EGE00000000000001', [['page' => self::BACKSTUBE, 'field' => 'title', 'lang' => 'en', 'before' => null, 'after' => ['value' => 'About the bakery', 'source' => self::source('Über die Backstube')]]]);
        self::assertStringContainsString('alt="A loaf of rye bread"', $this->get('/en/backstube/')['body']);

        // Rückgängig puts the file back as it was.
        $id = self::body($published)['id'];
        $reverted = $this->api('POST', 'media/' . self::BROT . '/revert', ['id' => $id]);
        self::assertSame(200, $reverted['status'], $reverted['body']);
        self::assertSame($before, $this->read('media/' . self::BROT . '/media.json'));
    }

    public function testATabFromBeforeAPublishNeverTouchesTheFilesNextDraft(): void
    {
        $route = 'media/' . self::BROT . '/change-set';
        $first = self::body($this->api('PUT', $route, ['rev' => 0, 'changes' => [['field' => 'credit', 'after' => 'Foto: Anna']]]))['changeSet'];
        self::assertIsArray($first);
        self::assertSame(200, $this->api('POST', "$route/publish", ['rev' => 1])['status']);
        self::assertSame(200, $this->api('PUT', $route, ['rev' => 0, 'changes' => [['field' => 'title', 'after' => 'Brot']]])['status']);

        $stale = $this->api('PUT', $route, ['changeSet' => $first['id'], 'rev' => 1, 'changes' => [['field' => 'credit', 'after' => 'Aus dem alten Tab']]]);

        self::assertSame([409, 'stale'], [$stale['status'], self::body($stale)['code']], $stale['body']);
    }

    public function testAltTextAPageRequiresCannotBeEmptiedAndTheFileSaysSo(): void
    {
        $this->requireAltOnTheKurs();

        $file = self::body($this->api('GET', 'media/' . self::BROT));
        self::assertSame(['name' => 'alt', 'type' => 'text', 'label' => 'Beschreibung', 'translatable' => true, 'required' => true], self::at($file, 'fields', 1));
        self::assertArrayNotHasKey('required', self::list(self::body($this->api('GET', 'media/' . self::PREISLISTE))['fields'])[1], 'no Page requires the PDF\'s');

        $saved = $this->api('PUT', 'media/' . self::BROT . '/change-set', ['rev' => 0, 'changes' => [['field' => 'alt', 'after' => null]]]);

        self::assertSame(422, $saved['status'], $saved['body']);
        self::assertSame([[
            'field' => 'alt',
            'uses' => [['page' => self::KURS, 'field' => 'bild']],
            'code' => 'altRequired',
            'message' => 'Beschreib bitte, was zu sehen ist. Eine Seite zeigt diese Datei an einer Stelle, die eine Beschreibung braucht.',
        ]], self::body($saved)['problems']);
        self::assertSame([], $this->pendingFiles());
    }

    public function testDeletingAUsedFileIsRefusedWithThePagesThatUseIt(): void
    {
        $saved = $this->api('PUT', 'media/' . self::BROT . '/change-set', ['rev' => 0, 'changes' => [['field' => '$media', 'after' => null]]]);
        self::assertSame(200, $saved['status'], $saved['body']);

        $published = $this->api('POST', 'media/' . self::BROT . '/change-set/publish', ['rev' => 1]);

        self::assertSame(422, $published['status'], $published['body']);
        self::assertSame('stillUsed', self::at(self::body($published), 'problems', 0, 'code'));
        self::assertSame([
            ['page' => self::BACKSTUBE, 'field' => 'inhalt/se_01JFQA0HER0000000000000000/bild'],
            ['page' => self::KURS, 'field' => 'bild'],
        ], self::at(self::body($published), 'problems', 0, 'uses'));
        self::assertFileExists($this->site . '/media/' . self::BROT . '/media.json');

        $unused = $this->api('PUT', 'media/' . self::PREISLISTE . '/change-set', ['rev' => 0, 'changes' => [['field' => '$media', 'after' => null]]]);
        self::assertSame(200, $unused['status'], $unused['body']);
        self::assertSame(200, $this->api('POST', 'media/' . self::PREISLISTE . '/change-set/publish', ['rev' => 1])['status']);
        self::assertFileDoesNotExist($this->site . '/media/' . self::PREISLISTE . '/media.json');
        self::assertSame([self::BROT], array_column(self::list(self::body($this->api('GET', 'media'))['media']), 'id'));
    }

    public function testDeletingAPageTakesTheFilesOnlyItUsedAlongAndRückgängigBringsBothBack(): void
    {
        $id = self::at(self::body($this->upload('Kontaktbild.jpg', self::photo(800, 600))), 'media', 'id');
        self::assertIsString($id);
        $this->publishAsAnna(['bild' => $id]);
        self::assertSame([['page' => self::KURS, 'path' => 'termine/brotbackkurs', 'title' => 'Brotbackkurs']], self::at(self::body($this->api('GET', "media/$id")), 'uses'));

        $saved = $this->api('PUT', 'pages/' . self::KURS . '/change-set', ['rev' => 0, 'changes' => [
            ['field' => '$page', 'after' => null],
            ['field' => '$path', 'after' => null],
            ['page' => $id, 'field' => '$media', 'after' => null],
        ]]);

        self::assertSame(200, $saved['status'], $saved['body']);
        self::assertSame([$id, '$media'], [self::at(self::body($saved), 'changeSet', 'changes', 2, 'page'), self::at(self::body($saved), 'changeSet', 'changes', 2, 'field')]);
        $published = $this->api('POST', 'pages/' . self::KURS . '/change-set/publish', ['rev' => 1]);
        self::assertSame(200, $published['status'], $published['body']);
        self::assertFileDoesNotExist("$this->site/" . self::KURS_FILE);
        self::assertFileDoesNotExist("$this->site/media/$id/media.json");

        $reverted = $this->api('POST', 'pages/' . self::KURS . '/revert', ['id' => self::body($published)['id']]);

        self::assertSame(200, $reverted['status'], $reverted['body']);
        self::assertFileExists("$this->site/" . self::KURS_FILE);
        self::assertFileExists("$this->site/media/$id/media.json");
    }

    public function testAPageSetChangesMediaOnlyAlongsideItsPage(): void
    {
        $alone = $this->api('PUT', 'pages/' . self::KURS . '/change-set', ['rev' => 0, 'changes' => [['page' => self::BROT, 'field' => '$media', 'after' => null]]]);
        self::assertSame(422, $alone['status'], $alone['body']);
        self::assertSame('mediaAlone', self::at(self::body($alone), 'problems', 0, 'code'));

        $otherPage = $this->api('PUT', 'pages/' . self::KURS . '/change-set', ['rev' => 0, 'changes' => [['page' => self::KONTAKT, 'field' => 'title', 'after' => 'Anfahrt']]]);
        self::assertSame('otherRecord', self::at(self::body($otherPage), 'problems', 0, 'code'));

        $fromAFile = $this->api('PUT', 'media/' . self::BROT . '/change-set', ['rev' => 0, 'changes' => [['page' => self::PREISLISTE, 'field' => 'title', 'after' => 'Preise']]]);
        self::assertSame('otherRecord', self::at(self::body($fromAFile), 'problems', 0, 'code'));
        self::assertSame([], $this->pendingFiles());
    }

    public function testKeepingAColleaguesPhotoLetsGoOfTheOwnOneWithItsDescription(): void
    {
        [$mine, $theirs] = array_map(fn (int $width): mixed => self::at(self::body($this->upload("$width.jpg", self::photo($width, 400))), 'media', 'id'), [600, 700]);
        self::assertIsString($mine);
        $route = 'pages/' . self::KURS . '/change-set';
        $draft = [['field' => 'bild', 'after' => $mine], ['page' => $mine, 'field' => 'alt', 'after' => 'Ein Brotkorb']];
        self::assertSame(200, $this->api('PUT', $route, ['rev' => 0, 'changes' => $draft])['status']);
        $this->publishAsColleague(['bild' => [$this->live('bild'), $theirs]]);

        $resolved = $this->api('POST', "$route/resolve", ['rev' => 1, 'resolutions' => [['field' => 'bild', 'keep' => 'theirs', 'now' => $theirs]]]);

        self::assertSame([200, null], [$resolved['status'], self::body($resolved)['changeSet']], $resolved['body']);
        self::assertSame([], $this->pendingFiles(), 'No draft of the photo is left that nobody was told of.');
        self::assertNull(self::body($this->api('GET', "media/$mine"))['changeSet']);
        self::assertSame($theirs, $this->live('bild'));
    }

    public function testAPhotoAndItsAltTextGoOnlineInOneChangeSetWhereAltTextIsRequired(): void
    {
        $this->requireAltOnTheKurs();
        $id = self::at(self::body($this->upload('Brotkorb.jpg', self::photo(1200, 800))), 'media', 'id');
        self::assertIsString($id);
        $photo = ['field' => 'bild', 'after' => $id];
        $alt = ['page' => $id, 'field' => 'alt', 'after' => 'Ein Korb voller Brötchen'];

        $alone = $this->api('PUT', 'pages/' . self::KURS . '/change-set', ['rev' => 0, 'changes' => [$photo]]);
        self::assertSame([422, 'bild'], [$alone['status'], self::at(self::body($alone), 'problems', 0, 'field')], $alone['body']);
        $both = $this->api('PUT', 'pages/' . self::KURS . '/change-set', ['rev' => 0, 'changes' => [$photo, $alt]]);
        self::assertSame(200, $both['status'], $both['body']);
        $published = $this->api('POST', 'pages/' . self::KURS . '/change-set/publish', ['rev' => 1]);

        self::assertSame(200, $published['status'], $published['body']);
        self::assertSame('Ein Korb voller Brötchen', self::at(self::decode($this->read("media/$id/media.json")), 'fields', 'alt'));
        self::assertSame($id, self::at(self::decode($this->read(self::KURS_FILE)), 'fields', 'bild'));

        // Rückgängig takes both back.
        $reverted = $this->api('POST', 'pages/' . self::KURS . '/revert', ['id' => self::body($published)['id']]);
        self::assertSame(200, $reverted['status'], $reverted['body']);
        self::assertNull(self::at(self::decode($this->read("media/$id/media.json")), 'fields', 'alt'));
        self::assertSame(self::BROT, self::at(self::decode($this->read(self::KURS_FILE)), 'fields', 'bild'));
    }

    public function testANewPageDescribesItsPhotoInItsOwnSet(): void
    {
        $this->requireAltOnTheKurs();
        $id = self::at(self::body($this->upload('Osterhase.jpg', self::photo(1200, 800))), 'media', 'id');
        self::assertIsString($id);
        $page = self::body($this->api('POST', 'pages', ['template' => 'termin', 'path' => 'termine/osterbacken', 'fields' => ['title' => 'Osterbacken']]))['id'];
        self::assertIsString($page);
        $fields = [['field' => 'title', 'after' => 'Osterbacken'], ['field' => '$path', 'after' => 'termine/osterbacken'], ['field' => 'start', 'after' => '2027-03-27T10:00'], ['field' => 'bild', 'after' => $id]];

        self::assertSame(422, $this->api('PUT', "pages/$page/change-set", ['rev' => 1, 'changes' => $fields])['status']);
        $saved = $this->api('PUT', "pages/$page/change-set", ['rev' => 1, 'changes' => [...$fields, ['page' => $id, 'field' => 'alt', 'after' => 'Ein Hase aus Hefeteig']]]);
        self::assertSame(200, $saved['status'], $saved['body']);
        $published = $this->api('POST', "pages/$page/change-set/publish", ['rev' => 2]);

        self::assertSame(200, $published['status'], $published['body']);
        self::assertSame(200, $this->get('/termine/osterbacken/')['status']);
        self::assertSame('Ein Hase aus Hefeteig', self::at(self::decode($this->read("media/$id/media.json")), 'fields', 'alt'));
        self::assertSame($id, self::at(self::decode($this->read('content/termine/osterbacken/page.json')), 'fields', 'bild'));

        // Nothing but media files goes along with a new Page.
        $other = self::body($this->api('POST', 'pages', ['template' => 'seite', 'path' => 'neu', 'fields' => ['title' => 'Neu']]))['id'];
        self::assertIsString($other);
        $refused = $this->api('PUT', "pages/$other/change-set", ['rev' => 1, 'changes' => [['field' => '$path', 'after' => 'neu'], ['page' => self::KONTAKT, 'field' => 'title', 'after' => 'Anfahrt']]]);
        self::assertSame('otherRecord', self::at(self::body($refused), 'problems', 0, 'code'));
    }

    public function testAPreviewShowsTheMediaChangesOfTheSet(): void
    {
        $saved = $this->api('PUT', 'pages/' . self::BACKSTUBE . '/change-set', ['rev' => 0, 'changes' => [
            ['field' => 'title', 'after' => 'Unsere Backstube'],
            ['page' => self::BROT, 'field' => 'alt', 'after' => 'Ein dunkles Roggenbrot'],
        ]]);
        self::assertSame(200, $saved['status'], $saved['body']);

        $preview = $this->api('GET', 'pages/' . self::BACKSTUBE . '/preview');

        self::assertSame(200, $preview['status'], $preview['body']);
        self::assertStringContainsString('alt="Ein dunkles Roggenbrot"', $preview['body']);
        self::assertStringContainsString('alt="Ein Laib Brot"', $this->get('/backstube/')['body'], 'the live Site shows the live alt text');

        $link = self::at(self::body($this->api('POST', 'pages/' . self::BACKSTUBE . '/preview-links')), 'link', 'url');
        self::assertIsString($link);
        $landing = $this->get((string) parse_url($link, PHP_URL_PATH));
        self::assertSame(303, $landing['status'], $landing['body']);
        $cookie = explode(';', $landing['headers']['set-cookie'])[0];
        self::assertStringContainsString('alt="Ein dunkles Roggenbrot"', $this->get('/backstube/', ['Cookie' => $cookie])['body']);
    }

    public function testReplacingAnImageAndRestoringThePreviousVersion(): void
    {
        $old = self::decode($this->read('media/' . self::BROT . '/media.json'))['file'];
        self::assertIsArray($old);
        $stored = $this->newVersion(self::BROT, 'Brot neu.jpg', self::photo(1200, 800));

        self::assertSame(201, $stored['status'], $stored['body']);
        $version = self::body($stored)['version'];
        self::assertIsArray($version);
        self::assertSame(['image/jpeg', 1200, 800], [$version['type'], $version['width'], $version['height']]);
        self::assertSame($old, self::decode($this->read('media/' . self::BROT . '/media.json'))['file'], 'a stored version is not live yet');

        $this->publishFile($version);

        self::assertSame($version, self::decode($this->read('media/' . self::BROT . '/media.json'))['file']);
        $versions = self::list(self::body($this->api('GET', 'media/' . self::BROT))['versions']);
        self::assertSame([[$version, true], [$old, false]], array_map(static fn (array $entry): array => [$entry['version'], $entry['current']], $versions));
        self::assertIsString($version['name']);
        self::assertStringContainsString(self::BROT . '/' . substr($version['name'], 0, 16) . '-480.webp', $this->get('/backstube/')['body']);

        $this->publishFile($old);

        self::assertSame($old, self::decode($this->read('media/' . self::BROT . '/media.json'))['file']);
        self::assertIsString($old['name']);
        self::assertStringContainsString('/media/' . self::BROT . '/' . $old['name'], $this->get('/backstube/')['body']);
    }

    public function testAReplacementKeepsTheFilesKind(): void
    {
        $refused = $this->newVersion(self::BROT, 'Preisliste.pdf', self::textPdf(['Roggenbrot 4,20 €']));

        self::assertSame(422, $refused['status'], $refused['body']);
        self::assertSame(['error' => 'Eine Datei ersetzt du nur durch eine Datei derselben Art.', 'code' => 'kind'], self::body($refused));
    }

    public function testAPdfUploadedInThePanelGetsItsTextRead(): void
    {
        $uploaded = $this->upload('Preise 2027.pdf', self::textPdf(['Roggenmischbrot 4,80 €']));

        self::assertSame(201, $uploaded['status'], $uploaded['body']);
        self::assertTrue(self::body($uploaded)['text']);
        $id = self::at(self::body($uploaded), 'media', 'id');
        self::assertIsString($id);
        $name = self::at(self::decode($this->read("media/$id/media.json")), 'file', 'name');
        self::assertIsString($name);
        self::assertSame("Roggenmischbrot 4,80 €\n", $this->read("media/$id/" . substr($name, 0, 16) . '.txt'));
    }

    public function testAPdfThatRunsPhpOutOfMemoryIsStillUploadedAndThePanelIsTold(): void
    {
        $this->restartServer([], ['-d', 'memory_limit=64M']);
        $this->anna = $this->logIn();
        $file = "$this->site.pdf";
        self::writeHugePdf($file, 80);

        $uploaded = $this->upload('Riesig.pdf', (string) file_get_contents($file));
        unlink($file);

        self::assertSame(201, $uploaded['status'], $uploaded['body']);
        self::assertSame('application/json; charset=utf-8', $uploaded['headers']['content-type']);
        self::assertFalse(self::body($uploaded)['text']);
        $id = self::at(self::body($uploaded), 'media', 'id');
        self::assertIsString($id);
        self::assertSame('Riesig', self::at(self::decode($this->read("media/$id/media.json")), 'fields', 'title'), 'the upload is live');
        // Every answer that comes back the normal way names its release; this one came from the shutdown after PHP died.
        self::assertArrayNotHasKey('x-leporello-release', $uploaded['headers'], 'PHP really ran out of memory');
        self::assertArrayHasKey('x-leporello-release', $this->upload('Klein.pdf', self::textPdf(['Brot']))['headers']);
    }

    /** @param list<array<string, mixed>> $changes */
    private function publishFromCli(string $id, array $changes): void
    {
        file_put_contents("$this->site/content/.changes/pending/$id.json", (string) json_encode(['id' => $id, 'status' => 'approved', 'format' => 2, 'author' => 'user:ben', 'changes' => $changes], JSON_UNESCAPED_UNICODE));
        [$exitCode, $stdout] = $this->leporello(['publish', $id]);
        self::assertSame(0, $exitCode, $stdout);
    }

    private function requireAltOnTheKurs(): void
    {
        $schema = $this->release() . '/site/schema.php';
        file_put_contents($schema, str_replace("Image::make('bild', 'Bild')->required(),", "Image::make('bild', 'Bild')->required()->requireAlt(),", (string) file_get_contents($schema)));
        // PHP's server keeps a compiled file for two seconds before it looks for a change.
        $this->restartServer([]);
    }

    /** @param array<mixed> $version */
    private function publishFile(array $version): void
    {
        $saved = $this->api('PUT', 'media/' . self::BROT . '/change-set', ['rev' => 0, 'changes' => [['field' => '$file', 'after' => $version]]]);
        self::assertSame(200, $saved['status'], $saved['body']);
        $published = $this->api('POST', 'media/' . self::BROT . '/change-set/publish', ['rev' => 1]);
        self::assertSame(200, $published['status'], $published['body']);
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function upload(string $name, string $bytes): array
    {
        return $this->request('PUT', '/panel/api/media', $this->fileHeaders($name), $bytes);
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function newVersion(string $id, string $name, string $bytes): array
    {
        return $this->request('PUT', "/panel/api/media/$id/file", $this->fileHeaders($name), $bytes);
    }

    /** @return array<string, string> */
    private function fileHeaders(string $name): array
    {
        return [
            'Cookie' => $this->anna['cookie'],
            'X-Leporello-Csrf' => $this->anna['csrf'],
            'Content-Type' => 'application/octet-stream',
            'X-Leporello-File-Name' => rawurlencode($name),
        ];
    }

    private static function source(string $german): string
    {
        return substr(hash('sha256', (string) json_encode($german, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)), 0, 16);
    }

    /** @return list<array<mixed>> */
    private static function list(mixed $value): array
    {
        self::assertIsArray($value);

        return array_values(array_filter($value, is_array(...)));
    }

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
