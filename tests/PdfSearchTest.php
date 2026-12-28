<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Seam 1: a PDF's text, extracted once at `media:import` and kept beside its bytes, makes it found
 * by `leporello search` while a listed Page links it. A PDF whose text can't be read, because the
 * parser fails or PHP runs out of memory, is still imported and found by its title and caption.
 */
final class PdfSearchTest extends TestCase
{
    use FixtureSite;
    use SearchPages;
    use TestPdfs;

    /** Brotbackkurs: listed, in German only, with a link Field. */
    private const string KURS = 'pg_01JFQ9BR0T0000000000000000';
    private const string ANMELDUNG = 'mailto:kurse@example.org';

    private const array PREISLISTE = [
        ['Preisliste der Backstube Möwe', 'Roggenmischbrot 4,20 €', 'Weißbrot (hell) 3,10 €'],
        ['Seite zwei: Öffnungszeiten', 'Straße am Hafen 1'],
    ];

    private static int $changeSets = 0;

    public function testAnImportedPdfKeepsItsTextAndIsFoundWhileAListedPageLinksIt(): void
    {
        [$id, $answer] = $this->import('preisliste.pdf', self::textPdf(...self::PREISLISTE));

        self::assertSame(['result' => 'live', 'media' => $id, 'text' => true], array_intersect_key($answer, array_flip(['result', 'media', 'text'])));
        $pdf = $this->current($id);
        $stem = substr($pdf, 0, 16);
        self::assertSame(["$stem.name", $pdf, "$stem.txt", 'media.json'], $this->filesIn($id));
        self::assertSame("Preisliste der Backstube Möwe\nRoggenmischbrot 4,20 €\nWeißbrot (hell) 3,10 €\nSeite zwei: Öffnungszeiten\nStraße am Hafen 1\n", $this->read("media/$id/$stem.txt"));
        self::assertSame(0, $this->search('Roggenmischbrot')['total'], 'A PDF that no Page links is not public, so search does not show it.');

        $this->publish([
            ['page' => $id, 'field' => 'title', 'lang' => 'de', 'before' => 'preisliste', 'after' => 'Preisliste'],
            ['page' => self::KURS, 'field' => 'anmeldung', 'before' => self::ANMELDUNG, 'after' => $id],
        ]);

        foreach (['Roggenmischbrot', 'Weißbrot hell', 'Strasse Hafen', 'Preisliste'] as $query) {
            $result = $this->search($query);
            self::assertSame(1, $result['total'], $query);
            self::assertSame("/media/$id/$stem/Preisliste.pdf", $result['hits'][0]['url'], $query);
            self::assertSame('Preisliste', $result['hits'][0]['title'], $query);
        }
        self::assertSame(0, $this->search('Roggenmischbrot', 'en')['total'], 'Brotbackkurs is not in English, so the English index leaves its PDF out.');

        $this->publish([['page' => self::KURS, 'field' => 'anmeldung', 'before' => $id, 'after' => self::ANMELDUNG]]);

        self::assertSame(0, $this->search('Roggenmischbrot')['total'], 'Unlinked again, the PDF leaves the index.');
        self::assertContains("$stem.txt", $this->filesIn($id), 'Its text stays, so linking it again needs no new extraction.');
    }

    /** @return iterable<string, array{string, list<string>}> how the PDF is made unreadable, and the PHP options of the import */
    public static function unreadablePdfs(): iterable
    {
        yield 'its text inflates past memory_limit' => ['huge', ['-d', 'memory_limit=64M']];
        yield 'the parser cannot read it' => ['flyer', []];
    }

