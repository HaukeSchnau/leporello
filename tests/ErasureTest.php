<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Seams 1 and 2: after `leporello redact`, no copy of the erased value is left on the webspace. Each
 * test puts a marker where the value was, lets the Site make every kind of copy it makes of its
 * Content, and then searches every file of the webspace for the marker, inside gzip files and zips
 * too. It names no folder to skip, so a kind of copy that Leporello makes later fails it as well.
 */
final class ErasureTest extends TestCase
{
    use CrashHarness;
    use LogHistory;
    use TestPdfs;
    use Webspace {
        setUp as private setUpWebspace;
        tearDown as private tearDownWebspace;
    }

    private const string SECRET = 'deploy-secret-of-the-backstube-moewe-0123456789';
    private const string KURS = 'pg_01JFQ9BR0T0000000000000000';
    private const string PDF = 'md_01JFQD00000000000000000000';
    private const string OLD = "Sauerteig von Grund auf\nmit Anna aus der Backstube";
    /** One word in lower case that no stemmer shortens, so the search index holds it as it is. */
    private const string MARKER = 'qxmarkezwo';

    protected function setUp(): void
    {
        $this->setUpWebspace();
        mkdir("$this->site/storage", 0777, true);
        file_put_contents("$this->site/storage/deploy.json", json_encode(['secret' => self::SECRET], JSON_THROW_ON_ERROR));
    }

    public function testAfterRedactNoFileOfTheWebspaceHoldsTheErasedValueOfAPage(): void
    {
        $this->publishWithNote('cs_01JFQ8000000000000000000E1', "Neuer Untertitel: „Mit " . self::MARKER . '“', [
            ['page' => self::KURS, 'field' => 'untertitel', 'before' => self::OLD, 'after' => 'Mit ' . self::MARKER],
            ['page' => self::KURS, 'field' => 'title', 'lang' => 'en', 'before' => null, 'after' => ['value' => 'Baking', 'source' => self::source('Brotbackkurs')]],
            ['page' => self::KURS, 'field' => 'untertitel', 'lang' => 'en', 'before' => null, 'after' => ['value' => 'With ' . self::MARKER, 'source' => self::source('Mit ' . self::MARKER)]],
        ]);
        $this->copyEverything();
        $this->publishChanges('cs_01JFQ8000000000000000000E2', [
            ['page' => self::KURS, 'field' => 'untertitel', 'before' => 'Mit ' . self::MARKER, 'after' => 'Mit unserer Bäckerin'],
            ['page' => self::KURS, 'field' => 'untertitel', 'lang' => 'en', 'before' => ['value' => 'With ' . self::MARKER, 'source' => self::source('Mit ' . self::MARKER)], 'after' => ['value' => 'With our baker', 'source' => self::source('Mit unserer Bäckerin')]],
        ]);
        $this->plantOldIndex('de', 'en');
        $this->plantPending('cs_01JFQ8000000000000000000E3', ['status' => 'rejected', 'author' => 'mcp:tk_01JFQ9N0B0DY00000000000000', 'rejectedBy' => 'user:anna', 'rejectedAt' => '2026-12-20T10:00:00Z'], 'Mit unserer Bäckerin', 'Doch mit ' . self::MARKER);
        $this->plantPending('mg_01JFQ8000000000000000000E4', ['status' => 'approved', 'author' => 'system:migrate', 'migration' => '0002-never-committed', 'to' => 2], 'Mit unserer Bäckerin', 'Mit ' . self::MARKER);
        $this->assertCopiesIn([
            'content/.changes/log', 'content/.changes/pending', 'content/.changes/tmp', 'public/search', 'public/termine', 'search/de', 'search/en',
            'storage/snapshots/' . self::RELEASE . '.zip', 'storage/snapshots/' . self::RELEASE . '.replaced.zip', 'storage/tmp',
        ]);

        [$exitCode, $stdout, $stderr] = $this->leporello(['redact', self::KURS, 'untertitel', 'Löschantrag']);

        self::assertSame(0, $exitCode, $stdout . $stderr);
        self::assertSame([], $this->filesWith(self::MARKER));
        self::assertStringNotContainsString(self::MARKER, $stdout . $stderr);
        $this->assertSiteWorks();
    }

