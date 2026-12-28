<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\Content\Ids;
use Leporello\Json;
use Leporello\Schema\Link;

/** The Pages and media files that values of the past mention, some of which may be gone by now. */
final class Mentions
{
    /** @return list<string> the ID of every Page and media file that $value links or shows, once each */
    public static function in(mixed $value): array
    {
        $ids = [];
        $look = static function (mixed $value) use (&$look, &$ids): void {
            if (is_string($value)) {
                $id = Link::reference($value)[0] ?? null;
                if ($id !== null) {
                    $ids[$id] = true;
                }
            } elseif (is_array($value) || $value instanceof \stdClass) {
                array_map($look, array_values((array) $value));
            }
        };
        $look($value);

        return array_keys($ids);
    }

    /**
     * $value without the media files that $isGone names, which no Publish takes: a Field that showed one is empty,
     * and a text that linked one stays without the link. A link to a Page that is gone stays, as it does online.
     *
     * @param \Closure(string): bool $isGone
     */
    public static function withoutFiles(mixed $value, \Closure $isGone): mixed
    {
        $mentions = static function (mixed $value) use ($isGone): bool {
            $id = is_string($value) ? Link::reference($value)[0] ?? null : null;

            return $id !== null && Ids::isMedia($id) && $isGone($id);
        };
        $clean = static function (mixed $value) use (&$clean, $mentions): mixed {
            if ($mentions($value)) {
                return null;
            }
            if (is_array($value)) {
                return array_map($clean, $value);
            }
            if (!$value instanceof \stdClass) {
                return $value;
            }
            foreach (get_object_vars($value) as $key => $inner) {
                if ($key === 'marks' && is_array($inner)) {
                    $kept = array_values(array_filter($inner, static fn (mixed $mark): bool => !($mark instanceof \stdClass && ($mark->attrs ?? null) instanceof \stdClass && $mentions($mark->attrs->href ?? null))));
                    if ($kept === []) {
                        unset($value->marks);
                    } else {
                        $value->marks = $kept;
                    }
                } else {
                    $value->{$key} = $clean($inner);
                }
            }

            return $value;
        };

        // On a copy: a Page hands out the objects it holds.
        return $clean(is_array($value) || $value instanceof \stdClass ? Json::decode(Json::encode($value)) : $value);
    }
}
