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
                $this->mistake("name each option, as in options(kurs: 'Kurs')");
                continue;
            }
            $this->options[$value] = $label;
        }

        return $this;
    }

    /** @return list<string> the options' values, in order */
    public function values(): array
    {
        return array_map(strval(...), array_keys($this->options));
    }

    protected function type(): string
    {
        return 'select';
    }

    protected function ruleProblems(string $path, Site $site): array
    {
        if ($this->options === []) {
            return [['path' => $path, 'message' => 'has no options: call options() on it']];
        }

        return Site::nameProblems($path, 'option', array_keys($this->options));
    }

    protected function rules(): array
    {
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
