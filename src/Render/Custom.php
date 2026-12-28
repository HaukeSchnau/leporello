<?php

declare(strict_types=1);

namespace Leporello\Render;

/**
 * A custom Field's value in a template. Printing it prints what its Field type's render helper
 * makes of it, escaped, and it knows which Field it came from. A value with an object shape also
 * gives its properties, as `$eintrag->zeitraum->bis`: each custom type's typed class (see
 * TemplateClasses) extends this one and types them from the shape.
 */
abstract readonly class Custom implements \Stringable
{
    /** @param \Closure(): string $text the render helper's text for the value */
    final public function __construct(
        public string $page,
        public string $field,
        private mixed $value,
        private \Closure $text,
        private ?FieldTags $tags = null,
    ) {}

    public function __toString(): string
    {
        $text = $this->value === null ? '' : ($this->text)();
        $this->tags?->note($this->field, $text);
        $html = htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');

        return $this->tags?->mark($this->field, $html) ?? $html;
    }

    /** The value as stored, decoded as in `page.json` (objects as `stdClass`), or null when it is empty. */
    public function raw(): mixed
    {
        return $this->value;
    }

    public function isEmpty(): bool
    {
        return $this->value === null;
    }

    /** A property of an object value, or null when the value or the property is empty. */
    public function __get(string $name): mixed
    {
        return $this->value instanceof \stdClass ? $this->value->{$name} ?? null : null;
    }
}
