<?php

declare(strict_types=1);

namespace Leporello\Render;

/**
 * `$embed` in an Embed template: each Field its Embed declares, as a value that escapes itself. An
 * Embed is an instance of its typed class, which extends this one (see TemplateClasses).
 */
abstract readonly class EmbedView
{
    /**
     * @param string $path the Embed's path: its rich text Field's path, then its ID
     * @param array<string, string> $fieldTypes the Embed's Field names and their types, from the dump
     */
    final public function __construct(
        private Values $values,
        private string $page,
        private string $path,
        private \stdClass $fields,
        private array $fieldTypes,
    ) {}

    public function __get(string $name): Text|RichText|Url|Image
    {
        $type = $this->fieldTypes[$name] ?? throw new \LogicException("The Embed at $this->path has no Field $name.");

        return $this->values->of($this->page, "$this->path/$name", $type, $this->fields->{$name} ?? null);
    }
}
