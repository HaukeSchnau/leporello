<?php

declare(strict_types=1);

namespace Leporello\Media;

/**
 * What stands around a photo that shows whole in a shape other than its own: the colours of its edges going on, so
 * that a gym's wall reaches up to the card's edge and its floor down to it. It takes three by three colours, each outer
 * one the mean of the photo's edge there, and the browser stretches an image of them over the shape.
 *
 * It is made from the narrowest file of the photo whenever a page renders, so a photo from any release has it.
 */
final class Surround
{
    /** How much of the photo counts as its edge. More brings the people at it into the colour. panel/src/PhotoPoint.tsx has the same. */
    private const float EDGE = 0.04;

    /** The image's width and height. A browser without a graphics card stretches each pixel in sixteen steps, which three pixels would show as bars. */
    private const int SIZE = 15;

    /**
     * The image as a `data:` address, or null where the photo shows on what the Site has behind it: one that lets it
     * through, such as a logo, and any photo on a host without GD.
     */
    public static function of(string $path): ?string
    {
        $bytes = extension_loaded('gd') ? @file_get_contents($path) : false;
        $photo = $bytes === false ? false : @imagecreatefromstring($bytes);
        $tiny = imagecreatetruecolor(3, 3);
        if ($photo === false || $tiny === false) {
            return null;
        }
        if (!imageistruecolor($photo)) {
            imagepalettetotruecolor($photo);
        }
        imagealphablending($tiny, false);
        $across = self::parts(imagesx($photo));
        $down = self::parts(imagesy($photo));
        foreach ($across as $x => [$left, $width]) {
            foreach ($down as $y => [$top, $height]) {
                imagecopyresampled($tiny, $photo, $x, $y, $left, $top, 1, 1, $width, $height);
                if (((int) imagecolorat($tiny, $x, $y) >> 24) > 0) {
                    return null;
                }
            }
        }
        ob_start();
        imagepng(self::smooth($tiny));

        return 'data:image/png;base64,' . base64_encode((string) ob_get_clean());
    }

    /** The three by three colours running into each other. */
    private static function smooth(\GdImage $colours): \GdImage
    {
        $smooth = imagecreatetruecolor(self::SIZE, self::SIZE);
        // Where each pixel's middle lies between the middles of the three.
        $at = static fn (int $i): float => max(0.0, min(2.0, ($i + 0.5) * 3 / self::SIZE - 0.5));
        for ($x = 0; $x < self::SIZE; $x++) {
            for ($y = 0; $y < self::SIZE; $y++) {
                [$left, $top] = [min(1, (int) $at($x)), min(1, (int) $at($y))];
                [$right, $down] = [$at($x) - $left, $at($y) - $top];
                $colour = 0;
                foreach ([16, 8, 0] as $channel) {
                    $of = static fn (int $x, int $y): int => ((int) imagecolorat($colours, $x, $y) >> $channel) & 255;
                    $colour |= (int) round((1 - $down) * ((1 - $right) * $of($left, $top) + $right * $of($left + 1, $top)) + $down * ((1 - $right) * $of($left, $top + 1) + $right * $of($left + 1, $top + 1))) << $channel;
                }
                imagesetpixel($smooth, $x, $y, $colour);
            }
        }

        return $smooth;
    }

    /** @return list<array{int, int}> the start and length of one side's first edge, middle and last edge */
    private static function parts(int $length): array
    {
        $edge = max(1, (int) round($length * self::EDGE));

        return [[0, $edge], [min($edge, $length - 1), max(1, $length - 2 * $edge)], [$length - $edge, $edge]];
    }
}
