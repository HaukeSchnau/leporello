<?php

declare(strict_types=1);

namespace Leporello\Render;

use Leporello\Media\MediaFile;

/**
 * An image Field's value in a template: the media file it names, as the library has it now.
 * Printing it prints its URL, escaped. An empty value, or a file no longer in the library, is ''.
 */
final readonly class Image implements \Stringable
{
    /** @param ?string $translation the language rendered when it is not the source language */
    public function __construct(
        public string $page,
        public string $field,
        private ?MediaFile $file,
        private ?string $translation,
    ) {}

    public function __toString(): string
    {
        return htmlspecialchars($this->raw(), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    /** The URL of the file's current version, unescaped. */
    public function raw(): string
    {
        return $this->file?->url() ?? '';
    }

    /** The file's alt text in the language being rendered, or in the source language when it has no Translation. */
    public function alt(): Text
    {
        if ($this->file === null) {
            return new Text($this->page, "$this->field/alt", null);
        }
        $translation = $this->translation === null ? null : $this->file->translation($this->translation, 'alt');
        $alt = $translation instanceof \stdClass && property_exists($translation, 'value') ? $translation->value : $this->file->field('alt');

        return new Text($this->file->id, 'alt', is_string($alt) ? $alt : null);
    }

    /** The current version's width in pixels, null for an empty value or a PDF. */
    public function width(): ?int
    {
        return $this->file?->file()['width'] ?? null;
    }

    public function height(): ?int
    {
        return $this->file?->file()['height'] ?? null;
    }
}
