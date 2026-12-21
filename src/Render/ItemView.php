<?php

declare(strict_types=1);

namespace Leporello\Render;

/** One item of a list Field. Its path is the list's path, then its ID. */
abstract readonly class ItemView extends View
{
    /** @param array<string, array<mixed>> $fields */
    final public function __construct(Values $values, string $path, \stdClass $stored, array $fields, private string $itemId)
    {
        parent::__construct($values, $path, $stored, $fields);
    }

    public function __get(string $name): mixed
    {
        return $name === 'id' ? $this->itemId : parent::__get($name);
    }
}