    /** @param list<string> $php */
    #[DataProvider('unreadablePdfs')]
    public function testAPdfWhoseTextCannotBeReadIsImportedAndFoundByItsTitleAndCaption(string $kind, array $php): void
    {
        $file = "$this->site.pdf";
        $kind === 'huge' ? self::writeHugePdf($file, 80) : file_put_contents($file, file_get_contents(__DIR__ . '/fixtures/media/flyer.pdf') . "\n");

        [$exitCode, $stdout, $stderr] = $this->leporello(['media:import', $file], php: $php);

        self::assertSame(0, $exitCode, $stdout . $stderr);
        $answer = self::decode($stdout);
        self::assertSame(['live', false], [$answer['result'], $answer['text']], $stdout);
        $id = $answer['media'];
        self::assertIsString($id);
        $stem = substr($this->current($id), 0, 16);
        self::assertSame(["$stem.name", "$stem.pdf", 'media.json'], $this->filesIn($id), 'The record is live; no text is kept.');
        if ($kind === 'huge') {
            self::assertStringContainsString('Allowed memory size', $stderr, 'PHP really ran out of memory.');
        }

        $this->publish([
            ['page' => $id, 'field' => 'title', 'lang' => 'de', 'before' => basename($this->site), 'after' => 'Preisliste'],
            ['page' => $id, 'field' => 'caption', 'lang' => 'de', 'before' => null, 'after' => 'Brot und Brötchen für den Hofladen'],
            ['page' => self::KURS, 'field' => 'anmeldung', 'before' => self::ANMELDUNG, 'after' => $id],
        ]);

        foreach (['Preisliste', 'Hofladen', 'Brötchen'] as $query) {
            self::assertSame(["/media/$id/$stem/Preisliste.pdf"], array_column($this->search($query)['hits'], 'url'), $query);
        }
        self::assertSame(0, $this->search('Roggenmischbrot')['total']);
    }

    public function testAReplacedPdfIsFoundByItsNewTextAndRedactingTheOldBytesDeletesTheOldText(): void
    {
        [$id] = $this->import('preisliste.pdf', self::textPdf(...self::PREISLISTE));
        $old = substr($this->current($id), 0, 16);
        $this->publish([['page' => self::KURS, 'field' => 'anmeldung', 'before' => self::ANMELDUNG, 'after' => $id]]);
        file_put_contents("$this->site.pdf", self::textPdf(['Preisliste ab Januar', 'Kürbiskernbrot 4,80 €']));

        [$exitCode, $stdout] = $this->leporello(['media:replace', $id, "$this->site.pdf"]);

        self::assertSame(0, $exitCode, $stdout);
        self::assertTrue(self::decode($stdout)['text']);
        $new = substr($this->current($id), 0, 16);
        self::assertSame(["/media/$id/$new/preisliste.pdf"], array_column($this->search('Kürbiskernbrot')['hits'], 'url'));
        self::assertSame(0, $this->search('Roggenmischbrot')['total'], 'The old version is not searched.');

        [$exitCode, $stdout] = $this->leporello(['redact', $id, '$file', 'Löschantrag vom 3. März']);

        self::assertSame(0, $exitCode, $stdout);
        self::assertSame(["media/$id/$old.pdf", "media/$id/$old.txt"], self::decode($stdout)['purged']);
        self::assertSame(["$new.name", "$new.pdf", "$new.txt", 'media.json'], $this->filesIn($id), 'What the old version was called goes with its bytes.');
    }

    /** @return iterable<string, array{list<string>}> what is imported beside the PDF */
    public static function importsOfAPdf(): iterable
    {
        yield 'alone' => [[]];
        yield 'with another file' => [[__DIR__ . '/fixtures/media/foto.jpg']];
    }

    /** @param list<string> $beside */
    #[DataProvider('importsOfAPdf')]
    public function testAPdfThatAPageLinksWhileItsTextIsReadIsFoundByThatText(array $beside): void
    {
        file_put_contents("$this->site.pdf", self::textPdf(...self::PREISLISTE));
        $env = ['LEPORELLO_TEST_PAUSE_AT' => 'pdfRead:3'] + getenv();
        $import = proc_open([PHP_BINARY, dirname(__DIR__) . '/bin/leporello', 'media:import', "$this->site.pdf", ...$beside], [1 => ['pipe', 'w']], $pipes, $this->site, $env);
        self::assertIsResource($import);
        $log = "$this->site/content/.changes/log/0000/00000001.json";
        $until = microtime(true) + 10;
        while (!is_file($log) && microtime(true) < $until) {
            usleep(20_000);
            clearstatcache();
        }
        $changes = self::decode((string) file_get_contents($log))['changes'];
        self::assertIsArray($changes);
        $id = array_column($changes, 'page')[0];

        $this->publish([['page' => self::KURS, 'field' => 'anmeldung', 'before' => self::ANMELDUNG, 'after' => $id]]);
        self::assertSame(0, $this->search('Roggenmischbrot')['total'], 'The text is not read yet.');
        self::assertStringContainsString('"text": true', (string) stream_get_contents($pipes[1]));
        proc_close($import);
        unlink("$this->site.pdf");

        self::assertSame(1, $this->search('Roggenmischbrot')['total']);
    }

