<?php

declare(strict_types=1);

namespace Leporello\Render;

use Leporello\Content\Page;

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
        private Values $values,
    ) {}

    public function __get(string $name): Text|RichText|Url
    {
        $type = $this->fieldTypes[$name] ?? throw new \LogicException("The Template {$this->page->template} has no Field $name.");

        return $this->values->of($this->page->id, $name, $type, $this->page->field($name));
    }
}
