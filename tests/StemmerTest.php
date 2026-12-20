<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Runs the PHP and the JS stemmer as processes, one word per line in and one stem per line out, the way the
 * index builder and the browser client each stem. Needs `node` on PATH and SNOWBALL_DATA pointing at a checkout
 * of snowball-data; the dev shell and the flake checks set both.
 */
final class StemmerTest extends TestCase
{
    /** @return iterable<string, array{string, string, string}> */
    public static function runtimesAndLanguages(): iterable
    {
        foreach (['php', 'js'] as $runtime) {
            yield "$runtime de" => [$runtime, 'de', 'german'];
            yield "$runtime en" => [$runtime, 'en', 'english'];
        }
    }

    #[DataProvider('runtimesAndLanguages')]
    public function testStemsSnowballsSampleVocabularyAsTheReferenceOutputDoes(
        string $runtime,
        string $language,
        string $snowballName,
    ): void {
        $data = getenv('SNOWBALL_DATA');
        self::assertIsString($data, 'SNOWBALL_DATA is not set; run inside `nix develop` or `nix flake check`');
        $vocabulary = self::read("$data/$snowballName/voc.txt");
        $expected = self::read("$data/$snowballName/output.txt");

        $actual = self::stem($runtime, $language, $vocabulary);

        // assertSame on 40,000 lines prints an unreadable diff; report the first mismatch instead.
        $words = explode("\n", $vocabulary);
        $expectedStems = explode("\n", $expected);
        $actualStems = explode("\n", $actual);
        foreach ($expectedStems as $i => $stem) {
            self::assertSame($stem, $actualStems[$i] ?? null, "$runtime $language stems \"{$words[$i]}\"");
        }
        self::assertCount(count($expectedStems), $actualStems);
    }

    /** German spellings without ß or umlauts meet the spellings with them. */
    public function testPhpAndJsFoldSharpSAndUmlautSpellingsIdentically(): void
    {
        $words = [
            'straße' => 'strass',
            'strasse' => 'strass',
            'schülerzeitung' => 'schulerzeit',
            'schuelerzeitung' => 'schulerzeit',
            'förderverein' => 'forderverein',
            'foerderverein' => 'forderverein',
            'schulbücher' => 'schulbuch',
            'schulbuecher' => 'schulbuch',
            'mädchen' => 'madch',
            'maedchen' => 'madch',
            'größe' => 'gross',
            'groesse' => 'gross',
            // After q, ue is a u followed by an e, not ü.
            'quelle' => 'quell',
            'aquarell' => 'aquarell',
        ];
        $input = implode("\n", array_keys($words)) . "\n";
        $expected = implode("\n", $words) . "\n";

        self::assertSame($expected, self::stem('php', 'de', $input));
        self::assertSame($expected, self::stem('js', 'de', $input));
    }

    private static function stem(string $runtime, string $language, string $words): string
    {
        $command = match ($runtime) {
            'php' => [PHP_BINARY, __DIR__ . '/stemwords.php', $language],
            'js' => ['node', __DIR__ . '/stemwords.mjs', $language],
            default => self::fail("unknown runtime $runtime"),
        };
        // The vocabularies are larger than a pipe buffer, so stdin comes from a file to avoid a deadlock.
        $in = tmpfile();
        self::assertIsResource($in);
        fwrite($in, $words);
        rewind($in);
        $process = proc_open($command, [0 => $in, 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);

        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        $exitCode = proc_close($process);
        self::assertSame(0, $exitCode, "$runtime stemmer failed: $stderr");
        self::assertIsString($stdout);

        return $stdout;
    }

    private static function read(string $path): string
    {
        $contents = file_get_contents($path);
        self::assertIsString($contents, "cannot read $path");

        return $contents;
    }
}
