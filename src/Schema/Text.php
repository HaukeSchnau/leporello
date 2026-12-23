<?php

declare(strict_types=1);

namespace Leporello\Schema;

final class Text extends Field
{
    use Translatable;

    private ?int $maxLength = null;
    private bool $multiline = false;

    /** In characters, not bytes. */
    public function maxLength(int $characters): static
    {
        $this->maxLength = $characters;

        return $this;
    }

    public function multiline(): static
    {
        $this->multiline = true;

        return $this;
    }

    protected function type(): string
    {
        return 'text';
    }

    protected function rules(): array
    {
        return ($this->maxLength === null ? [] : ['maxLength' => $this->maxLength])
            + ($this->multiline ? ['multiline' => true] : []);
    }

    protected function valueProblems(mixed $value): array
    {
        if (!is_string($value) || $value === '') {
            return self::stringProblems($value);
        }
        $problems = [];
        $length = mb_strlen($value);
        if ($this->maxLength !== null && $length > $this->maxLength) {
            $problems[] = "at most {$this->maxLength} characters, got $length";
        }
        if (!$this->multiline && preg_match('/[\r\n]/', $value) === 1) {
            $problems[] = 'must be one line';
        }

        return $problems;
    }
}