    public function testAFileThatNoPageUsesLeavesTheSearchIndexAsItIs(): void
    {
        $this->publish([['page' => self::KURS, 'field' => 'anmeldung', 'before' => self::ANMELDUNG, 'after' => 'mailto:backstube@example.org']]);
        $before = $this->manifest();
        file_put_contents("$this->site.pdf", self::textPdf(...self::PREISLISTE));

        [$exitCode, $stdout, $trace] = $this->leporello(['media:import', "$this->site.pdf", __DIR__ . '/fixtures/media/foto.jpg'], ['LEPORELLO_TEST_TRACE' => '1']);

        unlink("$this->site.pdf");
        self::assertSame(0, $exitCode, $stdout);
        $files = self::decode($stdout)['files'];
        self::assertIsArray($files);
        [$pdf, $photo] = array_column($files, 'media');
        self::assertIsString($pdf);
        self::assertIsString($photo);
        self::assertSame([true], array_column($files, 'text'));
        self::assertStringNotContainsString('indexWritten', $trace, 'No index is built.');
        self::assertEquals(['seq' => 2] + $before, $this->manifest());

        // Its metadata, and another file's deletion, change nothing either.
        $this->publish([['page' => $pdf, 'field' => 'title', 'before' => basename($this->site), 'after' => 'Preisliste']]);
        self::assertSame(0, $this->leporello(['media:delete', $photo])[0]);
        self::assertEquals(['seq' => 4] + $before, $this->manifest());

        $this->publish([['page' => self::KURS, 'field' => 'anmeldung', 'before' => 'mailto:backstube@example.org', 'after' => $pdf]]);
        self::assertSame(1, $this->search('Roggenmischbrot')['total'], 'Once a Page links it, search finds what it says.');
        $this->publish([['page' => $pdf, 'field' => 'title', 'before' => 'Preisliste', 'after' => 'Brotkarte']]);
        self::assertSame(1, $this->search('Brotkarte')['total'], 'And then a change to it counts.');
    }

    /** @return array<mixed> the German index's manifest */
    private function manifest(): array
    {
        return self::decode($this->read('search/de/manifest.json'));
    }

    /** @return array{string, array<mixed>} the new file's ID and what the import answered */
    private function import(string $name, string $bytes): array
    {
        $file = "$this->site.import/$name";
        @mkdir(dirname($file));
        file_put_contents($file, $bytes);
        [$exitCode, $stdout, $stderr] = $this->leporello(['media:import', $file]);
        self::assertSame(0, $exitCode, $stdout . $stderr);
        $answer = self::decode($stdout);
        self::assertIsString($answer['media']);

        return [$answer['media'], $answer];
    }

    /** @param list<array<string, mixed>> $changes */
    private function publish(array $changes): void
    {
        $id = sprintf('cs_01JFQ8M3XK7T9V2B5N4R6W%04d', ++self::$changeSets);
        @mkdir("$this->site/content/.changes/pending");
        file_put_contents("$this->site/content/.changes/pending/$id.json", json_encode(
            ['id' => $id, 'status' => 'editing', 'format' => 2, 'author' => 'user:anna', 'changes' => $changes],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        ) . "\n");
        [$exitCode, $stdout] = $this->leporello(['publish', $id]);
        self::assertSame(0, $exitCode, $stdout);
    }

    /** The name of the file's current version. */
    private function current(string $id): string
    {
        $file = self::decode($this->read("media/$id/media.json"))['file'];
        self::assertIsArray($file);
        $name = $file['name'];
        self::assertIsString($name);

        return $name;
    }

    /** @return list<string> the files in the media file's folder, sorted */
    private function filesIn(string $id): array
    {
        return array_values(array_diff(scandir("$this->site/media/$id") ?: [], ['.', '..']));
    }

    protected function tearDown(): void
    {
        foreach (["$this->site.pdf", "$this->site.import"] as $extra) {
            if (file_exists($extra)) {
                self::removeTree($extra);
            }
        }
        self::removeTree($this->site);
    }
}
