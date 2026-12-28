<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** Seam 2 on Apache: a cached Page that shows another Page's title, or a file's, follows a Publish that changes it. */
#[Group('apache')]
final class ShownPagesCacheTest extends TestCase
{
    use ApacheWebspace {
        startServer as private startApache;
    }
    use DeclaresSiteFields;

    private const string FEST = 'pg_01JFQ9FEST0000000000000000';
    private const string PDF = 'md_01JFQD00000000000000000000';
    private const string IMAGE = 'md_01JFQB00000000000000000000';

    private const string TITLES = 'implode(", ", array_map(static fn (\Leporello\Render\PageView $page): string => (string) $page->title(), %s))';

    /** Writes the Pages and templates before the server's first request. */
    private function startServer(): void
    {
        $this->page('termine/fest', self::FEST, 'Fest', 'seite');
        $this->page('termine/fest/anfahrt', 'pg_01JFQ9ANFAHRT0000000000000', 'Anfahrt', 'angebot');
        foreach ([
            // Termine lists its children, the course its siblings and its link's target, and Anfahrt what is above it.
            'seite' => '<p>Kinder: <?= ' . sprintf(self::TITLES, '$page->children()') . ' ?>.</p>',
            'termin' => '<p>Neben: <?= ' . sprintf(self::TITLES, '$page->siblings()') . ' ?>.</p><p>Bild: <?= $page->bild->caption() ?>.</p>',
            'angebot' => '<p>Eltern: <?= $page->parent()?->title() ?>.</p><p>Pfad: <?= ' . sprintf(self::TITLES, '$page->ancestors()') . ' ?>.</p>',
            'abschnitte' => '<?php foreach ($page->inhalt as $section): ?><?= $section ?><?php endforeach ?>',
        ] as $name => $php) {
            file_put_contents($this->release() . "/site/templates/$name.php", $php);
        }
        file_put_contents($this->release() . '/site/embeds/hinweis.php', '<p>Ziel: <?= $embed->ziel->target()?->title() ?>.</p>');
        self::declareSiteFields($this->release());
        self::assertSame(0, $this->leporello(['build'])[0]);
        $this->startApache();
    }

    /** @return iterable<string, array{string, string}> the cached path and what it shows, with %s for the title of the Page that changes */
    public static function pagesThatShowAnother(): iterable
    {
        yield 'its children' => ['/termine/', 'Kinder: Brotbackkurs, %s.'];
        yield 'its siblings' => ['/termine/brotbackkurs/', 'Neben: Brotbackkurs, %s.'];
        yield 'its parent' => ['/termine/fest/anfahrt/', 'Eltern: %s.'];
        yield 'the Pages above it' => ['/termine/fest/anfahrt/', 'Pfad: Termine, %s.'];
        yield 'the target of a link' => ['/backstube/', 'Ziel: %s.'];
    }

    #[DataProvider('pagesThatShowAnother')]
    public function testACachedPageFollowsTheTitleOfAPageItShowsAndTheRestStaysCached(string $path, string $shows): void
    {
        $this->linkTheBackstubeTo(self::FEST);
        $this->assertCached($path, sprintf($shows, 'Fest'));
        $this->assertCached('/kontakt/', 'Kinder: .');

        $this->publish('cs_01JFQ8M3XK7T9V2B5N4R6W8Y02', [['page' => self::FEST, 'field' => 'title', 'before' => 'Fest', 'after' => 'Hoffest']]);

        $this->get('/kontakt/');
        self::assertSame('cache/kontakt/index.html', $this->lastServed(), 'Kontakt shows none of them.');
        $this->assertCached($path, sprintf($shows, 'Hoffest'));
    }

