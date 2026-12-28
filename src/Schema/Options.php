<?php

declare(strict_types=1);

namespace Leporello\Schema;

/** The options a Field offers, each a value with its label. */
trait Options
{
    /** @var array<string, string> value => label */
    private array $options = [];

    /** Named arguments, value: 'Label', in the order the panel lists them. */
    public function options(string ...$options): static
    {
        foreach ($options as $value => $label) {
            if (!is_string($value)) {
                $this->mistake("name each option, as in options(kurs: 'Kurs')");
                continue;
            }
            $this->options[$value] = $label;
        }

        return $this;
    }

    /** @return list<string> the options' values, in declared order */
    public function values(): array
    {
        return array_keys($this->options);
    }

    /** What the panel calls the option, or null for one the Field doesn't offer. */
    public function labelOf(string $value): ?string
    {
        return $this->options[$value] ?? null;
    }

    /** @return list<array{value: string, label: string}> */
    private function optionsDump(): array
    {
        return array_map(static fn (string $value, string $label): array => ['value' => $value, 'label' => $label], array_keys($this->options), $this->options);
    }
}
