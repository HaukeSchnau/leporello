<?php

declare(strict_types=1);

namespace Leporello\Media;

/**
 * What stands around a photo that shows whole in a shape other than its own: the colours of its edges going on, so
 * that a gym's wall reaches up to the card's edge and its floor down to it. It is an image of three by three pixels
 * that the browser stretches over the shape. Each outer one is the mean of the photo's edge there.
 *
 * It is made from the narrowest file of the photo whenever a page renders, so a photo from any release has it.
 */
final class Surround
{
    /** How much of the photo counts as its edge. More brings the people at it into the colour. panel/src/PhotoPoint.tsx has the same. */
    private const float EDGE = 0.04;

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
        imagepng($tiny);

        return 'data:image/png;base64,' . base64_encode((string) ob_get_clean());
    }

    /** @return list<array{int, int}> the start and length of one side's first edge, middle and last edge */
    private static function parts(int $length): array
    {
        $edge = max(1, (int) round($length * self::EDGE));

        return [[0, $edge], [min($edge, $length - 1), max(1, $length - 2 * $edge)], [$length - $edge, $edge]];
    }
}
