<?php

declare(strict_types=1);

namespace Leporello\Media;

/**
 * A WAV, which is a RIFF file of chunks, each with its name and its size. Every browser plays the sound
 * when it is plain samples. The other chunks name the recording, and a field recorder writes there where
 * it was made, so they become `JUNK` chunks of zeros, in place.
 */
final class Wav
{
    /** The formats every browser plays: whole numbers, or 32-bit floats. */
    private const array BITS = [1 => [8, 16, 24, 32], 3 => [32]];

    /** A `fmt ` chunk may say that the format's number comes later, in the first bytes of an ID. */
    private const int EXTENSIBLE = 0xFFFE;

    /** A recording has a handful of chunks. More than this is a file made to keep the server busy. */
    private const int MAX_CHUNKS = 10_000;

    public static function starts(string $head): bool
    {
        return str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WAVE';
    }

    /**
     * Checks that the chunks fill the file from its first byte to its last, and takes out in place what
     * no player needs.
     *
     * @param string $path a file of the Site's own, never the person's
     * @param string $name the client's file name, for messages
     */
    public static function clean(string $path, string $name): void
    {
        $file = fopen($path, 'r+');
        if ($file === false) {
            throw new \RuntimeException("Could not open $path.");
        }
        try {
            self::cleaned($file, (int) filesize($path), $name);
        } finally {
            fclose($file);
        }
    }

    /** @param resource $file */
    private static function cleaned($file, int $size, string $name): void
    {
        $damaged = new Refused(Refusal::Damaged, "$name is cut short or damaged.");
        $format = false;
        $data = 0;
        $chunks = 0;
        for ($at = 12; $at < $size; $at = $end) {
            fseek($file, $at);
            $head = (string) fread($file, 8);
            if (strlen($head) < 8 || ++$chunks > self::MAX_CHUNKS) {
                throw $damaged;
            }
            $length = self::number($head, 4, 4);
            // A chunk of odd length has a byte after it, which some programs leave out at the end.
            $end = $at + 8 + $length + $length % 2;
            if ($at + 8 + $length > $size) {
                throw $damaged;
            }
            $type = substr($head, 0, 4);
            if ($type === 'fmt ' && !$format) {
                self::isPlayed((string) stream_get_contents($file, 40), $length) || throw new Refused(Refusal::WavFormat, "$name is a WAV with compressed sound, which not every browser plays. Save it as MP3.");
                $format = true;
            } elseif ($type === 'data' && $format) {
                $data++;
            } else {
                fseek($file, $at);
                fwrite($file, 'JUNK');
                fseek($file, $at + 8);
                for ($left = $length; $left > 0; $left -= 1 << 16) {
                    fwrite($file, str_repeat("\0", min($left, 1 << 16)));
                }
            }
        }
        if ($data !== 1) {
            throw $damaged;
        }
        // Programs that write while they record often leave the whole file's size out.
        fseek($file, 4);
        fwrite($file, pack('V', $size - 8));
    }

    private static function isPlayed(string $format, int $length): bool
    {
        $kind = self::number($format, 0, 2);
        if ($kind === self::EXTENSIBLE && $length >= 40) {
            $kind = self::number($format, 24, 2);
        }

        return $length >= 16 && self::number($format, 2, 2) > 0 && in_array(self::number($format, 14, 2), self::BITS[$kind] ?? [], true);
    }

    /** A number of $length bytes, the smallest first. */
    private static function number(string $bytes, int $at, int $length): int
    {
        $number = 0;
        for ($i = 0; $i < $length; $i++) {
            $number |= ord($bytes[$at + $i] ?? "\0") << 8 * $i;
        }

        return $number;
    }
}
