<?php

declare(strict_types=1);

namespace Leporello\Schema;

final class Email extends Field
{
    protected function type(): string
    {
        return 'email';
    }

    protected function valueProblems(mixed $value): array
    {
        return is_string($value) && filter_var($value, FILTER_VALIDATE_EMAIL) !== false ? [] : ['must be an email address, got ' . self::show($value)];
    }
}
