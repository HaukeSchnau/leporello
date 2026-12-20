<?php

declare(strict_types=1);

namespace Leporello\Schema;

/**
 * A named, typed value on a Page or a Section. Each Field type adds its own rules and checks a value
 * against them. An empty value is stored as `null`, which only an optional Field may hold.
 */
abstract class Field
{
    private ?string $help = null;
    private bool $required = false;

    final protected function __construct(
        public readonly string $name,
        private readonly string $label,
    ) {}

    public static function make(string $name, string $label): static
    {
        return new static($name, $label);
    }

    public function help(string $help): static
    {
        $this->help = $help;

        return $this;
    }

    public function required(): static
    {
        $this->required = true;

        return $this;
    }

    /** @return array<string, mixed> the dump entry: name, type, label, help, required, translatable, then the type's rules */
    final public function toDump(): array
    {
        return ['name' => $this->name, 'type' => $this->type(), 'label' => $this->label]
            + ($this->help === null ? [] : ['help' => $this->help])
            + ($this->required ? ['required' => true] : [])
            + ($this->isTranslatable() ? ['translatable' => true] : [])
            + $this->rules();
    }

    /** @return list<string> what is wrong with $value, empty when it is valid */
    final public function problems(mixed $value): array
    {
        if ($value === null) {
            return $this->required ? ['is required'] : [];
        }

        return $this->valueProblems($value);
    }

    abstract protected function type(): string;

    /** @return array<string, mixed> the rules that are set, in the type's fixed dump order */
    protected function rules(): array
    {
        return [];
    }

    protected function isTranslatable(): bool
    {
        return false;
    }

    /** @return list<string> */
    abstract protected function valueProblems(mixed $value): array;

    /** A value as it reads in a problem message. */
    final protected static function show(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '?';
    }

    /**
     * A non-empty string, or the problem with $value. An empty string is never stored: an empty
     * value is `null`.
     *
     * @return list<string>
     */
    final protected static function stringProblems(mixed $value): array
    {
        return match (true) {
            !is_string($value) => ['must be a string, got ' . self::show($value)],
            $value === '' => ['is empty; an empty value is stored as null'],
            default => [],
        };
    }
}
