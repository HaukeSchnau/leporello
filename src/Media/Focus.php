<?php

declare(strict_types=1);

namespace Leporello\Media;

use Leporello\Schema\Field;

/**
 * The point of a photo that stays visible wherever the Site cuts it: `{"x": 30, "y": 20}` in percent of its width
 * and height, from the top left. It is the same for every width of the photo, and CSS takes it as `object-position`.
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

    /** The point as CSS says a position, or null for a photo that has none or holds something else. */
    public static function position(mixed $value): ?string
    {
        $point = self::point($value);

        return $point === null ? null : "$point[0]% $point[1]%";
    }

    /**
     * Whether a point on $from is at the same place on $to, because both have the same proportions.
     *
     * @param array{width?: int, height?: int} $from
     * @param array{width?: int, height?: int} $to
     */
    public static function survives(array $from, array $to): bool
    {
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
        return self::point($value) !== null ? [] : ['must be {"x": …, "y": …}, each a whole number from 0 to 100, got ' . self::show($value)];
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
