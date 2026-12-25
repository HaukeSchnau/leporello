<?php

declare(strict_types=1);

namespace Leporello\Media;

/**
 * An MP3, which has no header: it is a run of frames, each of which says its own length, between the
 * tags that name the recording. So it is sound when frame follows frame from the first byte to the last.
 */
final class Mp3
{
    /** Kilobits a second by the index in the frame's header, for MPEG 1, and for MPEG 2 and 2.5. */
    private const array BITRATES = [
        [0, 32, 40, 48, 56, 64, 80, 96, 112, 128, 160, 192, 224, 256, 320],
        [0, 8, 16, 24, 32, 40, 48, 56, 64, 80, 96, 112, 128, 144, 160],
    ];

    /** Hertz by the version's two bits, then by the index. 1 is no version. */
    private const array RATES = [0 => [11025, 12000, 8000], 2 => [22050, 24000, 16000], 3 => [44100, 48000, 32000]];

    public static function starts(string $head): bool
    {
        return str_starts_with($head, 'ID3') || self::frame($head) > 0;
    }

    /** Whether the whole file is frames and tags, and ends where the last one does. */
    public static function isWhole(string $path): bool
    {
        $file = fopen($path, 'r');
        if ($file === false) {
            throw new \RuntimeException("Could not open $path.");
        }
        $size = (int) filesize($path);
        $at = 0;
        $frames = 0;
        while ($at < $size) {
            fseek($file, $at);
            $head = (string) fread($file, 16);
            $length = self::frame($head);
            $frames += $length > 0 ? 1 : 0;
            $length = $length > 0 ? $length : self::tag($head, $size - $at);
            if ($length === 0) {
                // Taggers leave room between their tag and the first frame.
                fseek($file, $at);
                $length = strspn((string) fread($file, 8192), "\0");
            }
            if ($length === 0) {
                break;
            }
            $at += $length;
        }
        fclose($file);

        return $frames > 0 && $at === $size;
    }

    /** The length of the frame that starts with $head, 0 when none does. */
    private static function frame(string $head): int
    {
        if (strlen($head) < 4 || $head[0] !== "\xFF") {
            return 0;
        }
        [$second, $third] = [ord($head[1]), ord($head[2])];
        $version = $second >> 3 & 3;
        $bitrate = self::BITRATES[$version === 3 ? 0 : 1][$third >> 4] ?? 0;
        $rate = self::RATES[$version][$third >> 2 & 3] ?? 0;
        // Eleven set bits, then the version, then 01 for layer III.
        if ($second >> 5 !== 7 || ($second >> 1 & 3) !== 1 || $bitrate === 0 || $rate === 0) {
            return 0;
        }

        return intdiv(($version === 3 ? 144_000 : 72_000) * $bitrate, $rate) + ($third >> 1 & 1);
    }

    /** The length of the ID3 or APE tag that starts with $head, $left bytes before the file's end, 0 when none does. */
    private static function tag(string $head, int $left): int
    {
        if (strlen($head) < 16) {
            return 0;
        }

        return match (true) {
            // Seven bits a byte. A footer repeats the header.
            str_starts_with($head, 'ID3') => 10 + (ord($head[6]) << 21 | ord($head[7]) << 14 | ord($head[8]) << 7 | ord($head[9])) + ((ord($head[5]) & 0x10) > 0 ? 10 : 0),
            str_starts_with($head, 'APETAGEX') => 32 + (ord($head[12]) | ord($head[13]) << 8 | ord($head[14]) << 16 | ord($head[15]) << 24),
            str_starts_with($head, 'TAG') && $left === 128 => 128,
            default => 0,
        };
    }
}
