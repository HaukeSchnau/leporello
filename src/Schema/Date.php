<?php

declare(strict_types=1);

namespace Leporello\Schema;

/** A calendar date as `YYYY-MM-DD`, or with a time of day as `YYYY-MM-DDTHH:MM`. Each value says itself which of the two it is. */
final class Date extends Field
{
    private const string DAY = '(\d{4})-(\d\d)-(\d\d)';
    private const string TIME = 'T([01]\d|2[0-3]):[0-5]\d';

    /** @var bool|'optional' whether a value has a time of day: never, always, or as whoever fills it in decides */
    private bool|string $withTime = false;

    private ?string $after = null;

    /**
     * The Field holds the end of what $field, a date above it among the same Fields, begins: it never lies before
     * it. The panel then asks for a time alone while both are on one day, and takes the end along when the start moves.
     */
    public function after(string $field): static
    {
        $this->after = $field;

        return $this;
    }

    public function startField(): ?string
    {
        return $this->after;
    }

    /** What is wrong with $end, a date the Field holds, beside $start, or null. A day without a time lasts all day. */
    public function beforeStart(mixed $end, mixed $start): ?string
    {
        if (!is_string($end) || !is_string($start) || $this->after === null) {
            return null;
        }
        $length = strlen($end) > 10 && strlen($start) > 10 ? 16 : 10;

        return strcmp(substr($end, 0, $length), substr($start, 0, $length)) < 0 ? "lies before $this->after, which is $start" : null;
    }

    /** Every value needs a time of day, or with $optional may have one, as for events of which some last all day. */
    public function withTime(bool $optional = false): static
    {
        $this->withTime = $optional ? 'optional' : true;

        return $this;
    }

    /** @return list<string>|string|int|float|bool|null */
    public function start(\DateTimeImmutable $now): array|string|int|float|bool|null
    {
        $default = parent::start($now);

        return $default === 'today' ? $now->format($this->withTime === true ? 'Y-m-d\TH:i' : 'Y-m-d') : $default;
    }

    protected function type(): string
    {
        return 'date';
    }

    protected function rules(): array
    {
        return ($this->withTime === false ? [] : ['withTime' => $this->withTime]) + ($this->after === null ? [] : ['after' => $this->after]);
    }

    protected function valueProblems(mixed $value): array
    {
        [$time, $form] = match ($this->withTime) {
            false => ['', 'YYYY-MM-DD'],
            true => [self::TIME, 'YYYY-MM-DDTHH:MM'],
            'optional' => ['(?:' . self::TIME . ')?', 'YYYY-MM-DD or YYYY-MM-DDTHH:MM'],
        };
        if (is_string($value) && preg_match('/\A' . self::DAY . "$time\z/", $value, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return [];
        }

        return ["must be a date as $form, got " . self::show($value)];
    }
}
