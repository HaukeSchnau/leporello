<?php

declare(strict_types=1);

namespace Leporello\Tests;

/** Films made for a test, box by box, for what no encoder writes on request. */
trait TestFilms
{
    private static function box(string $type, string ...$content): string
    {
        $content = implode('', $content);

        return pack('N', 8 + strlen($content)) . $type . $content;
    }

    /**
     * A film of one picture track whose one sample is $samples, with $more beside its track in `moov`.
     * No player shows it; to the library it is whole.
     */
    private static function film(string $samples, string $more = '', string $brand = 'isom', string $handler = 'vide', ?string $codec = null): string
    {
        $head = self::box('ftyp', $brand, "\0\0\2\0", 'isommp41');
        $track = self::track($handler, strlen($head) + 8, [strlen($samples)], $codec);

        return $head . self::box('mdat', $samples) . self::box('moov', self::box('mvhd', str_repeat("\0", 100)), $track, $more);
    }

    /**
     * A track with all its samples in one chunk.
     *
     * @param list<int> $sizes each sample's
     * @param ?string $codec null for the one the kind of track usually has
     * @param bool $wide whether the offset takes 64 bits, as in a film over 4 GB
     */
    private static function track(string $handler, int $offset, array $sizes, ?string $codec = null, bool $wide = false): string
    {
        $codec ??= $handler === 'soun' ? 'mp4a' : 'avc1';

        return self::box(
            'trak',
            self::box('tkhd', str_repeat("\0", 84)),
            self::box(
                'mdia',
                self::box('mdhd', str_repeat("\0", 24)),
                self::box('hdlr', str_repeat("\0", 8), $handler, str_repeat("\0", 13)),
                self::box('minf', self::box(
                    'stbl',
                    self::box('stsd', pack('N*', 0, 1), self::box($codec, str_repeat("\0", 78))),
                    self::box('stsc', pack('N*', 0, 1, 1, count($sizes), 1)),
                    self::box('stsz', pack('N*', 0, 0, count($sizes), ...$sizes)),
                    $wide ? self::box('co64', pack('NNJ', 0, 1, $offset)) : self::box('stco', pack('N*', 0, 1, $offset)),
                )),
            ),
        );
    }

    /** Writes a film of $megabytes MB to $path in pieces, so the test itself never holds it. */
    private static function writeLongFilm(string $path, int $megabytes): void
    {
        $head = self::box('ftyp', 'isom', "\0\0\2\0", 'isommp41');
        $file = fopen($path, 'w');
        self::assertIsResource($file);
        fwrite($file, $head . pack('N', 8 + ($megabytes << 20)) . 'mdat');
        $piece = str_repeat('Leporello is long.', 1 << 16);
        for ($left = $megabytes << 20; $left > 0; $left -= strlen($piece)) {
            fwrite($file, substr($piece, 0, $left));
        }
        fwrite($file, self::box('moov', self::box('mvhd', str_repeat("\0", 100)), self::track('vide', strlen($head) + 8, [$megabytes << 20])));
        fclose($file);
    }
}
