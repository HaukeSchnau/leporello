<?php

declare(strict_types=1);

namespace Leporello\Media;

use Leporello\TestHooks;
use Smalot\PdfParser\Config;
use Smalot\PdfParser\Parser;

/**
 * A PDF's text, for search. It is read once, when the version's bytes are stored, and kept beside
 * them as `<hash>.txt`, named after the version it was read from, so it is purged with those bytes.
 * A version without one could not be read: the parser failed on it, or ran PHP out of memory. Search
 * then finds the PDF by its title and caption alone, and the doctor check lists it.
 *
 * @phpstan-import-type Version from Upload
 */
final class PdfText
{
    /** Freed for the shutdown after PHP runs out of memory, so $died can still run. */
    private const int RESERVE = 256 * 1024;

    /** @var array{\Closure(): void, string}|null while a PDF is read: what runs if the process dies, and the memory freed for it */
    private static ?array $reading = null;

    /**
     * Reads the version's text and stores it beside its bytes, or stores nothing when the parser
     * fails. A fatal error while it reads, such as running out of memory, ends the process: $died
     * runs from the shutdown, with a little memory freed for it.
     *
     * @param Version $version
     * @param \Closure(): void $died
     * @return bool whether the text is stored
     */
    public static function store(Library $library, string $id, array $version, \Closure $died): bool
    {
        self::$reading = [$died, str_repeat("\0", self::RESERVE)];
        register_shutdown_function(static function (): void {
            $died = self::$reading[0] ?? null;
            self::$reading = null;
            if ($died !== null) {
                $died();
            }
        });
        $text = self::read((string) file_get_contents($library->path($id, $version)));
        self::$reading = null;
        if ($text === null) {
            return false;
        }
        TestHooks::crashPoint('pdfRead');
        $library->store($id, [self::name($version['name']) => $text]);

        return true;
    }

    /** The name of the text read from the version named $version. */
    public static function name(string $version): string
    {
        return pathinfo($version, PATHINFO_FILENAME) . '.txt';
    }

    /** The PDF's text, one line of text per line, or null when the parser fails on it. */
    private static function read(string $bytes): ?string
    {
        $config = new Config();
        $config->setRetainImageContent(false);
        // A broken PDF makes the parser warn as it goes; whether it then returns or throws decides.
        set_error_handler(static fn (): bool => true);
        try {
            $text = (new Parser([], $config))->parseContent($bytes)->getText();
        } catch (\Throwable) {
            return null;
        } finally {
            restore_error_handler();
        }
        $lines = [];
        foreach (preg_split('/\R/u', mb_scrub($text, 'UTF-8')) ?: [] as $line) {
            $line = trim((string) preg_replace('/[\s\p{Z}]+/u', ' ', $line));
            if ($line !== '') {
                $lines[] = $line;
            }
        }

        return $lines === [] ? '' : implode("\n", $lines) . "\n";
    }
}
