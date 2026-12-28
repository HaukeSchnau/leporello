<?php

declare(strict_types=1);

namespace Leporello\Render;

use Leporello\Schema\When;

/**
 * What a template reads from a Page, a Section, a list item or an Embed: each Field its owner
 * declares, in the language being rendered, as a value that escapes itself. Each owner is an
 * instance of its typed class (see TemplateClasses), which extends a subclass of this one, so the
 * class says which select enums and item classes its Fields use. A hidden Field reads as an empty one.
 */
abstract readonly class View
{
    /**
     * @param string $path the owner's Field path: '' for a Page, `inhalt/se_…` for a Section in it
     * @param \stdClass $stored its Field values as stored, in the source language
     * @param array<string, array<mixed>> $fields its Fields' entries in the Schema dump, by name
     */
    public function __construct(
        protected Values $values,
        protected string $path,
        private \stdClass $stored,
        private array $fields,
    ) {}

    public function __get(string $name): mixed
    {
        return $this->read($name);
    }

    /** The language being rendered, for `<html lang>` and for the words a template says itself. */
    public function lang(): string
    {
        return $this->values->lang();
    }

    protected function declares(string $name): bool
    {
        return isset($this->fields[$name]);
    }

    protected function read(string $name): mixed
    {
        $field = $this->fields[$name] ?? throw new \LogicException(static::class . " has no Field $name.");

        $hidden = isset($field['when'], When::hidden($this->fields, $this->stored)[$name]);

        $by = is_string($field['describedBy'] ?? null) && isset($this->fields[$field['describedBy']]) ? $this->read($field['describedBy']) : null;

        return $this->values->of(static::class, $this->path === '' ? $name : "$this->path/$name", $field, $this->stored->{$name} ?? null, $hidden, $by instanceof Text ? $by : null);
    }
}
