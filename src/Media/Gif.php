<?php

declare(strict_types=1);

namespace Leporello\Media;

/**
 * A GIF, which is stored as it came, since GD would keep only the first picture of an animated one.
 * Its comments and the data of programs, where XMP may say where a photo was taken, go.
 */
final class Gif
{
    /** The programs' blocks browsers read: how often the animation repeats. */
    private const array LOOPS = ['NETSCAPE2.0', 'ANIMEXTS1.0'];

    public static function starts(string $head): bool
    {
        return str_starts_with($head, 'GIF87a') || str_starts_with($head, 'GIF89a');
    }

    /** The GIF without them, or null when its blocks don't lead from the first byte to the last. */
    public static function cleaned(string $bytes): ?string
    {
        $end = strlen($bytes);
        $at = 13 + self::colours($bytes, 10);
        $kept = substr($bytes, 0, $at);
        $pictures = 0;
        while ($at < $end) {
            $start = $at;
            $keep = true;
            switch ($bytes[$at]) {
                case ';':
                    return $pictures > 0 && $at === $end - 1 ? "$kept;" : null;
                case ',':
                    $pictures++;
                    $at = self::blocks($bytes, $at + 11 + self::colours($bytes, $at + 9));
                    break;
                case '!':
                    $label = $bytes[$at + 1] ?? '';
                    $keep = $label !== "\xFE" && ($label !== "\xFF" || in_array(substr($bytes, $at + 3, 11), self::LOOPS, true));
                    $at = self::blocks($bytes, $at + 2);
                    break;
                default:
                    return null;
            }
            if ($keep) {
                $kept .= substr($bytes, $start, $at - $start);
            }
        }

        return null;
    }

    /** The size of the colour table that the flags at $flags announce. */
    private static function colours(string $bytes, int $flags): int
    {
        $flags = ord($bytes[$flags] ?? "\0");

        return ($flags & 0x80) === 0 ? 0 : 3 << ($flags & 7) + 1;
    }

    /** Where the data blocks that start at $at end: each says its length, and an empty one is the last. */
    private static function blocks(string $bytes, int $at): int
    {
        while (($length = ord($bytes[$at] ?? "\0")) > 0) {
            $at += $length + 1;
        }

        return $at + 1;
    }
}