    public function testThePagesNamedByACourseAndTheirListsFollowEachOtherInBothLanguages(): void
    {
        $course = 'pg_01JFQ9BR0T0000000000000000';
        $kontakt = 'pg_01JFQ9K0NTAKT0000000000000';
        $file = 'content/termine/brotbackkurs/page.json';
        $site = $this->release() . '/site';
        $schema = "$site/schema.php";
        $toggle = "Toggle::make('ausgebucht', 'Ausgebucht'),";
        file_put_contents($schema, str_replace($toggle, "$toggle \\Leporello\\Schema\\Pages::make('ziele', 'Ziele')->of('seite')->when('ausgebucht', false),", (string) file_get_contents($schema)));
        file_put_contents("$site/templates/seite.php", <<<'PHP'
            <?php /** @var \Site\SeitePage $page */ /** @var \Leporello\Render\Listing $pages */ ?>
            <p>Kurse: <?php foreach ($pages->naming(\Site\TerminPage::class, $page, 'ziele') as $kurs): ?><?= $kurs->title ?><?php endforeach ?>.</p>
            PHP);
        file_put_contents("$site/templates/termin.php", <<<'PHP'
            <?php /** @var \Site\TerminPage $page */ ?>
            <p>Ziele: <?php foreach ($page->ziele as $ziel): ?><?= $ziel->title ?>/<?php endforeach ?>.</p>
            PHP);
        [$code, $out, $err] = $this->leporello(['build']);
        self::assertSame(0, $code, $out . $err);
        $this->publish('cs_01JFQ8M3XK7T9V2B5N4R6W8Y01', [
            ['page' => $course, 'field' => 'title', 'lang' => 'en', 'before' => null, 'after' => ['value' => 'Baking', 'source' => substr(hash('sha256', '"Brotbackkurs"'), 0, 16)]],
            ['page' => $kontakt, 'field' => 'title', 'lang' => 'en', 'before' => null, 'after' => ['value' => 'Contact', 'source' => substr(hash('sha256', '"Kontakt"'), 0, 16)]],
        ]);
        $lists = function (bool $listed): void {
            $this->assertCached('/kontakt/', $listed ? 'Kurse: Brotbackkurs.' : 'Kurse: .');
            $this->assertCached('/en/kontakt/', $listed ? 'Kurse: Baking.' : 'Kurse: .');
        };
        $lists(false);
        $ids = [self::FEST, $kontakt];
        $this->publish('cs_01JFQ8M3XK7T9V2B5N4R6W8Y02', [['page' => $course, 'field' => 'ziele', 'before' => null, 'after' => $ids]]);
        $lists(true);
        $this->assertCached('/termine/brotbackkurs/', 'Ziele: Fest/Kontakt/.');
        $this->assertCached('/en/termine/brotbackkurs/', 'Ziele: Fest/Contact/.');

        $this->publish('cs_01JFQ8M3XK7T9V2B5N4R6W8Y03', [['page' => self::FEST, 'field' => 'title', 'before' => 'Fest', 'after' => 'Markt']]);
        $this->assertCached('/en/termine/brotbackkurs/', 'Ziele: Markt/Contact/.');
        $this->publish('cs_01JFQ8M3XK7T9V2B5N4R6W8Y04', [['page' => self::FEST, 'field' => '$status', 'before' => 'listed', 'after' => 'draft']]);
        $this->assertCached('/termine/brotbackkurs/', 'Ziele: Kontakt/.');
        $this->publish('cs_01JFQ8M3XK7T9V2B5N4R6W8Y05', [['page' => $course, 'field' => 'ziele', 'before' => $ids, 'after' => [self::FEST]]]);
        $lists(false);
        file_put_contents("$this->site/$file", str_replace(self::FEST, $kontakt, $this->read($file)));
        self::assertSame(0, $this->leporello(['adopt'])[0]);
        $lists(true);
        [$exitCode, $stdout] = $this->leporello(['redact', $course, 'ziele', 'Alte Auswahl löschen']);
        self::assertSame(0, $exitCode, $stdout);
        self::assertStringNotContainsString(self::FEST, $this->read('content/.changes/log/0000/00000002.json'));
        $lists(true);
        $this->publish('cs_01JFQ8M3XK7T9V2B5N4R6W8Y06', [['page' => $course, 'field' => 'ausgebucht', 'before' => false, 'after' => true]]);
        $lists(false);
        $this->assertCached('/termine/brotbackkurs/', 'Ziele: .');
        $this->publish('cs_01JFQ8M3XK7T9V2B5N4R6W8Y07', [['page' => $course, 'field' => 'ausgebucht', 'before' => true, 'after' => false]]);
        $lists(true);
        $this->publish('cs_01JFQ8M3XK7T9V2B5N4R6W8Y08', [['page' => $course, 'field' => '$status', 'before' => 'listed', 'after' => 'draft']]);
        $lists(false);
        $this->publish('cs_01JFQ8M3XK7T9V2B5N4R6W8Y09', [['page' => $course, 'field' => '$status', 'before' => 'draft', 'after' => 'listed']]);
        $lists(true);
        $this->publish('cs_01JFQ8M3XK7T9V2B5N4R6W8Y10', [
            ['page' => $course, 'field' => '$path', 'before' => 'termine/brotbackkurs', 'after' => null],
            ['page' => $course, 'field' => '$page', 'before' => json_decode($this->read($file)), 'after' => null],
        ]);
        $lists(false);
    }

