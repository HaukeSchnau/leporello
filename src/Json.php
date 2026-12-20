<?php

declare(strict_types=1);

namespace Leporello;

/**
 * The one JSON encoding of every file Leporello writes. Objects decode to stdClass, so an
 * empty object stays `{}` and write then read is byte-identical.
 */
final class Json
{
    private const int FLAGS = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    public static function encode(mixed $value): string
    {
        return json_encode($value, self::FLAGS) . "\n";
    }

    /** @throws \JsonException */
    public static function decode(string $json): mixed
    {
        return json_decode($json, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * Decodes JSON whose strings may hold invalid UTF-8, so a checker can name each broken value
     * instead of refusing the whole file. Each bad sequence becomes U+FFFD.
     *
     * @return array{mixed, list<list<int|string>>} the value, and the key path of every string or key that held invalid UTF-8
     * @throws \JsonException when the JSON is broken in any other way
     */
    public static function decodeInvalidUtf8(string $json): array
    {
        $substituted = json_decode($json, flags: JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        $ignored = json_decode($json, flags: JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_IGNORE);

        return [$substituted, self::differences($substituted, $ignored, [])];
    }

    /**
     * Where the two decodings differ. A genuine U+FFFD decodes the same both ways; a bad sequence does not.
     *
     * @param list<int|string> $at
     * @return list<list<int|string>>
     */
    private static function differences(mixed $substituted, mixed $ignored, array $at): array
    {
        if (is_string($substituted)) {
            return $substituted === $ignored ? [] : [$at];
        }
        if (!is_array($substituted) && !$substituted instanceof \stdClass) {
            return [];
        }
        $substituted = (array) $substituted;
        $ignored = (array) $ignored;
        if (array_keys($substituted) !== array_keys($ignored)) {
            return [$at];
        }
        $differences = [];
        foreach ($substituted as $key => $value) {
            array_push($differences, ...self::differences($value, $ignored[$key], [...$at, $key]));
        }

        return $differences;
    }

    /** Values compare as decoded JSON with strict equality. */
    public static function equal(mixed $a, mixed $b): bool
    {
        return self::plain($a) === self::plain($b);
    }

    private static function plain(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $value = get_object_vars($value);
        }

        return is_array($value) ? array_map(self::plain(...), $value) : $value;
    }
}
