<?php

declare(strict_types=1);

namespace Leporello\Render;

/** A Section that failed to render, named by its Field path, so `check` and the error log can say which. */
final class SectionError extends \RuntimeException
{
    public function __construct(public readonly string $field, \Throwable $previous)
    {
        parent::__construct("The Section at $field failed: {$previous->getMessage()}", 0, $previous);
    }
}