    public function testAfterRedactNoFileOfTheWebspaceHoldsTheErasedTitleOrBytesOfAPdf(): void
    {
        $title = self::decode($this->read('media/' . self::PDF . '/media.json'))['fields'];
        self::assertIsArray($title);
        $this->linkPdf();
        $this->publishChanges('cs_01JFQ8000000000000000000F1', [['page' => self::PDF, 'field' => 'title', 'before' => $title['title'], 'after' => 'Flyer ' . self::MARKER]]);
        $text = (glob("$this->site/media/" . self::PDF . '/*.txt') ?: [])[0] ?? '';
        file_put_contents($text, 'Rezept von ' . self::MARKER . "\n", FILE_APPEND);
        $this->plantDoctorReport();
        // What the panel was answered as it sent the file.
        @mkdir("$this->site/storage/state/uploads", 0777, true);
        file_put_contents("$this->site/storage/state/uploads/01JFQ8000000000000000000F9", 'user:us_01JFQ8000000000000000000F9 stored ' . json_encode([201, 'Flyer ' . self::MARKER, []]) . "\n");
        $this->copyEverything();
        [$exitCode, $stdout] = $this->leporello(['media:replace', self::PDF, $this->writePdf()]);
        self::assertSame(0, $exitCode, $stdout);
        $this->publishChanges('cs_01JFQ8000000000000000000F2', [['page' => self::PDF, 'field' => 'title', 'before' => 'Flyer ' . self::MARKER, 'after' => 'Flyer']]);
        $this->plantOldIndex('de');
        $this->assertCopiesIn(['content/.changes/log', 'media/' . self::PDF, 'public/search', 'search/de', 'storage/doctor/report.json', 'storage/snapshots/' . self::RELEASE . '.zip']);

        foreach (['title', '$file'] as $field) {
            [$exitCode, $stdout, $stderr] = $this->leporello(['redact', self::PDF, $field, 'Löschantrag']);
            self::assertSame(0, $exitCode, $stdout . $stderr);
        }

        self::assertSame([], $this->filesWith(self::MARKER));
        self::assertSame('mkdir', self::decode($this->read('storage/doctor/report.json'))['lock'], 'The Site lock keeps the mode the doctor check chose.');
        $this->assertSiteWorks();
    }

    public function testARedactionKilledAtAnyPointErasesEverythingWhenItRunsAgain(): void
    {
        $this->publishChanges('cs_01JFQ8000000000000000000K1', [['page' => self::KURS, 'field' => 'untertitel', 'before' => self::OLD, 'after' => 'Mit ' . self::MARKER]]);
        $this->copyEverything();
        $this->publishChanges('cs_01JFQ8000000000000000000K2', [['page' => self::KURS, 'field' => 'untertitel', 'before' => 'Mit ' . self::MARKER, 'after' => 'Mit unserer Bäckerin']]);
        $start = $this->snapshot();
        $redact = ['redact', self::KURS, 'untertitel', 'Löschantrag'];
        [$exitCode, $stdout, $trace] = $this->leporello($redact, ['LEPORELLO_TEST_TRACE' => '1']);
        self::assertSame(0, $exitCode, $stdout . $trace);
        $points = self::crashPoints($trace);
        self::assertContains('redactionRecorded', $points);
        self::assertContains('copiesErased', $points);

        foreach ($points as $n => $name) {
            $this->restore($start);
            $this->ageLeftovers();
            self::assertSame(9, $this->leporello($redact, ['LEPORELLO_TEST_CRASH_AT' => (string) $n])[0], "$n $name");

            [$exitCode, $stdout] = $this->leporello($redact);

            // Killed once the last entry was rewritten, it has nothing left to do.
            self::assertTrue($exitCode === 0 || str_contains($stdout, 'no old value'), "$n $name: $stdout");
            self::assertSame([], $this->filesWith(self::MARKER), "$n $name");
        }
    }

