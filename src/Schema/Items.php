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

    /** @return array<true> the names of the Fields that an item's $values hide */
    public function hidden(\stdClass $values): array
    {
        return $this->fields->hidden($values);
    }

    public function field(string $name): ?Field
    {
        return $this->fields->get($name);
    }

    protected function type(): string
    {
        return 'list';
    }

    protected function ruleProblems(string $path, Site $site): array
    {
        if (!isset($this->fields) || $this->fields->toDump() === []) {
            return [['path' => $path, 'message' => 'has no Fields: call fields() on it']];
        }

        return $this->fields->schemaProblems($path, $site, "the list $this->name", ['id' => "the list item's ID"]);
    }

    protected function rules(): array
    {
        return ['fields' => $this->fields->toDump()];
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
