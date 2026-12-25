<?php

declare(strict_types=1);

namespace Leporello\Schema;

/** A calendar date as `YYYY-MM-DD`, or with a time of day as `YYYY-MM-DDTHH:MM`. */
final class Date extends Field
{
    private bool $withTime = false;

    public function withTime(): static
    {
        $this->withTime = true;

        return $this;
    }

    public function start(\DateTimeImmutable $now): string|int|float|bool|null
    {
        $default = parent::start($now);

        return $default === 'today' ? $now->format($this->withTime ? 'Y-m-d\TH:i' : 'Y-m-d') : $default;
    }

    protected function type(): string
    {
        return 'date';
    }

    protected function rules(): array
    {
        return $this->withTime ? ['withTime' => true] : [];
    }

    protected function valueProblems(mixed $value): array
    {
        $pattern = $this->withTime ? '/\A(\d{4})-(\d\d)-(\d\d)T([01]\d|2[0-3]):[0-5]\d\z/' : '/\A(\d{4})-(\d\d)-(\d\d)\z/';
        if (is_string($value) && preg_match($pattern, $value, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return [];
        }

        return ['must be a date as ' . ($this->withTime ? 'YYYY-MM-DDTHH:MM' : 'YYYY-MM-DD') . ', got ' . self::show($value)];
    }
}
