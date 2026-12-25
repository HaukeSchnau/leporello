<?php

declare(strict_types=1);

namespace Leporello\Schema;

/** One value from a fixed list of options, or several of them. An empty select stores `null`. */
final class Select extends Field
{
    use Options;

    private bool $multiple = false;

    /** Takes any number of the options. The value is a list, which every editor writes in the order of the options. */
    public function multiple(): static
    {
        $this->multiple = true;

        return $this;
    }

    public function isMultiple(): bool
    {
        return $this->multiple;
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

        return Site::nameProblems($path, 'option', $this->values());
    }

    protected function rules(): array
    {
        return ['options' => $this->optionsDump()] + ($this->multiple ? ['multiple' => true] : []);
    }

    /** Several options in the order the Schema lists them, with those it doesn't have at the end, for valueProblems() to name. */
    public function ordered(mixed $value): mixed
    {
        return $this->multiple && is_array($value) && array_filter($value, is_string(...)) === $value
            ? [...array_intersect($this->values(), $value), ...array_diff($value, $this->values())]
            : $value;
    }

    protected function valueProblems(mixed $value): array
    {
        $oneOf = implode(', ', $this->values());
        if (!$this->multiple) {
            return in_array($value, $this->values(), true) ? [] : ["must be one of $oneOf, got " . self::show($value)];
        }
        if (!is_array($value) || !array_is_list($value) || $value === []) {
            return self::listProblems($value, "options of $oneOf");
        }
        $unknown = array_filter($value, fn (mixed $option): bool => !in_array($option, $this->values(), true));

        // The order is no problem: options may move in the Schema while Content stays.
        return match (true) {
            $unknown !== [] => ["may hold only $oneOf, got " . implode(', ', array_map(self::show(...), $unknown))],
            count(array_unique($value, SORT_REGULAR)) < count($value) => ['holds an option twice'],
            default => [],
        };
    }
}
