<?php

declare(strict_types=1);

namespace Leporello\Media;

/**
 * What an uploaded image becomes in the library: an upright master of at most 3200 px on the long
 * edge, and beside it each width a visitor's browser may pick, all without metadata. It all happens
 * in the upload request, so no visitor's request ever resizes.
 *
 * Each width is there once, as WebP, which every browser of today reads. One JPEG at FALLBACK_WIDTH
 * is for the rest. A host that can't write WebP gets every width as JPEG. A PNG has PNGs in their place.
 *
 * The decoded pixels of GD and ImageMagick are invisible to `memory_limit` on most builds, so the
 * header's pixel size is checked against a budget computed from `memory_limit` before anything
 * decodes. GD goes first. Imagick takes over where GD is missing, and for a baseline JPEG over the
 * budget, which libjpeg can decode at a fraction of its size.
 *
 * @phpstan-import-type Version from Upload
 */
final class ImagePipeline
{
    /** The widths a page may ask for. Each is capped at the master's width. */
    public const array WIDTHS = [240, 480, 960, 1600, 2400];

    /** The width that is there as JPEG beside the WebP files. A JPEG or PNG master that is no wider stands in for it. */
    private const int FALLBACK_WIDTH = 960;

    private const int MASTER = 3200;
    private const int MASTER_QUALITY = 90;
    private const int JPEG_QUALITY = 82;
    private const int WEBP_QUALITY = 80;

    /** libjpeg keeps a progressive JPEG's whole coefficient buffer, outside PHP's allocator. */
    private const float PROGRESSIVE_COST = 1.4;

    /**
     * The files an uploaded photo becomes, by name, and the version that names its master. None for a
     * file that is stored as it is: a GIF, whose pictures would become one, and everything that is no image.
     *
     * @param Version $upload what Upload::check() found
     * @param string $name the client's file name, for messages
     * @return array{Version, array<string, string>}
     */
    public static function files(string $path, array $upload, string $name): array
    {
        if (!isset($upload['width'], $upload['height']) || $upload['type'] === 'image/gif') {
            return [$upload, []];
        }
        $bytes = (string) file_get_contents($path);
        [$progressive, $orientation] = $upload['type'] === 'image/jpeg' ? self::jpegHeader($bytes) : [false, 1];
        $backend = self::backend($upload, $progressive, $orientation, $name);
        [$master, $width, $height, $derived] = $backend($bytes, $name);
        $version = ['name' => substr(hash('sha256', $master), 0, 16) . '.' . Upload::EXTENSIONS[$upload['type']], 'type' => $upload['type'], 'size' => strlen($master), 'width' => $width, 'height' => $height];
        $files = [$version['name'] => $master];
        foreach ($derived as [$w, $extension, $bytes]) {
            $files[self::derivedName($version['name'], $w, $extension)] = $bytes;
        }

        return [$version, $files];
    }

    /**
     * The widths written for a master $width wide: each of WIDTHS, never wider than the master.
     *
     * @param int<1, max> $width
     * @return list<int<1, max>>
     */
    public static function widths(int $width): array
    {
        return array_values(array_unique(array_map(static fn (int $w): int => min($w, $width), self::WIDTHS)));
    }

    /**
     * The files written beside a master, by their names, on a host that writes WebP or on one that can't.
     *
     * @param Version $master
     * @return list<string>
     */
    public static function names(array $master, bool $webp): array
    {
        $width = max(1, $master['width'] ?? 1);
        $names = [];
        foreach (self::widths($width) as $w) {
            foreach (self::extensions($w, $width, $webp, $master['type']) as $extension) {
                $names[] = self::derivedName($master['name'], $w, $extension);
            }
        }

        return $names;
    }

    /**
     * The files this host writes beside a master that is in the library already.
     *
     * @param Version $master
     * @return array<string, string> the bytes by name
     */
    public static function widthsOf(string $path, array $master): array
    {
        [$again, $files] = self::files($path, $master, $master['name']);
        // The master itself comes out as other bytes, and the library has it.
        unset($files[$again['name']]);
        $names = array_map(static fn (string $name): string => str_replace(pathinfo($again['name'], PATHINFO_FILENAME), pathinfo($master['name'], PATHINFO_FILENAME), $name), array_keys($files));

        return array_combine($names, $files);
    }

