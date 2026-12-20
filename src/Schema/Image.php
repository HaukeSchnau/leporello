<?php

declare(strict_types=1);

namespace Leporello\Schema;

use Leporello\Content\Ids;

/** A file from the media library, referenced by its media ID and never by a path. */
final class Image extends Field
{
    protected function type(): string
    {
        return 'image';
    }

    protected function valueProblems(mixed $value): array
    {
        return is_string($value) && Ids::isMedia($value) ? [] : ['must be a media ID (md_ and a ULID), got ' . self::show($value)];
    }
}