    public function testACachedPageFollowsTheTitleAndCaptionOfAFileItShows(): void
    {
        $this->linkTheBackstubeTo(self::PDF);
        $this->assertCached('/backstube/', 'Ziel: Preisliste.');
        $this->assertCached('/termine/brotbackkurs/', 'Bild: .');

        $this->publish('cs_01JFQ8M3XK7T9V2B5N4R6W8Y02', [
            ['page' => self::PDF, 'field' => 'title', 'before' => 'Preisliste', 'after' => 'Preise 2028'],
            ['page' => self::IMAGE, 'field' => 'caption', 'before' => null, 'after' => 'Frisch aus dem Ofen'],
        ]);

        $this->assertCached('/backstube/', 'Ziel: Preise 2028.');
        $this->assertCached('/termine/brotbackkurs/', 'Bild: Frisch aus dem Ofen.');
    }

    /** @return iterable<string, array{string, string, array<string, string>}> a cached path, what its layout or template shows of the image, and the Site Fields */
    public static function pagesThatShowAFile(): iterable
    {
        yield 'in a Field of its own' => ['/termine/brotbackkurs/', '<?= $page->bild ?>', []];
        yield 'in a list of Pages' => ['/kontakt/', '<?php foreach ($pages->of(\Site\TerminPage::class) as $termin): ?><?= $termin->bild->img() ?><?php endforeach ?>', []];
        yield 'from a Page around it' => ['/termine/', '<?php foreach ($page->children() as $child): ?><?= $child instanceof \Site\TerminPage ? $child->bild : "" ?><?php endforeach ?>', []];
        yield 'from the Site Fields' => ['/kontakt/', '', ['siegel' => self::IMAGE]];
        yield 'as the target of a link' => ['/kontakt/', '', ['impressum' => self::IMAGE]];
    }

    /** @param array<string, string> $siteFields */
    #[DataProvider('pagesThatShowAFile')]
    public function testANewVersionOfAFileReachesTheCachedPageThatShowsIt(string $path, string $shows, array $siteFields): void
    {
        $template = $path === '/termine/brotbackkurs/' ? 'termin' : 'seite';
        file_put_contents($this->release() . "/site/templates/$template.php", $shows, FILE_APPEND);
        if ($siteFields !== []) {
            mkdir("$this->site/content/site");
            file_put_contents("$this->site/" . self::SITE_FILE, json_encode(['format' => 2, 'id' => self::SITE, 'template' => 'site', 'status' => 'unlisted', 'fields' => $siteFields], JSON_THROW_ON_ERROR));
        }
        $before = $this->url(self::IMAGE);
        foreach (['first', 'next'] as $visitor) {
            self::assertStringContainsString($before, $this->get($path)['body'], "the $visitor visitor of $path");
        }
        self::assertSame("cache{$path}index.html", $this->lastServed());

        [$exitCode, $stdout, $stderr] = $this->leporello(['media:replace', self::IMAGE, __DIR__ . '/fixtures/media/foto-neu.jpg']);

        self::assertSame(0, $exitCode, $stdout . $stderr);
        $after = $this->url(self::IMAGE);
        self::assertNotSame($before, $after);
        $body = $this->get($path)['body'];
        self::assertStringContainsString($after, $body);
        self::assertStringNotContainsString($before, $body);
    }

