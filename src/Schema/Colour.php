<?php

declare(strict_types=1);

namespace Leporello\Schema;

/**
 * A colour a client picks: any colour as `#rrggbb`, or one of the Site's own by its name, so that a new
 * blue in the Schema is the new blue everywhere.
 */
final class Colour extends Field
{
    use Options;

    public const string HEX = '/\A#[0-9a-f]{6}\z/i';

    private bool $free = false;

    /** Any colour besides the options. Without options a colour is always free. */
    public function free(): static
    {
        $this->free = true;

        return $this;
    }

    protected function type(): string
    {
        return 'colour';
    }

    private function isFree(): bool
    {
        return $this->free || $this->options === [];
    }

    protected function ruleProblems(string $path, Site $site): array
    {
        $problems = [];
        foreach ($this->values() as $name) {
            if (preg_match(self::HEX, $site->colour($name) ?? '') !== 1) {
                $problems[] = ['path' => $path, 'message' => "offers $name, which is not a colour the Site declares in colours()"];
            }
        }

        return $problems;
    }

    protected function rules(): array
    {
        return ($this->options === [] ? [] : ['options' => $this->optionsDump()]) + ($this->isFree() ? ['free' => true] : []);
    }

    protected function valueProblems(mixed $value): array
    {
        if (in_array($value, $this->values(), true) || ($this->isFree() && is_string($value) && preg_match(self::HEX, $value) === 1)) {
            return [];
        }

        return ['must be ' . implode(' or ', [...($this->options === [] ? [] : ['one of ' . implode(', ', $this->values())]), ...($this->isFree() ? ['a colour as #rrggbb'] : [])]) . ', got ' . self::show($value)];
    }
}