    /**
     * The extensions of the files written at $width for a master of $type, $master wide.
     *
     * @return non-empty-list<string>
     */
    private static function extensions(int $width, int $master, bool $webp, string $type): array
    {
        $fallback = self::fallbackExtension($type);
        // A JPEG or PNG master stands in for a fallback of its own width, a WebP master can't.
        $isStandIn = $master <= self::FALLBACK_WIDTH && $type !== 'image/webp';

        return match (true) {
            !$webp => [$fallback],
            $width === min(self::FALLBACK_WIDTH, $master) && !$isStandIn => ['webp', $fallback],
            default => ['webp'],
        };
    }

    /** The name of the file written at $width beside the master $master, as `<master>-<width>.<extension>`. */
    public static function derivedName(string $master, int $width, string $extension): string
    {
        return pathinfo($master, PATHINFO_FILENAME) . "-$width.$extension";
    }

    /** The extension of the files that browsers without WebP get: PNG keeps a logo's transparency, JPEG suits everything else. */
    public static function fallbackExtension(string $type): string
    {
        return $type === 'image/png' ? 'png' : 'jpg';
    }

    /** The host's pixel budget in megapixels, `(memory_limit_MB − 40) / 4.5`, or null without a memory limit. */
    public static function budget(): ?float
    {
        $bytes = self::memoryLimit();

        return $bytes === null ? null : max(0.0, ($bytes / (1 << 20) - 40) / 4.5);
    }

    /** PHP's `memory_limit` in bytes, or null without one. */
    public static function memoryLimit(): ?int
    {
        $limit = trim((string) ini_get('memory_limit'));
        if ((int) $limit < 0) {
            return null;
        }

        return (int) $limit * match (strtolower(substr($limit, -1))) {
            'g' => 1 << 30,
            'm' => 1 << 20,
            'k' => 1 << 10,
            default => 1,
        };
    }

    /**
     * The backend that may decode the image on this host, or why none may.
     *
     * @param Version $upload
     * @return \Closure(string, string): array{string, int, int, list<array{int, string, string}>}
     */
    private static function backend(array $upload, bool $progressive, int $orientation, string $name): \Closure
    {
        $width = $upload['width'] ?? 0;
        $height = $upload['height'] ?? 0;
        $budget = self::budget();
        $fits = static fn (float $pixels): bool => $budget === null || $pixels / 1e6 <= $budget;
        $cost = $width * $height * ($progressive ? self::PROGRESSIVE_COST : 1.0);
        // In stored orientation, as libjpeg sees the file: a long edge is a long edge either way.
        $master = self::scaled($width, $height, self::MASTER);
        $type = $upload['type'];

        if ($fits($cost) && self::gdReads($type)) {
            return static fn (string $bytes, string $name): array => self::gd($bytes, $name, $type, $orientation);
        }
        // A baseline JPEG decodes at the smallest eighth that still covers the master, which is all
        // Imagick then holds. A progressive one still needs its coefficients at full size.
        $hinted = $type === 'image/jpeg' && !$progressive;
        $decoded = $hinted ? self::decodedAtHint($width, $height, ...$master) : $cost;
        if ($fits($decoded) && self::imagickReads($type)) {
            return static fn (string $bytes, string $name): array => self::imagick($bytes, $name, $type, $hinted ? $master : null);
        }
        if (!$fits($cost)) {
            throw new ImageTooLarge($name, (int) $budget);
        }

        throw new Refused(Refusal::NoResize, "$name: this host has neither GD nor Imagick with " . match ($type) {
            'image/png' => 'PNG',
            'image/webp' => 'WebP',
            default => 'JPEG',
        } . ' support, so it cannot resize the image.');
    }

    private static function gdReads(string $type): bool
    {
        return extension_loaded('gd') && (imagetypes() & match ($type) {
            'image/png' => IMG_PNG,
            'image/webp' => IMG_WEBP,
            default => IMG_JPG,
        }) !== 0;
    }

    private static function imagickReads(string $type): bool
    {
        return extension_loaded('imagick') && \Imagick::queryFormats(match ($type) {
            'image/png' => 'PNG',
            'image/webp' => 'WEBP',
            default => 'JPEG',
        }) !== [];
    }

