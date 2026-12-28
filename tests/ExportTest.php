<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/** Seam 1: `leporello export` writes the Site for static hosts to `public/`. */
final class ExportTest extends TestCase
{
    use FixtureSite;
    use RedirectChanges;
    use TestImages;
    use ExportHistory;

    private const string NOW = '2027-12-19T12:00:00Z';

    public function testTheExportWritesEveryLivePageInBothLanguages(): void
    {
        $this->writeHistory();

        [$exitCode, $stdout] = $this->export();

        self::assertSame(0, $exitCode, $stdout);
        self::assertSame(self::PAGES, $this->manifest()['pages']);
        foreach (self::PAGES as $url) {
            self::assertFileExists("$this->site/public{$url}index.html");
        }
        self::assertStringContainsString('<html lang="de">', $this->read('public/termine/brotbackkurs/index.html'));
        self::assertStringContainsString('<html lang="en">', $this->read('public/en/dates/bread-class/index.html'));
        self::assertStringContainsString('<h1 data-field="title">Bread baking class</h1>', $this->read('public/en/dates/bread-class/index.html'));
        self::assertDoesNotMatchRegularExpression('/leporello-field|leporello:|\xEF\xB7[\x90-\xAF]/', $this->read('public/backstube/index.html'), 'Only the panel\'s preview tags Fields.');
        self::assertStringContainsString('<loc>https://backstube-moewe.test/en/dates/bread-class/</loc>', $this->read('public/sitemap.xml'));
        self::assertFileDoesNotExist("$this->site/public/aktion/index.html", 'A deleted Page is not exported.');
    }

    public function testTheExportCopiesTheCurrentVersionOfEachImageAPageShowsAtEveryWidth(): void
    {
        $this->writeHistory();

        [$exitCode, $stdout] = $this->export();

        self::assertSame(0, $exitCode, $stdout);
        $stem = pathinfo($this->currentVersion($this->photo), PATHINFO_FILENAME);
        $expected = [];
        foreach (['240.webp', '480.webp', '960.webp', '960.jpg', '1000.webp'] as $file) {
            $expected[] = "$this->photo/$stem-$file";
        }
        // The hero on the Backstube Page shows the fixture's master, which has no widths.
        $expected[] = 'md_01JFQB00000000000000000000/06d0819da0373ed5.jpg';
        sort($expected);
        self::assertSame($expected, self::filesUnder("$this->site/public/media"), 'Neither the replaced version, nor the master the Page does not show, nor the unused PDF.');
        foreach ($expected as $file) {
            self::assertSame($this->read("media/$file"), $this->read("public/media/$file"));
        }
        self::assertStringContainsString("/media/$this->photo/$stem-960.webp 960w", $this->read('public/termine/brotbackkurs/index.html'));
    }

    public function testTheExportHasADocumentAtItsReadableAddressAndAtTheOneFromBefore(): void
    {
        self::assertSame(0, $this->leporello(['build'])[0]);
        $folder = 'media/md_01JFQD00000000000000000000';
        file_put_contents("$this->site/site/templates/termin.php", "<a href=\"<?= \$page->anmeldung ?>\">Anmeldung</a>\n", FILE_APPEND);
        foreach (['content/termine/brotbackkurs/page.json' => ['/"anmeldung": "[^"]*"/', '"anmeldung": "md_01JFQD00000000000000000000"'], "$folder/media.json" => ['/"Preisliste"/', '"Preisliste für Gäste"']] as $file => [$from, $to]) {
            file_put_contents("$this->site/$file", (string) preg_replace($from, $to, $this->read($file)));
        }

        [$exitCode, $stdout] = $this->export();

        self::assertSame(0, $exitCode, $stdout);
        self::assertStringContainsString("href=\"/$folder/0c57c5334ee55103/Preisliste-f%C3%BCr-G%C3%A4ste.pdf\"", $this->read('public/termine/brotbackkurs/index.html'));
        foreach (['0c57c5334ee55103/Preisliste-für-Gäste.pdf', '0c57c5334ee55103.pdf'] as $name) {
            self::assertSame($this->read("$folder/0c57c5334ee55103.pdf"), $this->read("public/$folder/$name"), $name);
        }
    }

