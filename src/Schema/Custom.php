<?php

declare(strict_types=1);

namespace Leporello\Schema;

/** A Field of a custom Field type, which the Site declares with `fieldTypes()`. Its dump entry names that type. */
final class Custom extends Field
{
    private ?string $fieldType = null;

    public function of(string $fieldType): static
    {
        $this->fieldType = $fieldType;

        return $this;
    }

    protected function type(): string
    {
        return $this->fieldType ?? throw new SchemaError("The custom Field $this->name names no Field type: call of() on it.");
    }

    protected function problemsAt(string $path, mixed $value, Site $site): array
    {
        return self::at($path, $site->fieldType($this->type())->problems($value));
    }
}
