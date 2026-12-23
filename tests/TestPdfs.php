<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Assert;

/** PDFs made for a test, as an office suite exports them: text pages in a standard font. */
trait TestPdfs
{
    /**
     * A PDF with one page per list of lines, in Helvetica with the Windows encoding, so ä and ß
     * are one byte each, as most office exports write German text.
     *
     * @param list<string> ...$pages each page's lines, in UTF-8
     */
    private static function textPdf(array ...$pages): string
    {
        $streams = array_map(static function (array $lines): string {
            $content = "BT /F1 12 Tf 72 720 Td 14 TL\n";
            foreach ($lines as $line) {
                $content .= '(' . self::pdfString($line) . ") '\n";
            }

            return $content . 'ET';
        }, $pages);

        return self::pdfOf(array_values($streams), compress: true);
    }

    /**
     * A PDF of a few kilobytes whose one page's text inflates to $megabytes MB, more than a capped
     * `memory_limit` holds while the parser reads it. Written to $path in pieces, so the test itself
     * never holds the inflated text.
     */
    private static function writeHugePdf(string $path, int $megabytes): void
    {
        $line = '(' . self::pdfString('Roggenmischbrot Weizenmischbrot Dinkelvollkornbrot Sauerteigbrot') . ") '\n";
        $deflate = deflate_init(ZLIB_ENCODING_DEFLATE, ['level' => 9]);
        Assert::assertNotFalse($deflate);
        $stream = deflate_add($deflate, "BT /F1 12 Tf 72 720 Td 14 TL\n", ZLIB_NO_FLUSH);
        $chunk = str_repeat($line, intdiv(1 << 20, strlen($line)));
        for ($i = 0; $i < $megabytes; $i++) {
            $stream .= deflate_add($deflate, $chunk, ZLIB_NO_FLUSH);
        }
        $stream .= deflate_add($deflate, 'ET', ZLIB_FINISH);
        file_put_contents($path, self::pdfOf([$stream], compress: false, filter: true));
    }

    /**
     * @param list<string> $streams each page's content stream
     * @param bool $compress whether to deflate the streams here
     * @param bool $filter whether the streams are deflated, here or by the caller
     */
    private static function pdfOf(array $streams, bool $compress, bool $filter = false): string
    {
        $filter = $filter || $compress;
        $count = count($streams);
        $kids = implode(' ', array_map(static fn (int $n) => (4 + 2 * $n) . ' 0 R', array_keys($streams)));
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            "<< /Type /Pages /Kids [$kids] /Count $count >>",
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
        ];
        foreach ($streams as $n => $stream) {
            $content = 5 + 2 * $n;
            $objects[] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R >> >> /Contents $content 0 R >>";
            $bytes = $compress ? (string) gzcompress($stream, 9) : $stream;
            $objects[] = '<< /Length ' . strlen($bytes) . ($filter ? ' /Filter /FlateDecode' : '') . " >>\nstream\n$bytes\nendstream";
        }
        $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        foreach ($objects as $i => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($i + 1) . " 0 obj\n$object\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf . 'trailer << /Size ' . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
    }

    /** $text as the bytes of a PDF string literal in the Windows encoding. */
    private static function pdfString(string $text): string
    {
        $bytes = mb_convert_encoding($text, 'Windows-1252', 'UTF-8');

        return strtr($bytes, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']);
    }
}
