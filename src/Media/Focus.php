<?php

declare(strict_types=1);

namespace Leporello\Media;

use Leporello\Schema\Field;

/**
 * What of a photo stays visible wherever the Site cuts it: a point, `{"x": 30, "y": 20}` in percent of its width
 * and height from the top left, which CSS takes as `object-position`, or all of it, `{"whole": true}`. Then nothing is
 * cut, and the shape is filled up around the photo (Surround). It is the same for every width of the photo.
 */
final class Focus extends Field
{
    public const string NAME = 'focus';

    /** How far two versions' shapes may lie apart and still be the same: what rounding to whole pixels does. */
    private const float SAME_SHAPE = 0.01;

    public static function field(): self
    {
        return self::make(self::NAME, 'Bleibt sichtbar');
    }

    /** Whether the photo shows whole in every shape. */
    public static function isWhole(mixed $value): bool
    {
        return $value instanceof \stdClass && get_object_vars($value) === ['whole' => true];
    }

    /** The point as CSS says a position, or null for a photo that has none or holds something else. */
    public static function position(mixed $value): ?string
    {
        $point = self::point($value);

        return $point === null ? null : "$point[0]% $point[1]%";
    }

    /**
     * Whether $value still holds once $to takes the place of $from: a point does when both have the same proportions,
     * since it would point somewhere else on another shape, and a whole photo stays whole.
     *
     * @param array{width?: int, height?: int} $from
     * @param array{width?: int, height?: int} $to
     */
    public static function survives(mixed $value, array $from, array $to): bool
    {
        if (self::isWhole($value)) {
            return true;
        }
        $width = ($from['width'] ?? 1) * ($to['height'] ?? 1);
        $height = ($from['height'] ?? 1) * ($to['width'] ?? 1);

        return abs($width / max(1, $height) - 1) <= self::SAME_SHAPE;
    }

    protected function type(): string
    {
        return 'focus';
    }

    protected function valueProblems(mixed $value): array
    {
        return self::isWhole($value) || self::point($value) !== null ? [] : ['must be {"x": …, "y": …}, each a whole number from 0 to 100, or {"whole": true}, got ' . self::show($value)];
    }

    /** @return array{int, int}|null */
    private static function point(mixed $value): ?array
    {
        if (!$value instanceof \stdClass || array_keys(get_object_vars($value)) !== ['x', 'y'] || !is_int($value->x) || !is_int($value->y)) {
            return null;
        }

        return min($value->x, $value->y) >= 0 && max($value->x, $value->y) <= 100 ? [$value->x, $value->y] : null;
    }
}