    public function testTheExportCopiesTheBuiltCssFontsAndSearchClient(): void
    {
        $this->writeHistory();

        $this->export();

        $built = self::filesUnder("$this->site/build/assets");
        self::assertCount(3, $built, 'The CSS bundle, the font it names and the search client.');
        self::assertSame($built, self::filesUnder("$this->site/public/assets"));
        foreach ($built as $file) {
            self::assertSame($this->read("build/assets/$file"), $this->read("public/assets/$file"));
        }
    }

    public function testRedirectsComeOutAsHtaccessRulesAndMetaRefreshPages(): void
    {
        $this->writeHistory();

        [$exitCode, $stdout] = $this->export();

        self::assertSame(0, $exitCode, $stdout);
        self::assertEquals(self::REDIRECTS, $this->manifest()['redirects']);
        $htaccess = $this->read('public/.htaccess');
        self::assertStringContainsString("RewriteRule ^kontakt/?$ /impressum/ [R=301,L]\n", $htaccess);
        self::assertStringContainsString("RewriteRule ^en/kontakt/?$ /impressum/ [R=302,L]\n", $htaccess);
        self::assertStringContainsString("RewriteRule ^en/?$ / [R=302,L]\n", $htaccess);
        self::assertStringContainsString("RewriteRule ^aktion/?$ - [G]\n", $htaccess);
        foreach (self::REDIRECTS as $url => ['location' => $location]) {
            if ($location === null) {
                self::assertFileDoesNotExist("$this->site/public{$url}index.html", 'A gone URL is not found on a host without .htaccess.');
                continue;
            }
            $page = $this->read("public{$url}index.html");
            self::assertStringContainsString("<meta http-equiv=\"refresh\" content=\"0; url=$location\">", $page, $url);
            self::assertStringContainsString('<meta name="robots" content="noindex">', $page);
        }
    }

    public function testMissingAndGonePagesComeInTheLanguageOfTheirPath(): void
    {
        $this->writeHistory();

        $this->export();

        self::assertStringContainsString('Seite nicht gefunden', $this->read('public/404.html'));
        self::assertStringContainsString('Diese Seite gibt es nicht mehr', $this->read('public/410.html'));
        self::assertStringContainsString('Page not found', $this->read('public/en/404.html'));
        self::assertStringContainsString('This page is no longer here', $this->read('public/en/410.html'));
        $htaccess = $this->read('public/.htaccess');
        self::assertStringContainsString("ErrorDocument 410 /410.html\n", $htaccess);
        self::assertStringContainsString("<If \"%{REQUEST_URI} =~ m#^/en/#\">\n\tErrorDocument 404 /en/404.html\n", $htaccess);
    }

    public function testTheManifestCarriesTheNextWakeUpOnApachesWallClock(): void
    {
        $this->writeHistory();
        $this->scheduleHomeTitle('2027-12-24T23:00:00Z');
        @mkdir("$this->site/cache");
        file_put_contents("$this->site/cache/.zone", '{"zone":"Europe/Berlin","unmatchedOffset":null}' . "\n");

        [$exitCode, $stdout] = $this->export();

        self::assertSame(0, $exitCode, $stdout);
        self::assertSame('2027-12-25T00:00:00+01:00', $this->manifest()['wakeUp']);
        self::assertSame('Europe/Berlin', $this->manifest()['zone']);
        self::assertSame($this->manifest(), self::decode($stdout)['manifest'] ?? null, 'The command prints the manifest too.');
    }

    public function testWithoutALearnedZoneTheWakeUpIsInUtcAndWithNothingAheadThereIsNone(): void
    {
        $this->writeHistory();

        $this->export();
        self::assertNull($this->manifest()['wakeUp']);

        $this->scheduleHomeTitle('2027-12-24T23:00:00Z');
        $this->export();
        self::assertSame('2027-12-24T23:00:00Z', $this->manifest()['wakeUp']);
        self::assertSame('UTC', $this->manifest()['zone']);
    }

    public function testAPageThatReadsTheClockExportsItsCurrentStateAndItsBoundaryWakesTheExport(): void
    {
        $this->writeHistory();
        $this->scheduleHomeTitle('2027-12-24T23:00:00Z');
        file_put_contents(
            "$this->site/site/templates/seite.php",
            "<?php if (\$dates->hasPassed('2027-12-20')): ?><p>Winterpause</p><?php else: ?><p>Geöffnet</p><?php endif ?>\n",
            FILE_APPEND,
        );

        $this->export();

        self::assertStringContainsString('<p>Geöffnet</p>', $this->read('public/index.html'));
        // Midnight on the Site's wall clock, Europe/Berlin.
        self::assertSame('2027-12-19T23:00:00Z', $this->manifest()['wakeUp']);

        $this->export('2027-12-20T08:00:00Z');

        self::assertStringContainsString('<p>Winterpause</p>', $this->read('public/index.html'));
        self::assertSame('2027-12-24T23:00:00Z', $this->manifest()['wakeUp']);
    }