    /** Every kind of copy the Site makes of its Content as it is now. */
    private function copyEverything(): void
    {
        foreach (['/', '/termine/', '/termine/brotbackkurs/', '/en/termine/brotbackkurs/'] as $path) {
            $this->get($path);
        }
        $snapshot = $this->deployStep('snapshot');
        self::assertSame(200, $snapshot['status'], $snapshot['body']);
        $restore = $this->deployStep('restore', ['to' => 2]);
        self::assertSame(200, $restore['status'], $restore['body']);
        foreach ([['export'], ['media:uses'], ['due']] as $command) {
            [$exitCode, $stdout, $stderr] = $this->leporello($command);
            self::assertSame(0, $exitCode, $stdout . $stderr);
        }
        // What processes that died an hour ago left: a Page they were about to replace, and a snapshot zip.
        copy("$this->site/storage/snapshots/" . self::RELEASE . '.zip', "$this->site/storage/tmp/snapshot-0123456789abcdef.zip");
        mkdir("$this->site/storage/tmp/pull-0123456789abcdef/content/home", 0777, true);
        copy("$this->site/content/termine/brotbackkurs/page.json", "$this->site/storage/tmp/pull-0123456789abcdef/content/home/page.json");
        copy("$this->site/content/termine/brotbackkurs/page.json", "$this->site/content/.changes/tmp/0123456789abcdef.tmp");
        $this->ageLeftovers();
    }

    /** The version of the search index that a release before 0.2.0 kept beside the current one. */
    private function plantOldIndex(string ...$languages): void
    {
        foreach ($languages as $lang) {
            mkdir("$this->site/search/$lang/0123456789abcdef/f", 0777, true);
            file_put_contents("$this->site/search/$lang/0123456789abcdef/f/0.gz", (string) gzencode('Mit ' . self::MARKER));
        }
    }

    private function ageLeftovers(): void
    {
        foreach (['storage/tmp/snapshot-0123456789abcdef.zip', 'storage/tmp/pull-0123456789abcdef', 'content/.changes/tmp/0123456789abcdef.tmp'] as $leftover) {
            touch("$this->site/$leftover", time() - 3600);
        }
    }

    /**
     * Asserts that the marker is in at least one file at or below each path, so a test proves that redact erased it there.
     *
     * @param list<string> $paths
     */
    private function assertCopiesIn(array $paths): void
    {
        $found = $this->filesWith(self::MARKER);
        foreach ($paths as $path) {
            self::assertNotSame([], array_filter($found, static fn (string $file): bool => str_starts_with($file, $path)), "$path holds no copy to erase. The marker is in:\n" . implode("\n", $found));
        }
    }

    private function assertSiteWorks(): void
    {
        [, $check] = $this->leporello(['check']);
        self::assertSame([], self::decode($check)['drift'], $check);
        [$exitCode, $stdout] = $this->leporello(['search', 'Brotbackkurs']);
        self::assertSame([0, 1], [$exitCode, self::decode($stdout)['total'] ?? null], $stdout);
        $page = $this->get('/termine/brotbackkurs/');
        self::assertSame(200, $page['status'], $this->serverLog());
        self::assertStringContainsString('Brotbackkurs', $page['body']);
    }

    /** Links the PDF on a listed Page, so its title and text are in the search index. */
    private function linkPdf(): void
    {
        $this->publishChanges('cs_01JFQ8000000000000000000F0', [['page' => self::KURS, 'field' => 'anmeldung', 'before' => 'mailto:kurse@example.org', 'after' => self::PDF]]);
    }

    private function writePdf(): string
    {
        file_put_contents("$this->site.pdf", self::textPdf(['Kuchen und Torten']));

        return "$this->site.pdf";
    }

