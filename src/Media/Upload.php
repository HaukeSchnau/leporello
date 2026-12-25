<?php

declare(strict_types=1);

namespace Leporello\Media;

use Leporello\ContentError;

/**
 * What an uploaded file must be before the library stores it. The client's file name only picks
 * which type the file claims to be: the bytes must then be that type from the first byte to the
 * last, with no PHP inside. The stored name comes from the bytes, never from the client.
 *
 * @phpstan-type Version array{name: string, type: string, size: int, width?: int, height?: int}
 */
final class Upload
{
    /** Each allowed extension and the type it claims. SVG can carry script, so v1 refuses it. */
    private const array TYPES = [
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'webp' => 'image/webp',
        'pdf' => 'application/pdf',
    ];

    /** The extension a stored file gets for its type. */
    public const array EXTENSIONS = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'application/pdf' => 'pdf'];

    /** What people call each type. */
    public const array NAMES = ['image/jpeg' => 'JPEG', 'image/png' => 'PNG', 'image/webp' => 'WebP', 'application/pdf' => 'PDF'];

    /** A stored file's name: the start of its bytes' SHA-256, so a version never changes under its name. */
    public const string STORED_NAME = '/\A[0-9a-f]{16}\.(?:jpg|png|webp|pdf)\z/';

    /** Whether the stored name $name stands for bytes with the SHA-256 $sha256. */
    public static function names(string $name, string $sha256): bool
    {
        return pathinfo($name, PATHINFO_FILENAME) === substr($sha256, 0, 16);
    }

    /** Whether $file is named as a version, but its bytes are not that version. Widths and texts carry no hash of their own. */
    public static function isDamaged(string $file): bool
    {
        return preg_match(self::STORED_NAME, basename($file)) === 1 && !self::names(basename($file), (string) hash_file('sha256', $file));
    }

    /**
     * The version the bytes become, or a ContentError that names the file and what is wrong with it.
     *
     * @param string $name the client's file name
     * @return Version
     */
    public static function check(string $bytes, string $name): array
    {
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $type = self::TYPES[$extension] ?? throw new ContentError(
            $extension === 'svg'
                ? "$name: SVG files are not allowed, since they can carry script. Upload a PNG instead."
                : "$name: only JPEG, PNG, WebP and PDF files are allowed.",
        );
        $kind = self::NAMES[$type];
        if (!self::starts($bytes, $type)) {
            throw new ContentError("$name is not a $kind file.");
        }
        if (!self::ends($bytes, $type)) {
            throw new ContentError("$name has data after its end, where a $kind file has none.");
        }
        // A stored file is never run, so this only catches a file made to be both an image and PHP.
        if (preg_match('/<\?php|__halt_compiler/i', $bytes) === 1) {
            throw new ContentError("$name holds PHP code.");
        }
        $version = ['name' => substr(hash('sha256', $bytes), 0, 16) . '.' . self::EXTENSIONS[$type], 'type' => $type, 'size' => strlen($bytes)];
        if ($type === 'application/pdf') {
            return $version;
        }
        $size = @getimagesizefromstring($bytes);
        if ($size === false || $size['mime'] !== $type || $size[0] < 1 || $size[1] < 1) {
            throw new ContentError("$name is not a $kind file that can be read.");
        }

        return $version + ['width' => $size[0], 'height' => $size[1]];
    }

    private static function starts(string $bytes, string $type): bool
    {
        return match ($type) {
            'image/jpeg' => str_starts_with($bytes, "\xFF\xD8\xFF"),
            'image/png' => str_starts_with($bytes, "\x89PNG\r\n\x1A\n"),
            'image/webp' => str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP',
            default => str_starts_with($bytes, '%PDF-'),
        };
    }

    /** Whether the file ends where its own format says it does, so nothing is appended to it. */
    private static function ends(string $bytes, string $type): bool
    {
        return match ($type) {
            'image/jpeg' => str_ends_with($bytes, "\xFF\xD9"),
            'image/png' => str_ends_with($bytes, "\0\0\0\0IEND\xAE\x42\x60\x82"),
            // The RIFF header's little-endian size counts every byte after it.
            'image/webp' => strlen($bytes) >= 8 && (ord($bytes[4]) | ord($bytes[5]) << 8 | ord($bytes[6]) << 16 | ord($bytes[7]) << 24) + 8 === strlen($bytes),
            // Some writers pad a PDF after its last end marker with whitespace or NUL bytes.
            default => preg_match('/%%EOF[\r\n\t \0]*\z/', $bytes) === 1,
        };
    }
}
