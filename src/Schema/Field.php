<?php

declare(strict_types=1);

namespace Leporello\Schema;

/** A named, typed value on a Page or a Section. Each Field type adds its own rules. */
abstract class Field
{
    private bool $required = false;

    /** @var array<string, scalar> the type's rules, in the order its builder methods set them */
    protected array $rules = [];

    final protected function __construct(
        private readonly string $name,
        private readonly string $label,
    ) {}

    public static function make(string $name, string $label): static
    {
        return new static($name, $label);
    }

    public function required(): static
    {
        $this->required = true;

        return $this;
    }

    abstract protected function type(): string;

    /** @return array<string, scalar> the dump entry: name, type, label, then the rules that are set */
    public function toDump(): array
    {
        return ['name' => $this->name, 'type' => $this->type(), 'label' => $this->label]
            + ($this->required ? ['required' => true] : [])
            + $this->rules;
    }
}
