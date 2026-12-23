<?php

declare(strict_types=1);

namespace Leporello\Render;

/**
 * `$section` in a Section template, and one entry of a sections Field in a Template. Printing it
 * renders the Section through `site/sections/<type>.php`, inside a `<section>` that carries the
 * type's class, `data-variant` and `data-tone`, which the Section's CSS selects on.
 */
abstract readonly class SectionView extends View implements \Stringable
{
    /** @param array<string, array<mixed>> $fields */
    final public function __construct(
        Values $values,
        string $path,
        \stdClass $stored,
        array $fields,
        private string $sectionId,
        private string $type,
        private string $variant,
        private string $tone,
    ) {
        parent::__construct($values, $path, $stored, $fields);
    }

    public function __get(string $name): mixed
    {
        return match ($name) {
            'id' => $this->sectionId,
            'variant' => $this->values->option(TemplateClasses::enumClass(static::class . 'Variant'), $this->variant, "$this->path/\$variant"),
            'tone' => $this->values->option(TemplateClasses::enumClass(TemplateClasses::TONE), $this->tone, "$this->path/\$tone"),
            // A Section type that places no form may have a Field of that name.
            'form' => $this->declares('form') ? parent::__get($name) : $this->values->form('sectionTypes', $this->type, $this->sectionId),
            default => parent::__get($name),
        };
    }

    public function __toString(): string
    {
        return $this->values->section($this, $this->path, $this->sectionId, $this->type, $this->variant, $this->tone);
    }
}
