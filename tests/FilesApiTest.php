<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Seam 2: what the panel does to files of the library outside a form. A new version is the person's draft, and online
 * wherever the file stands once they publish it, several files go together with the entries that only list them, photos are described together, and a
 * photo's point reaches the page.
 */
final class FilesApiTest extends TestCase
{
    use Editors;
    use FirstAdmin;
    use SecondFactorLogin;
    use TestImages;
    use TestPdfs;
    use PanelClient;
    use Webspace {
        setUp as private setUpWebspace;
        startServer as private startWebspace;
    }

    private const string BROT = 'md_01JFQB00000000000000000000';
    private const string PREISLISTE = 'md_01JFQD00000000000000000000';
    private const string DOWNLOADS = 'pg_01JFQ9D0WN10ADS00000000000';
    private const string NEWS = 'pg_01JFQ9NEWS0000000000000000';
    private const string DOWNLOADS_FILE = 'content/downloads/page.json';
    private const string NEWS_FILE = 'content/neues/page.json';

    /** A list of documents, one that needs an entry, and cards that are more than a document's name; and a shape for photos. */
    private const string SCHEMA = <<<'PHP'
                Template::make('downloads', 'Downloads')->fields(
                    $titel(),
                    Items::make('gruppen', 'Gruppen')->fields(
                        Text::make('name', 'Name')->required(),
                        Items::make('eintraege', 'Einträge')->fields(
                            Link::make('datei', 'Dokument')->required(), Text::make('name', 'Name'), Date::make('stand', 'Stand'),
                        ),
                    ),
                    Items::make('karten', 'Karten')->fields(Link::make('ziel', 'Führt zu')->required(), Image::make('foto', 'Foto')),
                    Items::make('pflicht', 'Pflicht')->required()->fields(Link::make('datei', 'Dokument')->required()),
                ),
                Template::make('seite', 'Seite')->fields(
        PHP;

    protected function setUp(): void
    {
        $this->setUpWebspace();
        $this->createFirstAdmin(self::EMAIL, self::PASSWORD);
        $this->anna = $this->logIn();
    }

    private function startServer(): void
    {
        $schema = $this->release() . '/site/schema.php';
        self::replaceIn($schema, "        Template::make('seite', 'Seite')->fields(", self::SCHEMA);
        self::replaceIn($schema, '    ->kit(', "    ->crops(\\Leporello\\Schema\\Crop::make('karte', 'Karte', 3, 2)->onPhones('Karte am Handy', 1, 1))\n    ->kit(");
        self::replaceIn($schema, "Image::make('bild', 'Bild'),", "Image::make('bild', 'Bild')->crops('karte'),");
        self::replaceIn($this->release() . '/site/sections/hero.php', "->img('(min-width: 60rem) 50vw, 100vw')", "->img('(min-width: 60rem) 50vw, 100vw', crop: \\Site\\Crop::Karte)");
        copy($this->release() . '/site/templates/seite.php', $this->release() . '/site/templates/downloads.php');
        [$exit, $out, $error] = $this->leporello(['build']);
        self::assertSame(0, $exit, $out . $error);
        $this->startWebspace();
    }

    public function testANewVersionIsADraftUntilItIsPublishedAndThenOnlineEverywhere(): void
    {
        $old = $this->record(self::BROT)['file'];
        $before = $this->get('/backstube/')['body'];
        $entries = $this->entries();

        $stored = $this->newVersion(self::BROT, 'Brot neu.jpg', self::photo(1200, 800));

        self::assertSame([201, 'draft'], [$stored['status'], self::body($stored)['result']], $stored['body']);
        self::assertSame([$old, $before, $entries], [$this->record(self::BROT)['file'], $this->get('/backstube/')['body'], $this->entries()], 'Nothing goes online that nobody asked for.');
        $drafts = self::list(self::body($this->api('GET', 'pages'))['drafts']);
        self::assertSame([[self::BROT, true]], array_map(static fn (array $draft): array => [$draft['record'], isset($draft['file'])], $drafts));
        $next = self::at(self::body($this->api('GET', 'media/' . self::BROT)), 'next', 'version');
        $name = self::at($next, 'name');
        self::assertIsString($name);
        self::assertSame(200, $this->get('/panel/api/media/' . self::BROT . "/file?name=$name", ['Cookie' => $this->anna['cookie']])['status'], 'The person looks at it before it is online.');
        self::assertSame(302, $this->get('/media/' . self::BROT . "/$name")['status'], 'A visitor does not.');

        $id = $this->publishDraft(self::BROT);

        self::assertSame($next, $this->record(self::BROT)['file']);
        self::assertStringContainsString(self::BROT . '/' . substr($name, 0, 16) . '-480.webp', $this->get('/backstube/')['body']);
        self::assertSame([[], $entries + 1], [$this->pendingFiles(), $this->entries()]);
        $file = self::body($this->api('GET', 'media/' . self::BROT));
        $versions = self::list($file['versions']);
        self::assertNull($file['next']);
        self::assertSame([[$next, true], [$old, false]], array_map(static fn (array $entry): array => [$entry['version'], $entry['current']], $versions));
        self::assertSame('anna@backstube-moewe.test', self::at($versions, 0, 'who', 'name'));
        self::assertIsString(self::at($versions, 0, 'at'));

        self::assertSame(200, $this->api('POST', 'media/' . self::BROT . '/revert', ['id' => $id])['status']);
        self::assertSame($old, $this->record(self::BROT)['file']);

        // An earlier version comes back by its name, by way of the draft too.
        $again = $this->api('POST', 'media/' . self::BROT . '/version', ['name' => $name]);
        self::assertSame([200, 'draft'], [$again['status'], self::body($again)['result']], $again['body']);
        self::assertSame($old, $this->record(self::BROT)['file']);
        $this->publishDraft(self::BROT);
        self::assertSame($next, $this->record(self::BROT)['file']);
        self::assertSame(404, $this->api('POST', 'media/' . self::BROT . '/version', ['name' => '0123456789abcdef.jpg'])['status']);
    }

    public function testAVersionThatWaitsInADraftLeavesTheSearchAloneUntilItIsOnline(): void
    {
        $this->writePage('downloads', self::DOWNLOADS, 'downloads', ['title' => 'Downloads', 'pflicht' => [['id' => 'it_01JFQ9D0C00000000000000001', 'fields' => ['datei' => self::PREISLISTE]]]]);
        // A hand edit has no log entry, so where files are used is read anew.
        @unlink("$this->site/storage/state/media-uses.json");
        self::assertSame(200, $this->api('PUT', 'media/' . self::PREISLISTE . '/change-set', ['rev' => 0, 'changes' => [['field' => 'title', 'after' => 'Preise']]])['status']);
        $this->publishDraft(self::PREISLISTE);
        $found = fn (string $word): mixed => self::decode($this->leporello(['search', $word])[1])['total'];
        self::assertSame(1, $found('Preise'));
        $manifest = $this->read('search/de/manifest.json');

        self::assertSame(201, $this->newVersion(self::PREISLISTE, 'Preise 2027.pdf', self::textPdf(['Kürbiskernbrot 4,80 €']))['status']);

        self::assertSame(0, $found('Kürbiskernbrot'));
        self::assertSame($manifest, $this->read('search/de/manifest.json'), 'Nobody finds what is not online, so whoever sends it does not wait for a new index.');

        $this->publishDraft(self::PREISLISTE);
        self::assertSame(1, $found('Kürbiskernbrot'));
    }

    public function testTheListOfPagesSaysWhetherThereIsADocument(): void
    {
        self::assertTrue(self::body($this->api('GET', 'pages'))['documents']);

        $plan = self::body($this->api('POST', 'media/deletion', ['files' => [self::PREISLISTE]]));
        $deleted = $this->api('POST', 'media/deletion', ['files' => [self::PREISLISTE], 'agreed' => self::at($plan, 'plan', 'hash')]);

        self::assertSame(200, $deleted['status'], $deleted['body']);
        self::assertFalse(self::body($this->api('GET', 'pages'))['documents']);
    }

    public function testANewVersionJoinsWhatTheDraftSaysAlreadyAndTakesThePlaceOfTheOneChosenBefore(): void
    {
        self::assertSame(200, $this->api('PUT', 'media/' . self::PREISLISTE . '/change-set', ['rev' => 0, 'changes' => [['field' => 'title', 'after' => 'Preise 2027']]])['status']);
        $this->newVersion(self::PREISLISTE, 'Entwurf.pdf', self::textPdf(['Falsches Blatt']));
        $this->newVersion(self::PREISLISTE, 'Preise 2027.pdf', self::textPdf(['Roggenbrot 4,20 €']));

        $file = self::body($this->api('GET', 'media/' . self::PREISLISTE));

        self::assertSame(['title', '$file'], array_column(self::list(self::at($file, 'changeSet', 'changes')), 'field'));
        self::assertSame('Preise 2027.pdf', self::at($file, 'next', 'called'), 'Which year it is, its name on the device says.');
        $online = $this->record(self::PREISLISTE)['file'];

        // The one that is online is no change, so the draft is about the title alone again.
        $same = $this->newVersion(self::PREISLISTE, 'Preise.pdf', $this->read('media/' . self::PREISLISTE . '/' . self::string(self::at($online, 'name'))));
        self::assertSame([200, 'same'], [$same['status'], self::body($same)['result']], $same['body']);
        self::assertSame(['title'], array_column(self::list(self::at(self::body($this->api('GET', 'media/' . self::PREISLISTE)), 'changeSet', 'changes')), 'field'));
    }

    public function testTheServerSaysWhetherItHadANewVersionWholeBeforeTheTabClosed(): void
    {
        [$stored, $refused] = ['01JFQA0HER0000000000000001', '01JFQA0HER0000000000000002'];
        $send = fn (string $key, string $bytes): array => $this->request('PUT', '/panel/api/media/' . self::PREISLISTE . '/file', $this->fileHeaders('Preise.pdf') + ['X-Leporello-Upload' => $key], $bytes);
        self::assertSame(201, $send($stored, self::textPdf(['Roggenbrot 4,20 €']))['status']);
        self::assertSame(422, $send($refused, '%PDF-1.4 nichts')['status']);

        self::assertSame([$stored], self::body($this->api('POST', 'media/received', ['uploads' => [$stored, $refused, '01JFQA0HER0000000000000003']]))['stored']);
    }

    public function testAHostWithoutHtaccessServesADocumentAtItsReadableAddressToo(): void
    {
        $document = '/media/' . self::PREISLISTE . '/0c57c5334ee55103/Preisliste.pdf';

        $whole = $this->get($document);
        $part = $this->get($document, ['Range' => 'bytes=0-3']);

        self::assertSame([200, 'application/pdf', 'attachment'], [$whole['status'], $whole['headers']['content-type'] ?? null, $whole['headers']['content-disposition'] ?? null]);
        self::assertSame($this->read('media/' . self::PREISLISTE . '/0c57c5334ee55103.pdf'), $whole['body']);
        self::assertSame([206, '%PDF'], [$part['status'], $part['body']]);
    }

    public function testAPhotoShowsTheShapesOfTheFieldsThatHoldIt(): void
    {
        self::assertSame(['karte'], self::body($this->api('GET', 'media/' . self::BROT))['shapes']);
        self::assertSame([], self::body($this->api('GET', 'media/' . self::PREISLISTE))['shapes']);
    }

    public function testCheckNamesAFieldThatDoesNotSayHowItsPhotoIsCut(): void
    {
        $cut = fn (): array => array_values(array_filter(self::list(self::decode($this->leporello(['check'])[1])['render']), static fn (array $problem): bool => str_contains(self::string($problem['message']), 'cuts the photo')));
        self::assertSame([], $cut());
        self::replaceIn($this->release() . '/site/schema.php', "->crops('karte')", '');

        $problems = $cut();

        self::assertCount(1, $problems);
        self::assertStringContainsString("add ->crops('karte')", self::string(self::at($problems, 0, 'message')));
        self::replaceIn($this->release() . '/site/schema.php', "Image::make('bild', 'Bild'),", "Image::make('bild', 'Bild')->crops('kreis'),");
        self::assertStringContainsString('is cut to kreis, which is no shape of the Site', $this->leporello(['check'])[1]);
    }

    public function testTheSameBytesAgainAreSaidToBeTheSameAndChangeNothing(): void
    {
        $pdf = self::textPdf(['Roggenbrot 4,20 €']);
        self::assertSame('draft', self::body($this->newVersion(self::PREISLISTE, 'Preise.pdf', $pdf))['result']);
        $this->publishDraft(self::PREISLISTE);
        $entries = $this->entries();

        $same = $this->newVersion(self::PREISLISTE, 'Preise 2027.pdf', $pdf);

        self::assertSame([200, 'same'], [$same['status'], self::body($same)['result']], $same['body']);
        self::assertSame($entries, $this->entries());
    }

    public function testADocumentsFormAsksForATitleAndNothingAboutPictures(): void
    {
        $names = fn (string $file): array => array_column(self::list(self::body($this->api('GET', "media/$file"))['fields']), 'name');

        self::assertSame(['title'], $names(self::PREISLISTE));
        self::assertSame(['title', 'alt', 'caption', 'credit'], $names(self::BROT));
    }

    public function testDeletingSeveralTakesTheEntriesThatOnlyListThemAlongAndKeepsWhatATextNeeds(): void
    {
        [$a, $b, $linked, $carded, $needed] = $this->documents(5);
        $this->writeDownloads([$a, $b, $linked], $carded, $needed);
        $this->writeNews($linked, $b);
        $before = [$this->read(self::DOWNLOADS_FILE), $this->read(self::NEWS_FILE)];

        $plan = $this->plan([$a, $b, $linked, $carded, $needed]);

        self::assertSame([$a, $b], $plan['files']);
        self::assertSame(['Downloads', 'Neues'], array_column(self::list($plan['pages']), 'title'));
        $kept = array_column(self::list($plan['kept']), null, 'file');
        self::assertSame(['Neues'], array_column(self::list(self::at($kept, $linked, 'pages')), 'title'), 'A link inside a sentence keeps its document.');
        self::assertSame(['Downloads'], array_column(self::list(self::at($kept, $carded, 'pages')), 'title'), 'A card with a photo is more than a list entry.');
        self::assertSame(['Downloads'], array_column(self::list(self::at($kept, $needed, 'pages')), 'title'), 'A list that needs an entry keeps its last one.');

        $deleted = $this->api('POST', 'media/deletion', ['files' => [$a, $b, $linked, $carded, $needed], 'agreed' => $plan['hash']]);

        self::assertSame(200, $deleted['status'], $deleted['body']);
        self::assertSame([$linked], $this->listed());
        self::assertStringNotContainsString($b, $this->read(self::NEWS_FILE), 'The Embed that only offered the document is gone.');
        self::assertStringContainsString($linked, $this->read(self::NEWS_FILE));
        self::assertFileDoesNotExist("$this->site/media/$a/media.json");
        self::assertFileExists("$this->site/media/$linked/media.json");
        self::assertStringNotContainsString($a, $this->leporello(['check'])[1], 'Nothing on the Site names it any more.');

        // One of them comes back with its own entries, and the rest of that press with theirs.
        self::assertSame(200, $this->api('POST', "trash/$b", ['below' => false])['status']);
        self::assertSame([$b, $linked], $this->listed());
        $undone = $this->api('POST', "trash/$a", ['below' => true]);
        self::assertSame(200, $undone['status'], $undone['body']);
        self::assertSame($before, [$this->read(self::DOWNLOADS_FILE), $this->read(self::NEWS_FILE)]);
        self::assertFileExists("$this->site/media/$a/media.json");
    }

    public function testTheUndoOfADeletionLeavesWhatAColleagueAddedSince(): void
    {
        [$a, $b, $c, $new] = $this->documents(4);
        $this->writeDownloads([$a, $b, $c], $c, $c);
        $this->deleted([$b]);
        $this->writeDownloads([0 => $a, 2 => $c, 7 => $new], $c, $c);

        self::assertSame(200, $this->api('POST', "trash/$b", ['below' => true])['status']);

        self::assertSame([$a, $b, $c, $new], $this->listed());
    }

    public function testADocumentAColleagueWorksOnStays(): void
    {
        $this->createEditor($this->anna, 'ben@backstube-moewe.test', 'Roggen und Dinkel 7');
        [$a, $b] = $this->documents(2);
        $anna = $this->anna;
        $login = $this->request('POST', '/panel/api/login', ['Content-Type' => 'application/json'], (string) json_encode(['email' => 'ben@backstube-moewe.test', 'password' => 'Roggen und Dinkel 7']));
        self::assertSame(1, preg_match('/\Aleporello_session=([^;]*)/', $login['headers']['set-cookie'], $match), $login['body']);
        $csrf = self::decode($login['body'])['csrf'];
        self::assertIsString($csrf);
        $this->anna = ['cookie' => 'leporello_session=' . ($match[1] ?? ''), 'csrf' => $csrf];
        self::assertSame(200, $this->api('PUT', "media/$a/change-set", ['rev' => 0, 'changes' => [['field' => 'title', 'after' => 'Merkblatt 2027']]])['status']);
        $this->anna = $anna;

        $plan = $this->plan([$a, $b]);

        self::assertSame([$b], $plan['files']);
        self::assertSame([$a, 'draft', 'ben@backstube-moewe.test'], [self::at($plan, 'kept', 0, 'file'), self::at($plan, 'kept', 0, 'why'), self::at($plan, 'kept', 0, 'who', 'name')]);
    }

    public function testADeletionThatIsNoLongerWhatThePersonSawAsksAgain(): void
    {
        [$a] = $this->documents(1);
        $plan = $this->plan([$a]);
        $this->writeNews($a, $a);

        $answer = $this->api('POST', 'media/deletion', ['files' => [$a], 'agreed' => $plan['hash']]);

        self::assertSame([409, 'planChanged'], [$answer['status'], self::body($answer)['code'] ?? null], $answer['body']);
        self::assertSame([], self::at(self::body($answer), 'plan', 'files'));
        self::assertFileExists("$this->site/media/$a/media.json");
    }

    public function testSeveralPhotosAreDescribedInOneChangeSet(): void
    {
        $second = self::at(self::body($this->request('PUT', '/panel/api/media', $this->fileHeaders('Ofen.jpg'), self::photo(600, 400))), 'media', 'id');
        $entries = $this->entries();

        $answer = $this->api('POST', 'media/details', ['changes' => [
            ['file' => self::BROT, 'field' => 'alt', 'before' => 'Ein Laib Brot', 'after' => 'Ein dunkler Laib'],
            ['file' => $second, 'field' => 'alt', 'before' => null, 'after' => 'Der Ofen am Morgen'],
        ]]);

        self::assertSame(200, $answer['status'], $answer['body']);
        self::assertSame($entries + 1, $this->entries());
        self::assertSame('Ein dunkler Laib', self::at($this->record(self::BROT), 'fields', 'alt'));
        self::assertSame(200, $this->api('POST', 'media/' . self::BROT . '/revert', ['id' => self::body($answer)['id']])['status']);
        self::assertSame('Ein Laib Brot', self::at($this->record(self::BROT), 'fields', 'alt'));

        // Someone was faster: nothing is overwritten, and no draft is left behind.
        $late = $this->api('POST', 'media/details', ['changes' => [['file' => self::BROT, 'field' => 'alt', 'before' => 'Ein alter Text', 'after' => 'x']]]);
        self::assertSame([409, 'photosMoved'], [$late['status'], self::body($late)['code']]);
        self::assertSame([], $this->pendingFiles());
    }

    public function testThePointOfAPhotoReachesEveryPlaceAndSurvivesAVersionOfTheSameShape(): void
    {
        self::assertStringNotContainsString('object-position', $this->get('/backstube/')['body']);
        $this->exchange('Brot.jpg', self::photo(1200, 800));
        $this->point(null, ['x' => 20, 'y' => 35]);

        self::assertMatchesRegularExpression('~<img [^>]*data-crop="karte" style="object-position: 20% 35%"~', $this->get('/backstube/')['body']);

        $this->exchange('Brot kleiner.jpg', self::photo(900, 600));
        self::assertStringContainsString('object-position: 20% 35%', $this->get('/backstube/')['body'], 'The same shape, so the same spot.');

        $upright = $this->exchange('Brot hoch.jpg', self::photo(600, 900));
        self::assertStringNotContainsString('object-position', $this->get('/backstube/')['body'], 'On another shape the point would lie elsewhere.');
        self::assertSame(200, $this->api('POST', 'media/' . self::BROT . '/revert', ['id' => $upright])['status']);
        self::assertStringContainsString('object-position: 20% 35%', $this->get('/backstube/')['body']);

        $refused = $this->api('POST', 'media/details', ['changes' => [['file' => self::BROT, 'field' => 'focus', 'before' => ['x' => 20, 'y' => 35], 'after' => ['x' => 120, 'y' => 0]]]]);
        self::assertSame(422, $refused['status'], $refused['body']);
    }

    public function testAPhotoShowsWholeInEveryPlaceWithItsOwnColoursAroundIt(): void
    {
        $this->exchange('Brot.jpg', self::photo(1200, 800));
        $this->point(null, ['whole' => true]);

        $style = '~<img [^>]*data-crop="karte" style="object-fit: contain; background: url\(data:image/png;base64,([^)]+)\) center / 100% 100%"~';
        self::assertMatchesRegularExpression($style, $this->get('/backstube/')['body']);

        $this->exchange('Brot hoch.jpg', self::photo(600, 900));
        self::assertMatchesRegularExpression($style, $this->get('/backstube/')['body'], 'Whole stays whole on another shape.');

        // A library from 0.1.0 has no WebP file of some widths, and one from elsewhere none at all.
        foreach (glob("$this->site/media/" . self::BROT . '/*-*.*') ?: [] as $width) {
            unlink($width);
        }
        $this->point(['whole' => true], null);
        $this->point(null, ['whole' => true]);
        self::assertSame(1, preg_match($style, $this->get('/backstube/')['body'], $around), 'It is made from the master then.');
        $colours = imagecreatefromstring((string) base64_decode($around[1] ?? '', true));
        self::assertInstanceOf(\GdImage::class, $colours);
        self::assertSame([15, 15], [imagesx($colours), imagesy($colours)]);

        $refused = $this->api('POST', 'media/details', ['changes' => [['file' => self::BROT, 'field' => 'focus', 'before' => ['whole' => true], 'after' => ['whole' => false]]]]);
        self::assertSame(422, $refused['status'], $refused['body']);
    }

    public function testALogoThatLetsTheBackgroundThroughShowsWholeOnWhatTheSiteHasThere(): void
    {
        $logo = imagecreatetruecolor(300, 200);
        self::assertInstanceOf(\GdImage::class, $logo);
        imagealphablending($logo, false);
        imagesavealpha($logo, true);
        imagefill($logo, 0, 0, (int) imagecolorallocatealpha($logo, 0, 0, 0, 127));
        imagefilledrectangle($logo, 100, 60, 200, 140, (int) imagecolorallocate($logo, 200, 30, 30));
        ob_start();
        imagepng($logo);
        $this->exchange('Logo.png', (string) ob_get_clean());
        $this->point(null, ['whole' => true]);

        self::assertMatchesRegularExpression('~data-crop="karte" style="object-fit: contain"~', $this->get('/backstube/')['body']);
    }

    public function testTheSchemaNamesTheShapesOnceForThePanelAndForTheCss(): void
    {
        self::assertSame(['karte' => ['label' => 'Karte', 'ratio' => [3, 2], 'phone' => ['label' => 'Karte am Handy', 'ratio' => [1, 1]]]], self::body($this->api('GET', 'schema'))['crops']);

        preg_match('~href="(/assets/[^"]+\.css)"~', $this->get('/backstube/')['body'], $css);
        $bundle = $this->get($css[1] ?? '')['body'];
        self::assertStringContainsString(":where(img[data-crop=\"karte\"]) {\n\twidth: 100%;\n\theight: auto;\n\taspect-ratio: 3 / 2;\n\tobject-fit: cover;\n}", $bundle);
        self::assertStringContainsString('aspect-ratio: 1 / 1', $bundle);
    }

    public function testAPageDescribesAPhotoItShowsInTheDraftOfThePhoto(): void
    {
        $route = 'pages/' . self::KURS . '/change-set';
        $saved = $this->api('PUT', $route, ['rev' => 0, 'changes' => [
            ['page' => self::BROT, 'field' => 'alt', 'after' => 'Ein dunkler Laib'],
            ['page' => self::BROT, 'field' => 'focus', 'after' => ['x' => 10, 'y' => 90]],
        ]]);

        self::assertSame(200, $saved['status'], $saved['body']);
        self::assertSame([self::BROT, self::BROT], array_column(self::list(self::at(self::body($this->api('GET', 'pages/' . self::KURS)), 'changeSet', 'changes')), 'page'), 'The Page shows it, on another record.');
        self::assertSame(['alt', 'focus'], array_column(self::list(self::at(self::body($this->api('GET', 'media/' . self::BROT)), 'changeSet', 'changes')), 'field'), 'It is the draft of the photo.');

        $published = $this->api('POST', "$route/publish", ['rev' => 1]);
        self::assertSame(200, $published['status'], $published['body']);
        self::assertSame('Ein dunkler Laib', self::at($this->record(self::BROT), 'fields', 'alt'));
        self::assertSame(200, $this->api('POST', 'pages/' . self::KURS . '/revert', ['id' => self::body($published)['id']])['status']);
        self::assertSame('Ein Laib Brot', self::at($this->record(self::BROT), 'fields', 'alt'));

        $elsewhere = $this->api('PUT', $route, ['rev' => 0, 'changes' => [['page' => self::PREISLISTE, 'field' => 'title', 'after' => 'Preise']]]);
        self::assertSame([200, null], [$elsewhere['status'], self::body($elsewhere)['changeSet']], 'A file the Page does not show has nothing to do with it.');
        self::assertSame(['Preise'], array_column(self::list(self::at(self::body($this->api('GET', 'media/' . self::PREISLISTE)), 'changeSet', 'changes')), 'after'), 'So what is said about it is its own draft and no more.');
    }

    /** @return list<string> the IDs of $count new PDFs */
    private function documents(int $count): array
    {
        return array_map(function (int $i): string {
            $id = self::at(self::body($this->request('PUT', '/panel/api/media', $this->fileHeaders("Lehrplan $i.pdf"), self::textPdf(["Lehrplan $i"]))), 'media', 'id');
            self::assertIsString($id);

            return $id;
        }, range(1, $count));
    }

    /** @param array<int, string> $listed */
    private function writeDownloads(array $listed, string $carded, string $needed): void
    {
        $entry = static fn (string $file, int $i): array => ['id' => "it_01JFQ9ENTRY00000000000000$i", 'fields' => ['datei' => $file, 'name' => "Nummer $i", 'stand' => '2026-08-01']];
        $this->writePage('downloads', self::DOWNLOADS, 'downloads', [
            'title' => 'Downloads',
            'gruppen' => [['id' => 'it_01JFQ9GR0VP000000000000001', 'fields' => ['name' => 'Lehrpläne', 'eintraege' => array_map($entry, $listed, array_keys($listed))]]],
            'karten' => [['id' => 'it_01JFQ9KARTE000000000000001', 'fields' => ['ziel' => $carded, 'foto' => self::BROT]]],
            'pflicht' => [['id' => 'it_01JFQ9NEED0000000000000001', 'fields' => ['datei' => $needed]]],
        ]);
    }

    /** A text that links $linked in a sentence and offers $offered as a download. */
    private function writeNews(string $linked, string $offered): void
    {
        $this->writePage('neues', self::NEWS, 'artikel', ['title' => 'Neues', 'text' => ['type' => 'doc', 'content' => [
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Mehr im '], ['type' => 'text', 'text' => 'Merkblatt', 'marks' => [['type' => 'link', 'attrs' => ['href' => $linked]]]]]],
            ['type' => 'embed', 'attrs' => ['id' => 'em_01JFQ9EMBED000000000000001', 'type' => 'download', 'fields' => ['text' => 'Zum Ausdrucken', 'datei' => $offered]]],
        ]]]);
    }

    /** @param array<string, mixed> $fields */
    private function writePage(string $path, string $id, string $template, array $fields): void
    {
        is_dir("$this->site/content/$path") || mkdir("$this->site/content/$path");
        file_put_contents("$this->site/content/$path/page.json", json_encode(['format' => 2, 'id' => $id, 'template' => $template, 'status' => 'listed', 'fields' => $fields], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
    }

    /**
     * @param list<string> $files
     * @return array<mixed>
     */
    private function plan(array $files): array
    {
        $answer = $this->api('POST', 'media/deletion', ['files' => $files]);
        self::assertSame(200, $answer['status'], $answer['body']);
        $plan = self::body($answer)['plan'];
        self::assertIsArray($plan);

        return $plan;
    }

    /** @param list<string> $files */
    private function deleted(array $files): void
    {
        $answer = $this->api('POST', 'media/deletion', ['files' => $files, 'agreed' => $this->plan($files)['hash']]);
        self::assertSame(200, $answer['status'], $answer['body']);
    }

    /** @param ?array<string, int|bool> $before */
    private function point(?array $before, mixed $after): void
    {
        $answer = $this->api('POST', 'media/details', ['changes' => [['file' => self::BROT, 'field' => 'focus', 'before' => $before, 'after' => $after]]]);
        self::assertSame(200, $answer['status'], $answer['body']);
    }

    /** @return array<mixed> */
    private function record(string $id): array
    {
        return self::decode($this->read("media/$id/media.json"));
    }

    /** @return list<mixed> the documents the first group of the Downloads lists */
    private function listed(): array
    {
        $entries = self::at(self::decode($this->read(self::DOWNLOADS_FILE)), 'fields', 'gruppen', 0, 'fields', 'eintraege');

        return array_map(static fn (array $entry): mixed => self::at($entry, 'fields', 'datei'), self::list($entries));
    }

    private static function replaceIn(string $file, string $before, string $after): void
    {
        $text = (string) file_get_contents($file);
        self::assertSame(1, substr_count($text, $before), "$before in $file");
        file_put_contents($file, str_replace($before, $after, $text));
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

    private function entries(): int
    {
        return count(glob("$this->site/content/.changes/log/*/*.json") ?: []);
    }

    /** Puts another version of the photo online, as the panel does it in two steps. The answer is the Change set's ID. */
    private function exchange(string $name, string $bytes): string
    {
        self::assertSame(201, $this->newVersion(self::BROT, $name, $bytes)['status']);

        return $this->publishDraft(self::BROT);
    }

    /** Publishes Anna's draft of a file. The answer is the Change set's ID. */
    private function publishDraft(string $id): string
    {
        $set = self::at(self::body($this->api('GET', "media/$id")), 'changeSet');
        $published = $this->api('POST', "media/$id/change-set/publish", ['changeSet' => self::at($set, 'id'), 'rev' => self::at($set, 'rev')]);
        self::assertSame(200, $published['status'], $published['body']);

        return self::string(self::body($published)['id']);
    }

    private static function string(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function newVersion(string $id, string $name, string $bytes): array
    {
        return $this->request('PUT', "/panel/api/media/$id/file", $this->fileHeaders($name), $bytes);
    }

    /** @return array<string, string> */
    private function fileHeaders(string $name): array
    {
        return ['Cookie' => $this->anna['cookie'], 'X-Leporello-Csrf' => $this->anna['csrf'], 'Content-Type' => 'application/octet-stream', 'X-Leporello-File-Name' => rawurlencode($name)];
    }
}
