<?php

declare(strict_types=1);

namespace Leporello\Schema;

/**
 * A whole number, or one with up to `decimals` places. The unit is shown beside it. The panel holds a
 * value as a JavaScript number, so one that JavaScript would round is refused.
 */
final class Number extends Field
{
    /** JavaScript's Number.MAX_SAFE_INTEGER. */
    private const int LARGEST = 9_007_199_254_740_991;

    /** A double keeps 15 digits, so more places would leave none before the comma. */
    private const int MOST_DECIMALS = 10;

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

    protected function ruleProblems(string $path, Site $site): array
    {
        return $this->decimals === null || ($this->decimals >= 1 && $this->decimals <= self::MOST_DECIMALS)
            ? []
            : [['path' => $path, 'message' => 'takes 1 to ' . self::MOST_DECIMALS . " decimals, got $this->decimals"]];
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
        if (abs($value) > self::LARGEST) {
            return ['is too large, got ' . self::show($value)];
        }
        if ($this->decimals === null) {
            return is_int($value) ? [] : ['must be a whole number, got ' . self::show($value)];
        }

        return round($value, $this->decimals) == $value ? [] : ["at most {$this->decimals} decimals, got " . self::show($value)];
    }
}
