<?php

declare(strict_types=1);

namespace Leporello\Render;

/** A text Field's value in a template. Printing it escapes it, and it knows which Field it came from. */
final readonly class Text implements \Stringable
{
    public function __construct(
        public string $page,
        public string $field,
        private ?string $value,
        private ?FieldTags $tags = null,
    ) {}

    public function __toString(): string
    {
        $html = htmlspecialchars($this->raw(), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');

        return $this->tags?->mark($this->field, $html) ?? $html;
    }

    /** The unescaped value, for code that escapes it itself. An empty value is ''. */
    public function raw(): string
    {
        $this->tags?->note($this->field, $this->value ?? '');

        return $this->value ?? '';
    }

    public function isEmpty(): bool
    {
        return ($this->value ?? '') === '';
    }
}
