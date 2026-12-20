<?php

declare(strict_types=1);

namespace Leporello\Render;

/**
 * A link or image Field's value in a template: the URL its target has now. Printing it escapes it.
 * An empty value, or a target that is not allowed or not public, is ''.
 */
final readonly class Url implements \Stringable
{
    public function __construct(
        public string $page,
        public string $field,
        private ?string $url,
    ) {}

    public function __toString(): string
    {
        return htmlspecialchars($this->raw(), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    public function raw(): string
    {
        return $this->url ?? '';
    }
}
