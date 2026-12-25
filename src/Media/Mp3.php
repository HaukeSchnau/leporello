<?php

declare(strict_types=1);

namespace Leporello\Media;

/**
 * An MP3, which has no header: it is a run of frames, each of which says its own length, between the
 * tags that name the recording. Players skip what is neither, and many recordings hold some of it: a
 * last frame cut off, a stray byte, lyrics after the end. So that every byte of a stored file is still
 * a frame, a tag or zero, such a rest is overwritten or cut off.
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

    /** The most bytes in one place that may be neither a frame nor a tag. */
    private const int MAX_JUNK = 1 << 16;

    /** A recording has a few such places. More are a file made to keep the server busy. */
    private const int MAX_GAPS = 1000;

    /** No frame is longer. */
    private const int MAX_FRAME = 1441;

    public static function starts(string $head): bool
    {
        return str_starts_with($head, 'ID3') || self::frame($head) > 0;
    }

    /**
     * Goes through the file from its first byte to its last and cleans it in place: what is between
     * frames becomes zeros, and what follows the last whole frame or tag is cut off.
     *
     * @param string $path a file of the Site's own, never the person's
     * @return bool whether it is an MP3, which has two frames at least
     */
    public static function clean(string $path): bool
    {
        $file = fopen($path, 'r+');
        if ($file === false) {
            throw new \RuntimeException("Could not open $path.");
        }
        try {
            return self::cleaned($file, (int) filesize($path));
        } finally {
            fclose($file);
        }
    }

    /** @param resource $file */
    private static function cleaned($file, int $size): bool
    {
        $at = $frames = $gaps = 0;
        while ($at < $size) {
            fseek($file, $at);
            $head = (string) fread($file, 16);
            $frame = self::frame($head);
            $length = $frame > 0 ? $frame : self::tag($head, $size - $at);
            if ($length === 0) {
                // Taggers leave room between their tag and the first frame.
                fseek($file, $at);
                $length = strspn((string) fread($file, 8192), "\0");
            }
            if ($length > 0 && $at + $length <= $size) {
                $frames += $frame > 0 ? 1 : 0;
                $at += $length;
                continue;
            }
            if (++$gaps > self::MAX_GAPS) {
                return false;
            }
            $junk = self::junk($file, $at);
            if ($junk !== null) {
                fseek($file, $at);
                fwrite($file, str_repeat("\0", $junk));
                $at += $junk;
                continue;
            }

            return $frames > 1 && $size - $at <= self::MAX_JUNK && ftruncate($file, max(0, $at));
        }

        return $frames > 1;
    }

    /**
     * How many bytes from $at on are junk before two frames follow each other, or null when none do so
     * soon enough. One alone may be chance: two set bytes look like the start of a frame.
     *
     * @param resource $file
     */
    private static function junk($file, int $at): ?int
    {
        fseek($file, $at);
        $bytes = (string) stream_get_contents($file, self::MAX_JUNK + 2 * self::MAX_FRAME);
        $start = 0;
        while (($start = strpos($bytes, "\xFF", $start + 1)) !== false && $start <= self::MAX_JUNK) {
            $frame = self::frame(substr($bytes, $start, 4));
            $next = $frame === 0 ? 0 : self::frame(substr($bytes, $start + $frame, 4));
            if ($next > 0 && $start + $frame + $next <= strlen($bytes)) {
                return $start;
            }
        }

        return null;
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
            str_starts_with($head, 'TAG') && $left >= 128 => 128,
            default => 0,
        };
    }
}
