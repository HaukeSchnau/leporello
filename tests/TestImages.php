<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Assert;

/**
 * Images made for a test with GD, and what a visitor's browser would read from the files the
 * library writes: pixel size, colour, JPEG markers, WebP chunks and EXIF.
 */
trait TestImages
{
    /** The corner colours of quadrants(): top left, top right, bottom left, bottom right. */
    private const array CORNERS = [[220, 30, 30], [30, 200, 30], [30, 30, 220], [240, 230, 40]];

    /**
     * A JPEG of soft gradients, so it compresses like a photo rather than like noise.
     *
     * @param int<1, max> $width
     * @param int<1, max> $height
     * @param bool $progressive saved as a progressive JPEG
     * @param int|null $orientation an EXIF Orientation tag, with Make and GPS beside it
     */
    private static function photo(int $width, int $height, bool $progressive = false, ?int $orientation = null): string
    {
        $image = imagecreatetruecolor($width, $height);
        Assert::assertNotFalse($image);
        for ($y = 0; $y < $height; $y += 8) {
            $shade = max(0, min(255, intdiv(255 * $y, $height)));
            $color = (int) imagecolorallocate($image, $shade, 120, 255 - $shade);
            imagefilledrectangle($image, 0, $y, $width - 1, $y + 7, $color);
        }

        return self::jpeg($image, $progressive, $orientation);
    }

    /**
     * Four coloured quadrants, stored so that a viewer who applies $orientation sees them in the
     * order CORNERS gives at $width × $height.
     *
     * @param int<1, max> $width
     * @param int<1, max> $height
     */
    private static function quadrants(int $width, int $height, int $orientation): string
    {
        $image = imagecreatetruecolor($width, $height);
        Assert::assertNotFalse($image);
        foreach (self::CORNERS as $i => [$r, $g, $b]) {
            $x = $i % 2 * intdiv($width, 2);
            $y = intdiv($i, 2) * intdiv($height, 2);
            imagefilledrectangle($image, $x, $y, $x + intdiv($width, 2) - 1, $y + intdiv($height, 2) - 1, (int) imagecolorallocate($image, $r, $g, $b));
        }
        // The inverse of what a viewer does for each tag. GD rotates anticlockwise, so 270 is a
        // quarter turn clockwise. 5 (transpose) and 7 (transverse) are their own inverses.
        $stored = match ($orientation) {
            1 => $image,
            2 => self::flipped($image, IMG_FLIP_HORIZONTAL),
            3 => self::rotated($image, 180),
            4 => self::flipped($image, IMG_FLIP_VERTICAL),
            5 => self::flipped(self::rotated($image, 270), IMG_FLIP_HORIZONTAL),
            6 => self::rotated($image, 90),
            7 => self::rotated(self::flipped($image, IMG_FLIP_HORIZONTAL), 270),
            8 => self::rotated($image, 270),
            default => throw new \LogicException("No orientation $orientation."),
        };

        return self::jpeg($stored, false, $orientation, 95);
    }

    /**
     * A PNG with an alpha channel, as a logo is.
     *
     * @param int<1, max> $width
     * @param int<1, max> $height
     */
    private static function logo(int $width, int $height): string
    {
        $image = imagecreatetruecolor($width, $height);
        Assert::assertNotFalse($image);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, (int) imagecolorallocatealpha($image, 0, 0, 0, 127));
        imagefilledellipse($image, intdiv($width, 2), intdiv($height, 2), $width, $height, (int) imagecolorallocate($image, 180, 96, 41));
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    /** A baseline JPEG that claims $width × $height in its header and holds no pixels: no decoder can read it. */
    private static function claimedJpeg(int $width, int $height, bool $progressive = false): string
    {
        $frame = pack('Cnn', 8, $height, $width) . "\x03\x01\x22\x00\x02\x11\x01\x03\x11\x01";

        return "\xFF\xD8" . ($progressive ? "\xFF\xC2" : "\xFF\xC0") . pack('n', strlen($frame) + 2) . $frame . "\xFF\xD9";
    }

    private static function flipped(\GdImage $image, int $mode): \GdImage
    {
        imageflip($image, $mode);

        return $image;
    }

    private static function rotated(\GdImage $image, int $anticlockwise): \GdImage
    {
        $rotated = imagerotate($image, $anticlockwise, 0);
        Assert::assertNotFalse($rotated);

        return $rotated;
    }

