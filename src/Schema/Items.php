<?php

declare(strict_types=1);

namespace Leporello\Schema;

/**
 * A list of items with their own Fields. Each item is `{"id": "it_…", "fields": {…}}`, and the list is
 * set as one value. Translations address a Field inside an item by the item's ID.
 */
final class Items extends Field
{
    private Fields $fields;

    public function fields(Field ...$fields): static
    {
        $this->fields = Fields::of(...$fields);

        return $this;
    }

    public function field(string $name): ?Field
    {
        return $this->fields->get($name);
    }

    protected function type(): string
    {
        return 'list';
    }

    protected function rules(): array
    {
        $fields = isset($this->fields) ? $this->fields->toDump() : [];
        if ($fields === []) {
            throw new SchemaError("The list $this->name has no Fields: call fields() on it.");
        }

        return ['fields' => $fields];
    }

    protected function problemsAt(string $path, mixed $value, Site $site): array
    {
        if (!is_array($value) || !array_is_list($value) || $value === []) {
            return self::at($path, self::listProblems($value, 'items'));
        }
        [$items, $problems] = self::byId($value, 'it', 'list item', $path);
        foreach ($items as $id => $item) {
            $unknown = array_diff(array_keys(get_object_vars($item)), ['id', 'fields']);
            array_push($problems, ...($unknown === []
                ? $this->fields->problems($item->fields ?? null, "$path/$id", $site, "the list $this->name")
                : [['field' => "$path/$id", 'message' => 'a list item has only id and fields, not ' . implode(', ', $unknown)]]));
        }

        return $problems;
    }
}
