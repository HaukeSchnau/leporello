<?php

declare(strict_types=1);

namespace Leporello\Schema;

/** A kind of Page, with its own Fields. */
final class Template
{
    /** @var array<string, Field> by name, in declared order */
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
        $this->fields = [];
        foreach ($fields as $field) {
            $this->fields[$field->name] = $field;
        }

        return $this;
    }

    /**
     * What is wrong with one value of a Page of this Template.
     *
     * @return list<string>
     */
    public function problems(string $field, mixed $value): array
    {
        return isset($this->fields[$field]) ? $this->fields[$field]->problems($value) : ["is not a Field of the Template $this->name"];
    }

    /**
     * What is wrong with all the values of a Page of this Template. Every Field has its key, and an
     * empty one holds `null`.
     *
     * @param array<string, mixed> $values
     * @param array<string, list<string>> $found problems found before the values could be read, which replace checking them
     * @return list<array{field: string, message: string}>
     */
    public function pageProblems(array $values, array $found = []): array
    {
        $problems = [];
        foreach ([...array_keys($this->fields), ...array_keys(array_diff_key($values, $this->fields))] as $field) {
            $field = (string) $field;
            $messages = match (true) {
                isset($found[$field]) => $found[$field],
                !array_key_exists($field, $values) => ['is missing; an empty value is stored as null'],
                default => $this->problems($field, $values[$field]),
            };
            foreach ($messages as $message) {
                $problems[] = ['field' => $field, 'message' => $message];
            }
        }

        return $problems;
    }

    /** @return array{label: string, fields: list<array<string, mixed>>} */
    public function toDump(): array
    {
        return ['label' => $this->label, 'fields' => array_values(array_map(static fn (Field $field) => $field->toDump(), $this->fields))];
    }
}
