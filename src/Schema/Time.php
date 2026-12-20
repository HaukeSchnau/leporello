<?php

declare(strict_types=1);

namespace Leporello\Schema;

/** A time of day as `HH:MM`. */
final class Time extends Field
{
    protected function type(): string
    {
        return 'time';
    }

    protected function valueProblems(mixed $value): array
    {
        return is_string($value) && preg_match('/\A([01]\d|2[0-3]):[0-5]\d\z/', $value) === 1 ? [] : ['must be a time as HH:MM, got ' . self::show($value)];
    }
}
