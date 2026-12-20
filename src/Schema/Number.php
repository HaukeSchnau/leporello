<?php

declare(strict_types=1);

namespace Leporello\Schema;

/** A whole number, or one with up to `decimals` places. The unit is shown beside it. */
final class Number extends Field
{
    private ?int $decimals = null;
    private ?string $unit = null;

    public function decimals(int $places): static
    {
        $this->decimals = $places;

        return $this;
    }

    public function unit(string $unit): static
    {
        $this->unit = $unit;

        return $this;
    }

    protected function type(): string
    {
        return 'number';
    }

    protected function rules(): array
    {
        return ($this->decimals === null ? [] : ['decimals' => $this->decimals])
            + ($this->unit === null ? [] : ['unit' => $this->unit]);
    }

    protected function valueProblems(mixed $value): array
    {
        if (!is_int($value) && !is_float($value)) {
            return ['must be a number, got ' . self::show($value)];
        }
        if ($this->decimals === null) {
            return is_int($value) ? [] : ['must be a whole number, got ' . self::show($value)];
        }

        return round($value, $this->decimals) == $value ? [] : ["at most {$this->decimals} decimals, got " . self::show($value)];
    }
}
