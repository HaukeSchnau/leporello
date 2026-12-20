<?php

declare(strict_types=1);

namespace Leporello\Render;

/** `$embed` in an Embed template. Its path is its rich text Field's path, then its ID. */
abstract readonly class EmbedView extends View
{
    /** @param array<string, array<mixed>> $fields */
    final public function __construct(Values $values, string $path, \stdClass $stored, array $fields)
    {
        parent::__construct($values, $path, $stored, $fields);
    }
}
