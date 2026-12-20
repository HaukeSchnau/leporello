<?php

declare(strict_types=1);

namespace Leporello\Schema;

/**
 * A Field of a custom Field type, which the Site declares with `fieldTypes()`. Its dump entry names that type.
 * Unlike a text Field, it is translatable only when it opts in: most custom values, such as a date range,
 * are the same in every language.
 */
final class Custom extends Field
{
    private ?string $fieldType = null;
    private bool $translatable = false;

    public function of(string $fieldType): static
    {
        $this->fieldType = $fieldType;

        return $this;
    }

    public function translatable(bool $translatable = true): static
    {
        $this->translatable = $translatable;

        return $this;
    }

    public function isTranslatable(): bool
    {
        return $this->translatable;
    }

    protected function type(): string
    {
        return $this->fieldType ?? throw new SchemaError("The custom Field $this->name names no Field type: call of() on it.");
    }

    protected function ruleProblems(string $path, Site $site): array
    {
        return match (true) {
            $this->fieldType === null => [['path' => $path, 'message' => 'names no Field type: call of() on it']],
            !$site->hasFieldType($this->fieldType) => [['path' => $path, 'message' => "has the type $this->fieldType, which the Site does not declare: add it with fieldTypes()"]],
            default => [],
        };
    }

    protected function problemsAt(string $path, mixed $value, Site $site): array
    {
        return self::at($path, $site->fieldType($this->type())->problems($value));
    }
}
