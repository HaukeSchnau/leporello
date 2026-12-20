<?php

declare(strict_types=1);

namespace Leporello\Schema;

final class Toggle extends Field
{
    protected function type(): string
    {
        return 'toggle';
    }

    protected function valueProblems(mixed $value): array
    {
        return is_bool($value) ? [] : ['must be true or false, got ' . self::show($value)];
    }
}
