<?php

declare(strict_types=1);

namespace Leporello\Render;

use Leporello\Content\Page;

/**
 * `$page` in a template: each Field its Template declares, in the language being rendered, as a
 * value that escapes itself. A Page is an instance of its Template's typed class, which extends this
 * one (see TemplateClasses).
 */
abstract readonly class PageView
{
    /**
     * @param array<string, string> $fieldTypes the Template's Field names and their types, from the dump
     * @param ?string $translation the language rendered when it is not the source language
     */
    final public function __construct(
        private Page $page,
        private array $fieldTypes,
        private Values $values,
        private string $lang,
        private ?string $translation,
        private Hreflang $hreflang,
    ) {}

    public function __get(string $name): Text|RichText|Url|Image
    {
        $type = $this->fieldTypes[$name] ?? throw new \LogicException("The Template {$this->page->template} has no Field $name.");

        return $this->values->of($this->page->id, $name, $type, $this->page->fieldIn($name, $this->translation));
    }

    /** The language being rendered, for `<html lang>`. */
    public function lang(): string
    {
        return $this->lang;
    }

    public function hreflang(): Hreflang
    {
        return $this->hreflang;
    }
}
