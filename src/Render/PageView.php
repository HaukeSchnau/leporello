<?php

declare(strict_types=1);

namespace Leporello\Render;

use Leporello\Content\Page;
use Leporello\ContentError;

/**
 * `$page` in a template: each Field its Template declares, as a value that escapes itself. A Page is
 * an instance of its Template's typed class, which extends this one (see TemplateClasses).
 */
abstract readonly class PageView
{
    /** @param array<string, string> $fieldTypes the Template's Field names and their types, from the dump */
    final public function __construct(
        private Page $page,
        private array $fieldTypes,
    ) {}

    public function __get(string $name): Text
    {
        $type = $this->fieldTypes[$name] ?? throw new \LogicException("The Template {$this->page->template} has no Field $name.");
        $value = $this->page->field($name);

        return match (true) {
            $type !== 'text' => throw new \LogicException("Rendering $type Fields is not built yet ($name)."),
            $value !== null && !is_string($value) => throw new ContentError("{$this->page->id} $name: a text Field holds a string or null."),
            default => new Text($this->page->id, $name, $value),
        };
    }
}
