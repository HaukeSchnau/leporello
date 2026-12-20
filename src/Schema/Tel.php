<?php

declare(strict_types=1);

namespace Leporello\Schema;

/** A phone number as people write it: digits, spaces, `+`, `/`, `-` and brackets. */
final class Tel extends Field
{
    protected function type(): string
    {
        return 'tel';
    }

    protected function valueProblems(mixed $value): array
    {
        return is_string($value) && preg_match('~\A\+?[0-9 ()/-]{3,30}\z~', $value) === 1 ? [] : ['must be a phone number, got ' . self::show($value)];
    }
}