    private static function jpeg(\GdImage $image, bool $progressive, ?int $orientation, int $quality = 90): string
    {
        imageinterlace($image, $progressive);
        ob_start();
        imagejpeg($image, null, $quality);
        $jpeg = (string) ob_get_clean();

        return $orientation === null ? $jpeg : "\xFF\xD8" . self::exif($orientation) . substr($jpeg, 2);
    }

    /** An APP1 segment with Make, Orientation and a GPS latitude, as a phone writes it. */
    private static function exif(int $orientation): string
    {
        $entry = static fn (int $tag, int $type, int $count, string $value): string => pack('vvV', $tag, $type, $count) . str_pad($value, 4, "\0");
        // IFD0 at 8 (3 entries, ends at 50), Make at 50, the GPS IFD at 60 (2 entries, ends at 90), the latitude at 90.
        $tiff = "II\x2A\x00" . pack('V', 8)
            . pack('v', 3)
            . $entry(0x010F, 2, 10, pack('V', 50))
            . $entry(0x0112, 3, 1, pack('v', $orientation))
            . $entry(0x8825, 4, 1, pack('V', 60))
            . pack('V', 0)
            . "TestPhone\0"
            . pack('v', 2)
            . $entry(0x0001, 2, 2, "N\0")
            . $entry(0x0002, 5, 3, pack('V', 90))
            . pack('V', 0)
            . pack('VVVVVV', 53, 1, 4, 1, 4548, 100);
        $data = "Exif\0\0$tiff";

        return "\xFF\xE1" . pack('n', strlen($data) + 2) . $data;
    }

    /**
     * The markers of a JPEG up to its first scan, such as `E1` for an APP1 (EXIF or XMP) segment.
     *
     * @return list<string>
     */
    private static function jpegMarkers(string $jpeg): array
    {
        Assert::assertStringStartsWith("\xFF\xD8", $jpeg);
        $markers = [];
        for ($at = 2; $at + 4 <= strlen($jpeg) && $jpeg[$at] === "\xFF";) {
            $marker = strtoupper(bin2hex($jpeg[$at + 1]));
            $markers[] = $marker;
            if ($marker === 'DA') {
                break;
            }
            $at += 2 + self::number('n', substr($jpeg, $at + 2, 2));
        }

        return $markers;
    }

    /**
     * The first entries of a JPEG's first quantization table, which libjpeg scales from the quality.
     *
     * @return list<int>
     */
    private static function quantization(string $jpeg, int $count): array
    {
        $at = strpos($jpeg, "\xFF\xDB");
        Assert::assertIsInt($at);

        return array_map('ord', str_split(substr($jpeg, $at + 5, $count)));
    }

    /**
     * The chunk types of a WebP file, such as `VP8 `, `EXIF` and `XMP `.
     *
     * @return list<string>
     */
    private static function webpChunks(string $webp): array
    {
        Assert::assertSame('WEBP', substr($webp, 8, 4));
        $chunks = [];
        for ($at = 12; $at + 8 <= strlen($webp);) {
            $chunks[] = substr($webp, $at, 4);
            $size = self::number('V', substr($webp, $at + 4, 4));
            $at += 8 + $size + $size % 2;
        }

        return $chunks;
    }

    private static function number(string $format, string $bytes): int
    {
        $value = unpack($format, $bytes);
        Assert::assertIsArray($value);
        Assert::assertIsInt($value[1]);

        return $value[1];
    }

    /** @return array{int, int} */
    private static function pixelSize(string $bytes): array
    {
        $size = getimagesizefromstring($bytes);
        Assert::assertIsArray($size);

        return [$size[0], $size[1]];
    }

    /**
     * The colour at the middle of each quadrant, in CORNERS order.
     *
     * @return list<array{int, int, int}>
     */
    private static function quadrantColors(string $bytes): array
    {
        $image = imagecreatefromstring($bytes);
        Assert::assertNotFalse($image);
        $colors = [];
        foreach ([[1, 1], [3, 1], [1, 3], [3, 3]] as [$x, $y]) {
            $rgb = imagecolorat($image, intdiv(imagesx($image) * $x, 4), intdiv(imagesy($image) * $y, 4));
            $colors[] = [$rgb >> 16 & 0xFF, $rgb >> 8 & 0xFF, $rgb & 0xFF];
        }

        return $colors;
    }

    /** @param list<array{int, int, int}> $actual */
    private static function assertCorners(array $actual, string $message): void
    {
        foreach (self::CORNERS as $i => $expected) {
            foreach ($expected as $channel => $value) {
                Assert::assertEqualsWithDelta($value, $actual[$i][$channel], 40, "$message: quadrant $i is " . implode(',', $actual[$i]));
            }
        }
    }
}