    public function testAnUploadAndAChangeToAFileLeaveThePagesCachedThatDoNotShowIt(): void
    {
        $paths = ['/', '/kontakt/', '/termine/', '/backstube/', '/termine/brotbackkurs/'];
        foreach ($paths as $path) {
            self::assertSame(200, $this->get($path)['status'], $this->serverLog());
        }

        [$exitCode, $stdout] = $this->leporello(['media:import', __DIR__ . '/fixtures/media/foto.jpg']);
        self::assertSame(0, $exitCode, $stdout);

        foreach ($paths as $path) {
            $this->get($path);
            self::assertSame("cache{$path}index.html", $this->lastServed(), "No Page shows the new file, so $path stays.");
        }

        // The first alt text of a language is no new Page in it, as a Page's first Translation would be.
        $this->publish('cs_01JFQ8M3XK7T9V2B5N4R6W8Y02', [
            ['page' => self::IMAGE, 'field' => 'alt', 'lang' => 'en', 'before' => null, 'after' => ['value' => 'A loaf of bread', 'source' => substr(hash('sha256', '"Ein Laib Brot"'), 0, 16)]],
        ]);

        foreach (['/', '/kontakt/', '/termine/'] as $path) {
            $this->get($path);
            self::assertSame("cache{$path}index.html", $this->lastServed(), "$path does not show the file.");
        }
        $this->get('/termine/brotbackkurs/');
        self::assertSame('index.php', $this->lastServed(), 'The course shows it.');
    }

    /** The folder and name of the file's current version, as its URLs hold them. */
    private function url(string $media): string
    {
        $record = json_decode((string) file_get_contents("$this->site/media/$media/media.json"), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($record);
        self::assertIsArray($record['file']);
        self::assertIsString($record['file']['name']);

        return "/media/$media/" . pathinfo($record['file']['name'], PATHINFO_FILENAME);
    }

    /** What a first visitor gets, and the next one from the cache. */
    private function assertCached(string $path, string $shows): void
    {
        foreach (['first', 'next'] as $visitor) {
            $response = $this->get($path);
            self::assertSame(200, $response['status'], $this->serverLog());
            self::assertStringContainsString("<p>$shows</p>", $response['body'], "the $visitor visitor of $path");
        }
        self::assertSame("cache{$path}index.html", $this->lastServed());
    }

    /** Points the notice inside the Backstube's text at $target. */
    private function linkTheBackstubeTo(string $target): void
    {
        $file = "$this->site/content/backstube/page.json";
        file_put_contents($file, str_replace('"ziel": null', "\"ziel\": \"$target\"", (string) file_get_contents($file)));
    }

    private function page(string $path, string $id, string $title, string $template): void
    {
        mkdir("$this->site/content/$path");
        file_put_contents("$this->site/content/$path/page.json", json_encode(['format' => 2, 'id' => $id, 'template' => $template, 'status' => 'listed', 'fields' => ['title' => $title]], JSON_THROW_ON_ERROR));
    }

    /** @param list<array<string, mixed>> $changes */
    private function publish(string $id, array $changes): void
    {
        @mkdir("$this->site/content/.changes/pending");
        file_put_contents("$this->site/content/.changes/pending/$id.json", json_encode(['id' => $id, 'status' => 'editing', 'format' => 2, 'author' => 'user:anna', 'changes' => $changes], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        [$exitCode, $stdout, $stderr] = $this->leporello(['publish', $id]);
        self::assertSame(0, $exitCode, $stdout . $stderr);
    }
}