    public function testTheExportLeavesContentTheLogAndMediaUnchanged(): void
    {
        $this->writeHistory();
        $this->scheduleHomeTitle('2027-12-18T00:00:00Z');
        $before = $this->contentAndMedia();

        [$exitCode, $stdout] = $this->export();

        self::assertSame(0, $exitCode, $stdout);
        self::assertSame($before, $this->contentAndMedia(), 'Not even a due Change set goes live.');
        self::assertSame('2027-12-18T00:00:00Z', $this->manifest()['wakeUp'], 'A wake-up that has passed asks for an Export now.');
    }

    public function testASecondExportReplacesTheFirstWithoutLeftovers(): void
    {
        $this->writeHistory();
        $this->export();
        $first = $this->publicFiles();
        mkdir("$this->site/public/alt");
        file_put_contents("$this->site/public/alt/index.html", 'left over');
        // What an Export that was cut short left beside public/.
        mkdir("$this->site/public.part/alt", 0777, true);
        file_put_contents("$this->site/public.part/alt/index.html", 'left over');

        $this->export();

        self::assertSame($first, $this->publicFiles());
        self::assertDirectoryDoesNotExist("$this->site/public.part");
    }

    public function testAPageThatLinksToAPathOnlyPhpServesFailsTheExport(): void
    {
        $this->writeHistory();
        $this->export();
        $first = $this->publicFiles();
        $layout = $this->read('site/layout.php');
        file_put_contents("$this->site/site/layout.php", str_replace('<footer>', '<footer><a href="/panel/">Anmelden</a> ', $layout));

        [$exitCode, $stdout] = $this->export();

        self::assertSame(1, $exitCode, $stdout);
        $output = self::decode($stdout);
        self::assertIsString($output['error'] ?? null);
        self::assertIsArray($output['problems'] ?? null);
        self::assertContains(['page' => '/en/dates/', 'link' => '/panel/', 'message' => 'only the webspace serves /panel/, a static host has no PHP'], $output['problems']);
        self::assertSame($first, $this->publicFiles(), 'The last Export stays as it was.');
    }

    /** @return array{int, string, string} */
    private function export(string $now = self::NOW): array
    {
        return $this->leporello(['export'], ['LEPORELLO_TEST_NOW' => $now]);
    }

    private function scheduleHomeTitle(string $publishAt): void
    {
        @mkdir("$this->site/content/.changes/pending");
        file_put_contents("$this->site/content/.changes/pending/cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z.json", json_encode([
            'id' => 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z',
            'status' => 'approved',
            'format' => 2,
            'author' => 'user:anna',
            'publishAt' => $publishAt,
            'changes' => [['page' => 'pg_01JFQ9H0ME0000000000000000', 'field' => 'title', 'lang' => 'de', 'before' => 'Backstube Möwe – Brot & Kuchen', 'after' => 'Frohe Weihnachten']],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /** @return array<string, string> each file under `content/` and `media/` with the hash of its bytes */
    private function contentAndMedia(): array
    {
        $hashes = [];
        foreach (['content', 'media'] as $folder) {
            foreach (self::filesUnder("$this->site/$folder") as $file) {
                $hashes["$folder/$file"] = hash('sha256', $this->read("$folder/$file"));
            }
        }

        return $hashes;
    }

    /** @return array<string, string> each file under `public/` with the hash of its bytes */
    private function publicFiles(): array
    {
        $hashes = [];
        foreach (self::filesUnder("$this->site/public") as $file) {
            $hashes[$file] = hash('sha256', $this->read("public/$file"));
        }

        return $hashes;
    }

    /** @return list<string> every file below $folder, relative to it, sorted */
    private static function filesUnder(string $folder): array
    {
        $files = [];
        $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS));
        foreach ($entries as $entry) {
            \assert($entry instanceof \SplFileInfo);
            $files[] = substr($entry->getPathname(), strlen($folder) + 1);
        }
        sort($files);

        return $files;
    }
}
