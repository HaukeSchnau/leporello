<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Seam 2 on Apache: the starter Site with a PDF its home page links. What the browser's search
 * client reads is served as files: the PDF's row in the index's metadata, its text in its own
 * fragment for the excerpt, and the PDF itself, which downloads as an attachment. The text kept in
 * the library is not served.
 */
#[Group('apache')]
final class PdfSearchApacheTest extends TestCase
{
    use ApacheWebspace;
    use TestPdfs;

    private const string HOME = 'pg_01MAC74CGMC8CQ4X2HYD3WR07T';
    private const string HERO = 'se_01MAC74CGMYGMCGGXXPRSWMTQF';

    protected static function siteFixture(): string
    {
        return dirname(__DIR__) . '/starter';
    }

    public function testAPdfHitHasItsRowAndExcerptInTheIndexAndDownloadsAsAnAttachment(): void
    {
        $bytes = self::textPdf(['Preisliste der Backstube Möwe', 'Roggenmischbrot 4,20 €'], ['Kürbiskernbrot 4,80 €']);
        file_put_contents("$this->site.pdf", $bytes);
        [$exitCode, $stdout] = $this->leporello(['media:import', "$this->site.pdf"]);
        unlink("$this->site.pdf");
        self::assertSame(0, $exitCode, $stdout);
        $id = self::decode($stdout)['media'];
        self::assertIsString($id);
        $stem = substr(hash('sha256', $bytes), 0, 16);
        [$name, $url] = ["$stem.pdf", "/media/$id/$stem/Preisliste.pdf"];
        $this->publish([
            ['page' => $id, 'field' => 'title', 'lang' => 'de', 'before' => basename($this->site), 'after' => 'Preisliste'],
            ['page' => self::HOME, 'field' => 'inhalt/' . self::HERO . '/ziel', 'before' => 'pg_01MAC74CGM9KQD1MBMR9VNNMZP', 'after' => $id],
        ]);

        [$exitCode, $stdout] = $this->leporello(['search', 'Kürbiskernbrot']);
        self::assertSame(0, $exitCode, $stdout);
        $hits = self::decode($stdout)['hits'];
        self::assertIsArray($hits);
        self::assertCount(1, $hits);
        self::assertIsArray($hits[0]);
        self::assertSame([$url, 'Preisliste'], [$hits[0]['url'], $hits[0]['title']]);

        $manifest = self::decode($this->served('/search/de/manifest.json', 'application/json'));
        $version = $manifest['version'];
        $bucket = $manifest['bucket'];
        self::assertIsString($version);
        self::assertIsInt($bucket);
        $doc = null;
        for ($n = 0; $doc === null && $n * $bucket < $manifest['n']; $n++) {
            foreach (self::decode((string) gzdecode($this->served("/search/de/$version/m/$n.gz", 'application/gzip'))) as $i => $row) {
                $doc = $row === [$url, 'Preisliste'] ? $n * $bucket + $i : $doc;
            }
        }
        self::assertIsInt($doc, 'The PDF has its row in the metadata: its URL and title.');
        self::assertSame("Preisliste der Backstube Möwe\nRoggenmischbrot 4,20 €\nKürbiskernbrot 4,80 €", gzdecode($this->served("/search/de/$version/f/$doc.gz", 'application/gzip')), 'Its fragment holds the text an excerpt is cut from.');

        $pdf = $this->get($url);
        self::assertSame(200, $pdf['status'], $this->serverLog());
        self::assertSame("media/$id/$name", $this->lastServed(), 'Apache serves the file itself, not PHP.');
        self::assertSame($bytes, $pdf['body']);
        self::assertSame('application/pdf', $pdf['headers']['content-type'] ?? null);
        self::assertSame('attachment', $pdf['headers']['content-disposition'] ?? null);
        self::assertSame('nosniff', $pdf['headers']['x-content-type-options'] ?? null);

        $text = '/media/' . $id . '/' . $stem . '.txt';
        self::assertFileExists($this->site . $text);
        self::assertContains($this->get($text)['status'], [403, 404], 'The kept text is only for the index.');
    }

    /** A file Apache serves itself, with its type. */
    private function served(string $path, string $type): string
    {
        $answer = $this->get($path);
        self::assertSame(200, $answer['status'], $path);
        self::assertSame(ltrim($path, '/'), $this->lastServed(), $path);
        self::assertSame($type, $answer['headers']['content-type'] ?? null, $path);

        return $answer['body'];
    }

    /** @param list<array<string, mixed>> $changes published at once, by Anna */
    private function publish(array $changes): void
    {
        $id = 'cs_01JFQ8M3XK7T9V2B5N4R6W8Y0Z';
        @mkdir("$this->site/content/.changes/pending");
        file_put_contents("$this->site/content/.changes/pending/$id.json", json_encode(
            ['id' => $id, 'status' => 'editing', 'format' => 2, 'author' => 'user:anna', 'changes' => $changes],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        ));
        [$exitCode, $stdout] = $this->leporello(['publish', $id]);
        self::assertSame(0, $exitCode, $stdout);
    }
}
