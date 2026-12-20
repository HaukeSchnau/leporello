<?php

declare(strict_types=1);

namespace Leporello\Schema;

/** One value from a fixed list of options. An empty select stores `null`. */
final class Select extends Field
{
    /** @var array<string, string> value => label */
    private array $options = [];

    /** Named arguments, value: 'Label', in the order the panel lists them. */
    public function options(string ...$options): static
    {
        foreach ($options as $value => $label) {
            if (!is_string($value)) {
                throw new SchemaError("Select $this->name: name each option, as in options(kurs: 'Kurs').");
            }
            $this->options[$value] = $label;
        }

        return $this;
    }

    protected function type(): string
    {
        return 'select';
    }

    protected function rules(): array
    {
        if ($this->options === []) {
            throw new SchemaError("Select $this->name has no options: call options() on it.");
        }
        $options = [];
        foreach ($this->options as $value => $label) {
            $options[] = ['value' => $value, 'label' => $label];
        }

        return ['options' => $options];
    }

    protected function valueProblems(mixed $value): array
    {
        return is_string($value) && isset($this->options[$value])
            ? []
            : ['must be one of ' . implode(', ', array_keys($this->options)) . ', got ' . self::show($value)];
    }
}