    protected function tearDown(): void
    {
        @unlink("$this->site.pdf");
        $this->removeSnapshots();
        $this->tearDownWebspace();
    }

    /** The doctor check's report, as the last run left it: with the titles of the PDFs whose text could not be read. */
    private function plantDoctorReport(): void
    {
        $title = 'Flyer ' . self::MARKER;
        @mkdir("$this->site/storage/doctor", 0777, true);
        file_put_contents("$this->site/storage/doctor/report.json", json_encode(['checkedAt' => '2026-12-20T10:00:00Z', 'lock' => 'mkdir', 'checks' => [
            'php' => ['ok' => true, 'version' => PHP_VERSION],
            'pdfText' => ['ok' => false, 'fallback' => [['id' => self::PDF, 'title' => $title]], 'message' => "Aus einer PDF-Datei ließ sich kein Text lesen: $title (" . self::PDF . ').'],
        ]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /**
     * @param list<array<string, mixed>> $changes
     */
    private function publishWithNote(string $id, string $note, array $changes): void
    {
        @mkdir("$this->site/content/.changes/pending", 0777, true);
        file_put_contents("$this->site/content/.changes/pending/$id.json", json_encode(['id' => $id, 'status' => 'approved', 'format' => 2, 'author' => 'mcp:tk_01JFQ9N0B0DY00000000000000', 'approvedBy' => 'user:anna', 'note' => $note, 'changes' => $changes], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        [$exitCode, $stdout] = $this->leporello(['publish', $id]);
        self::assertSame(0, $exitCode, $stdout);
    }

    /** @param array<string, mixed> $set */
    private function plantPending(string $id, array $set, string $before, string $after): void
    {
        file_put_contents("$this->site/content/.changes/pending/$id.json", json_encode(['id' => $id, 'format' => 2, 'changes' => [['page' => self::KURS, 'field' => 'untertitel', 'before' => $before, 'after' => $after]]] + $set, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /**
     * @param array<string, mixed> $body
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function deployStep(string $step, array $body = []): array
    {
        $at = time();

        return $this->request('POST', "/_leporello/deploy/$step", ['X-Leporello-Deploy' => "$at." . hash_hmac('sha256', self::RELEASE . "\n$at", self::SECRET)], $body === [] ? '' : (string) json_encode($body));
    }

    /**
     * Every file of the webspace that holds $marker in its name or its bytes, in upper or lower case,
     * once gzip files are inflated and zips are read entry by entry.
     *
     * @return list<string> paths from the docroot, with `#<entry>` for one inside a zip
     */
    private function filesWith(string $marker): array
    {
        $found = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->site, \FilesystemIterator::SKIP_DOTS)) as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            $path = substr($file->getPathname(), strlen($this->site) + 1);
            foreach (self::texts($path, (string) file_get_contents($file->getPathname())) as $at => $text) {
                if (stripos("$at\n$text", $marker) !== false) {
                    $found[] = $at;
                }
            }
        }
        sort($found);

        return $found;
    }

    /** @return array<string, string> what a file says, by its path, and by entry for a zip */
    private static function texts(string $path, string $bytes): array
    {
        if (str_starts_with($bytes, "\x1f\x8b")) {
            return [$path => (string) gzdecode($bytes)];
        }
        if (!str_starts_with($bytes, 'PK')) {
            return [$path => $bytes];
        }
        $copy = (string) tempnam(sys_get_temp_dir(), 'leporello-zip-');
        file_put_contents($copy, $bytes);
        $zip = new \ZipArchive();
        $texts = [];
        if ($zip->open($copy, \ZipArchive::RDONLY) === true) {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                $texts += self::texts("$path#$name", (string) $zip->getFromIndex($i));
            }
            $zip->close();
        }
        unlink($copy);

        return $texts;
    }

    /** The `source` of a Translation made from $german. */
    private static function source(string $german): string
    {
        return substr(hash('sha256', json_encode($german, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)), 0, 16);
    }
}