    /**
     * @return array{string, int, int, list<array{int, string, string}>} the master's bytes and size, and each width's files as width, extension and bytes
     */
    private static function gd(string $bytes, string $name, string $type, int $orientation): array
    {
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            throw new Refused(Refusal::Damaged, "$name cannot be decoded.");
        }
        if (!imageistruecolor($image)) {
            imagepalettetotruecolor($image);
        }
        $image = self::gdUpright($image, $orientation);
        [$width, $height] = self::scaled(imagesx($image), imagesy($image), self::MASTER);
        $master = self::gdResized($image, $width, $height);
        unset($image);
        $webp = (imagetypes() & IMG_WEBP) !== 0;

        $derived = [];
        $source = $master;
        foreach (array_reverse(self::widths($width)) as $w) {
            // Each width comes from the next larger one, which costs a fraction of resampling the master each time.
            $source = self::gdResized($source, $w, self::scaled($width, $height, $w, byWidth: true)[1]);
            foreach (self::extensions($w, $width, $webp, $type) as $extension) {
                $derived[] = [$w, $extension, self::gdEncoded($source, $extension, $extension === 'webp' ? self::WEBP_QUALITY : self::JPEG_QUALITY)];
            }
        }

        return [self::gdEncoded($master, Upload::EXTENSIONS[$type], self::MASTER_QUALITY), $width, $height, array_reverse($derived)];
    }

    /** The image as a viewer who honours the EXIF Orientation tag sees it. GD rotates anticlockwise. */
    private static function gdUpright(\GdImage $image, int $orientation): \GdImage
    {
        $flip = static function (\GdImage $image, int $mode): \GdImage {
            imageflip($image, $mode);

            return $image;
        };
        $rotate = static fn (\GdImage $image, int $anticlockwise): \GdImage => imagerotate($image, $anticlockwise, 0) ?: throw new \RuntimeException('GD could not rotate the image.');

        return match ($orientation) {
            2 => $flip($image, IMG_FLIP_HORIZONTAL),
            3 => $rotate($image, 180),
            4 => $flip($image, IMG_FLIP_VERTICAL),
            5 => $flip($rotate($image, 270), IMG_FLIP_HORIZONTAL),
            6 => $rotate($image, 270),
            7 => $rotate($flip($image, IMG_FLIP_HORIZONTAL), 270),
            8 => $rotate($image, 90),
            default => $image,
        };
    }

    /**
     * @param int<1, max> $width
     * @param int<1, max> $height
     */
    private static function gdResized(\GdImage $image, int $width, int $height): \GdImage
    {
        if (imagesx($image) === $width && imagesy($image) === $height) {
            return $image;
        }
        $resized = imagecreatetruecolor($width, $height) ?: throw new \RuntimeException('GD could not create an image.');
        imagealphablending($resized, false);
        imagesavealpha($resized, true);
        imagecopyresampled($resized, $image, 0, 0, 0, 0, $width, $height, imagesx($image), imagesy($image));

        return $resized;
    }

    private static function gdEncoded(\GdImage $image, string $extension, int $quality): string
    {
        imagesavealpha($image, true);
        ob_start();
        $written = match ($extension) {
            'png' => imagepng($image),
            'webp' => imagewebp($image, null, $quality),
            default => imagejpeg($image, null, $quality),
        };
        $bytes = (string) ob_get_clean();

        return $written && $bytes !== '' ? $bytes : throw new \RuntimeException("GD could not write a $extension file.");
    }

    /**
     * @param array{int, int}|null $hint the master's size, which libjpeg may decode down to
     * @return array{string, int, int, list<array{int, string, string}>}
     */
    private static function imagick(string $bytes, string $name, string $type, ?array $hint): array
    {
        $image = new \Imagick();
        if ($hint !== null) {
            $image->setOption('jpeg:size', implode('x', $hint));
        }
        try {
            $image->readImageBlob($bytes);
        } catch (\ImagickException) {
            throw new Refused(Refusal::Damaged, "$name cannot be decoded.");
        }
        $image->autoOrient();
        $image->stripImage();
        [$width, $height] = self::scaled($image->getImageWidth(), $image->getImageHeight(), self::MASTER);
        if ($image->getImageWidth() !== $width) {
            $image->resizeImage($width, $height, \Imagick::FILTER_TRIANGLE, 1);
        }
        $webp = \Imagick::queryFormats('WEBP') !== [];

        $derived = [];
        foreach (self::widths($width) as $w) {
            $resized = clone $image;
            $resized->resizeImage($w, self::scaled($width, $height, $w, byWidth: true)[1], \Imagick::FILTER_TRIANGLE, 1);
            foreach (self::extensions($w, $width, $webp, $type) as $extension) {
                $derived[] = [$w, $extension, self::imagickEncoded($resized, $extension, $extension === 'webp' ? self::WEBP_QUALITY : self::JPEG_QUALITY)];
            }
            $resized->clear();
        }
        $master = self::imagickEncoded($image, Upload::EXTENSIONS[$type], self::MASTER_QUALITY);
        $image->clear();

        return [$master, $width, $height, $derived];
    }

    private static function imagickEncoded(\Imagick $image, string $extension, int $quality): string
    {
        $image->setImageFormat(['jpg' => 'jpeg', 'png' => 'png', 'webp' => 'webp'][$extension]);
        $image->setImageCompressionQuality($quality);
        if ($extension === 'jpg') {
            $image->setSamplingFactors(['2x2', '1x1', '1x1']);
        }

        return $image->getImageBlob();
    }

    /**
     * $width × $height shrunk to fit $edge on the long edge, or on the width alone, never enlarged.
     *
     * @return array{int<1, max>, int<1, max>}
     */
    private static function scaled(int $width, int $height, int $edge, bool $byWidth = false): array
    {
        $scale = min(1.0, $edge / ($byWidth ? $width : max($width, $height)));

        return [max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale))];
    }

    /** The pixels libjpeg decodes at the smallest eighth of the size that still covers the target on both sides. */
    private static function decodedAtHint(int $width, int $height, int $targetWidth, int $targetHeight): float
    {
        for ($eighths = 1; $eighths < 8; ++$eighths) {
            if ($width * $eighths / 8 >= $targetWidth && $height * $eighths / 8 >= $targetHeight) {
                break;
            }
        }

        return ceil($width * $eighths / 8) * ceil($height * $eighths / 8);
    }

    /**
     * Whether a JPEG is progressive, and its EXIF Orientation (1 when it has none), read from the
     * segments before its first scan.
     *
     * @return array{bool, int}
     */
    private static function jpegHeader(string $bytes): array
    {
        $progressive = false;
        $orientation = 1;
        for ($at = 2; $at + 4 <= strlen($bytes) && $bytes[$at] === "\xFF";) {
            $marker = ord($bytes[$at + 1]);
            $length = self::number('n', substr($bytes, $at + 2, 2));
            if ($marker === 0xDA) {
                break;
            }
            // SOF2, SOF6, SOF10 and SOF14 start a progressive frame.
            $progressive = $progressive || in_array($marker, [0xC2, 0xC6, 0xCA, 0xCE], true);
            if ($marker === 0xE1 && substr($bytes, $at + 4, 6) === "Exif\0\0") {
                $orientation = self::orientation(substr($bytes, $at + 10, $length - 8));
            }
            $at += 2 + $length;
        }

        return [$progressive, $orientation];
    }

    /** The Orientation tag (0x0112) of a TIFF header's first IFD, or 1 when it has none or is malformed. */
    private static function orientation(string $tiff): int
    {
        $order = match (substr($tiff, 0, 2)) {
            'II' => ['v', 'V'],
            'MM' => ['n', 'N'],
            default => null,
        };
        if ($order === null || strlen($tiff) < 8) {
            return 1;
        }
        [$short, $long] = $order;
        $ifd = self::number($long, substr($tiff, 4, 4));
        $count = $ifd + 2 <= strlen($tiff) ? self::number($short, substr($tiff, $ifd, 2)) : 0;
        for ($i = 0; $i < $count && $ifd + 14 + 12 * $i <= strlen($tiff); ++$i) {
            $entry = $ifd + 2 + 12 * $i;
            if (self::number($short, substr($tiff, $entry, 2)) === 0x0112) {
                $value = self::number($short, substr($tiff, $entry + 8, 2));

                return $value >= 1 && $value <= 8 ? $value : 1;
            }
        }

        return 1;
    }

    /** An unsigned number from bytes, in pack()'s $format; 0 when the bytes are too short. */
    private static function number(string $format, string $bytes): int
    {
        $value = @unpack($format, $bytes);

        return is_array($value) && is_int($value[1] ?? null) ? $value[1] : 0;
    }
}
