<?php

declare(strict_types=1);

namespace Leporello\Schema;

/**
 * A list of items with their own Fields. Each item is `{"id": "it_…", "fields": {…}}`, and the list is
 * set as one value. Translations address a Field inside an item by the item's ID, unless each language has a
 * list of its own: then the whole list is one Translation, and nothing inside it has one.
 */
final class Items extends Field
{
    private Fields $fields;
    private bool $perLanguage = false;
    private ?string $entry = null;

    public function fields(Field ...$fields): static
    {
        $this->fields = Fields::of(...$fields);

        return $this;
    }

    /** What one item is, in one word and as a button says it: `entry('Person')` for "Person hinzufügen". */
    public function entry(string $noun): static
    {
        if (trim($noun) === '') {
            $this->mistake("entry() needs the word for one item, as in entry('Person')");
        }
        $this->entry = $noun;

        return $this;
    }

    /** The word for one item, or null when the Schema has none. */
    public function noun(): ?string
    {
        return $this->entry;
    }

    /** Lets the list hold other items, or the same in another order, in each language. */
    public function perLanguage(): static
    {
        $this->perLanguage = true;

        return $this;
    }

    public function isTranslatable(): bool
    {
        return $this->perLanguage;
    }

    /** @return array<true> the names of the Fields that an item's $values hide */
    public function hidden(\stdClass $values): array
    {
        return $this->fields->hidden($values);
    }

    /** @return list<Field> of an item, in declared order */
    public function allFields(): array
    {
        return $this->fields->all();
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
        $fields = $this->fields->toDump();

        return ($this->entry === null ? [] : ['entry' => $this->entry]) + ['fields' => $this->perLanguage ? self::untranslated($fields) : $fields];
    }

    /**
     * Fields without Translations of their own, those of a list inside a list too.
     *
     * @param array<mixed> $fields their dump entries
     * @return list<mixed>
     */
    private static function untranslated(array $fields): array
    {
        return array_map(static function (mixed $field): mixed {
            if (!is_array($field)) {
                return $field;
            }
            unset($field['translatable']);
            if (($field['type'] ?? null) === 'list' && is_array($field['fields'] ?? null)) {
                $field['fields'] = self::untranslated($field['fields']);
            }

            return $field;
        }, array_values($fields));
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
