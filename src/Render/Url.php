<?php

declare(strict_types=1);

namespace Leporello\Render;

/**
 * Where a Page, a file or a link leads, as it is now. Printing it escapes it. A Page no URL serves, an
 * empty link, or one whose target is not allowed or not public, is ''.
 */
readonly class Url implements \Stringable
{
    public function __construct(
        public string $page,
        public string $field,
        private ?string $url,
        private string $origin = '',
    ) {}

    public function __toString(): string
    {
        return htmlspecialchars($this->raw(), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    public function raw(): string
    {
        return $this->url ?? '';
    }

    public function isEmpty(): bool
    {
        return $this->raw() === '';
    }

    /** The URL with the Site's origin in front, `https://…`, for a canonical link or Open Graph. An external URL stays as it is. */
    public function absolute(): self
    {
        return new self($this->page, $this->field, str_starts_with($this->raw(), '/') ? $this->origin . $this->raw() : $this->url);
    }
}
