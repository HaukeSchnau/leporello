<?php

declare(strict_types=1);

namespace Leporello\Media;

use Leporello\ContentError;

/** A file the library doesn't take. Its message, in English, says exactly why; $refusal words it for the panel. */
final class Refused extends ContentError
{
    public function __construct(public readonly Refusal $refusal, string $message)
    {
        parent::__construct($message);
    }
}
