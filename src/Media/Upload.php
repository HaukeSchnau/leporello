<?php

declare(strict_types=1);

namespace Leporello\Media;

/**
 * What an uploaded file must be before the library stores it. Its bytes say which type it is, never
 * the client's file name: they must be that type from the first byte to the last, with no PHP inside.
 * The stored name comes from the bytes too. A film is never in memory whole, so a check reads the file
 * where it lies.
 *
 * @phpstan-type Version array{name: string, type: string, size: int, width?: int, height?: int}
 * @phpstan-type Kind 'image'|'pdf'|'audio'|'video'
 */
final class Upload
{
    /** The extension a stored file gets for its type. SVG can carry script, so v1 refuses it. */
    public const array EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
        'application/pdf' => 'pdf',
        'audio/mpeg' => 'mp3',
        'audio/mp4' => 'm4a',
        'audio/wav' => 'wav',
        'video/mp4' => 'mp4',
    ];

    /** Every extension of a stored file, for a regular expression. */
    public const string EXTENSION = 'jpg|png|webp|gif|pdf|mp3|m4a|wav|mp4';

    /** What people call each type. */
    public const array NAMES = [
        'image/jpeg' => 'JPEG',
        'image/png' => 'PNG',
        'image/webp' => 'WebP',
        'image/gif' => 'GIF',
        'application/pdf' => 'PDF',
        'audio/mpeg' => 'MP3',
        'audio/mp4' => 'M4A',
        'audio/wav' => 'WAV',
        'video/mp4' => 'MP4',
    ];

    /** Every kind of file, as a message names one. */
    public const array KINDS = ['image' => 'an image', 'pdf' => 'a PDF', 'audio' => 'a sound file', 'video' => 'a film'];

    /** The most bytes of each kind the panel's upload takes. An image or a PDF is read whole, sound and film never are. */
    public const array MAX_BYTES = ['image' => 16 << 20, 'pdf' => 16 << 20, 'audio' => 128 << 20, 'video' => 128 << 20];

    /** A stored file's name: the start of its bytes' SHA-256, so a version never changes under its name. */
    public const string STORED_NAME = '/\A[0-9a-f]{16}\.(?:' . self::EXTENSION . ')\z/';

    /** How much of a file's end is read to see that it is one. */
    private const int TAIL = 1 << 16;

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

    /** @return Kind what a file of the type is to a person, and to the Fields that take it */
    public static function kind(string $type): string
    {
        return match (explode('/', $type)[0]) {
            'image' => 'image',
            'audio' => 'audio',
            'video' => 'video',
            default => 'pdf',
        };
    }

    /** The most bytes the panel's upload takes of the file at $path, by what its first bytes say it is. */
    public static function maxBytes(string $path): int
    {
        $head = self::head($path);

        return self::MAX_BYTES[Mp4::starts($head) || Mp3::starts($head) || Wav::starts($head) ? 'video' : 'image'];
    }

    /**
     * Checks the file, and takes out in place what says where a film, a recording or a GIF was made, and what
     * is no part of an MP3.
     *
     * @param string $path the upload as a temp file of the Site's own, never the person's file
     * @param string $name the client's file name, for messages
     * @return Version
     */
    public static function check(string $path, string $name): array
    {
        $head = self::head($path);
        $type = match (true) {
            str_starts_with($head, "\xFF\xD8\xFF") => 'image/jpeg',
            str_starts_with($head, "\x89PNG\r\n\x1A\n") => 'image/png',
            str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP' => 'image/webp',
            Gif::starts($head) => 'image/gif',
            str_starts_with($head, '%PDF-') => 'application/pdf',
            Mp4::starts($head) => Mp4::clean($path, $name),
            Mp3::starts($head) => 'audio/mpeg',
            Wav::starts($head) => 'audio/wav',
            default => throw strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'svg'
                ? new Refused(Refusal::Svg, "$name: SVG files are not allowed, since they can carry script. Upload a PNG instead.")
                : new Refused(Refusal::Unknown, "$name is none of the files the library takes: JPEG, PNG, WebP, GIF, PDF, MP3, M4A, WAV and MP4."),
        };
        if ($type === 'audio/wav') {
            Wav::clean($path, $name);
        }
        if ($type === 'image/gif') {
            $gif = Gif::cleaned((string) file_get_contents($path));
            if ($gif !== null && file_put_contents($path, $gif) !== strlen($gif)) {
                throw new \RuntimeException("Could not write $path.");
            }
            $isWhole = $gif !== null;
        } else {
            $isWhole = self::isWhole($path, $head, $type);
        }
        $kind = self::NAMES[$type];
        if (!$isWhole) {
            throw new Refused(Refusal::Damaged, "$name does not end where the $kind ends: it is cut short, or has data after its end.");
        }
        // A stored file is never run, so this only catches a file made to be both its type and PHP.
        if (self::holdsPhp($path)) {
            throw new Refused(Refusal::HoldsPhp, "$name holds PHP code.");
        }
        clearstatcache(true, $path);
        $version = ['name' => substr((string) hash_file('sha256', $path), 0, 16) . '.' . self::EXTENSIONS[$type], 'type' => $type, 'size' => (int) filesize($path)];
        if (self::kind($type) !== 'image') {
            return $version;
        }
        $size = @getimagesize($path);
        if ($size === false || $size['mime'] !== $type || $size[0] < 1 || $size[1] < 1) {
            throw new Refused(Refusal::Damaged, "$name is not a $kind file that can be read.");
        }

        return $version + ['width' => $size[0], 'height' => $size[1]];
    }

    /** Whether the file ends where its own format says it does, so nothing is missing or appended. */
    private static function isWhole(string $path, string $head, string $type): bool
    {
        $size = (int) filesize($path);
        $tail = (string) file_get_contents($path, offset: max(0, $size - self::TAIL));

        return match ($type) {
            'image/jpeg' => str_ends_with($tail, "\xFF\xD9"),
            'image/png' => str_ends_with($tail, "\0\0\0\0IEND\xAE\x42\x60\x82"),
            // The RIFF header's little-endian size counts every byte after it.
            'image/webp' => (ord($head[4]) | ord($head[5]) << 8 | ord($head[6]) << 16 | ord($head[7]) << 24) + 8 === $size,
            // Some writers pad a PDF after its last end marker with whitespace or NUL bytes.
            'application/pdf' => preg_match('/%%EOF[\r\n\t \0]*\z/', $tail) === 1,
            'audio/mpeg' => Mp3::clean($path),
            // Mp4::clean() and Wav::clean() went through it from end to end.
            default => true,
        };
    }

    /**
     * Whether the file holds an opening PHP tag or a PHAR's stub. A tag needs the space after it to open
     * anything, and without it five bytes would turn up by chance in one large film of a thousand. The short `<?=` is
     * three bytes, which every second large film holds, so it passes: nothing runs PHP from `media/`.
     */
    private static function holdsPhp(string $path): bool
    {
        $file = fopen($path, 'r');
        if ($file === false) {
            throw new \RuntimeException("Could not open $path.");
        }
        $before = '';
        do {
            $bytes = (string) fread($file, 1 << 20);
            $found = preg_match('/<\?php\s|__halt_compiler/i', $before . $bytes) === 1;
            $before = substr($before . $bytes, -16);
        } while (!$found && $bytes !== '');
        fclose($file);

        return $found;
    }

    private static function head(string $path): string
    {
        return (string) file_get_contents($path, length: 16);
    }
}
