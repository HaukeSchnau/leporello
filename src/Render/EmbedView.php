<?php

declare(strict_types=1);

namespace Leporello\Render;

/** `$embed` in an Embed template. Its path is its rich text Field's path, then its ID. */
abstract readonly class EmbedView extends View
{
    /** @param array<string, array<mixed>> $fields */
    final public function __construct(Values $values, string $path, \stdClass $stored, array $fields, private string $type, private string $embedId)
    {
        parent::__construct($values, $path, $stored, $fields);
    }

    public function __get(string $name): mixed
    {
        return $name === 'form' && !$this->declares('form') ? $this->values->form('embeds', $this->type, $this->embedId) : parent::__get($name);
    }
}
