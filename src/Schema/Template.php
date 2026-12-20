<?php

declare(strict_types=1);

namespace Leporello\Schema;

/** A kind of Page, with its own Fields. */
final class Template
{
    /** @var list<Field> */
    private array $fields = [];

    private function __construct(
        public readonly string $name,
        private readonly string $label,
    ) {}

    public static function make(string $name, string $label): self
    {
        return new self($name, $label);
    }

    public function fields(Field ...$fields): self
    {
        $this->fields = array_values($fields);

        return $this;
    }

    /** @return array{label: string, fields: list<array<string, scalar>>} */
    public function toDump(): array
    {
        return ['label' => $this->label, 'fields' => array_map(static fn (Field $field) => $field->toDump(), $this->fields)];
    }
}
