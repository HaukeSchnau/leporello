<?php

declare(strict_types=1);

namespace Leporello\Schema;

/**
 * An element placed inside rich text, such as a notice or a button. It has Fields, but no Variant
 * or Tone. In the document it is an `embed` node: `{"type": "embed", "attrs": {"id": "em_…",
 * "type": <name>, "fields": {…}}}`.
 *
 * @phpstan-import-type Problem from Field
 * @phpstan-import-type SchemaProblem from Site
 */
final class Embed
{
    private Fields $fields;
    private ?string $form = null;

    private function __construct(
        public readonly string $name,
        public readonly string $label,
    ) {
        $this->fields = Fields::of();
    }

    public static function make(string $name, string $label): self
    {
        return new self($name, $label);
    }

    public function fields(Field ...$fields): self
    {
        $this->fields = Fields::of(...$fields);

        return $this;
    }

    /** @return list<Field> in declared order */
    public function allFields(): array
    {
        return $this->fields->all();
    }

    /** Places the Site's form $name wherever the Embed sits, where its template prints `$embed->form`. */
    public function form(string $name): self
    {
        $this->form = $name;

        return $this;
    }

    /**
     * What is wrong with an `embed` node, whose ID is checked already.
     *
     * @param string $path the Embed's path: its rich text Field's path, then its ID
     * @return list<Problem>
     */
    public function problems(\stdClass $attrs, string $path, Site $site): array
    {
        $unknown = array_diff(array_keys(get_object_vars($attrs)), ['id', 'type', 'fields']);
        if ($unknown !== []) {
            return [['field' => $path, 'message' => 'an Embed has only id, type and fields, not ' . implode(', ', $unknown)]];
        }

        return $this->fields->problems($attrs->fields ?? null, $path, $site, "the Embed $this->name");
    }

    /** @return list<SchemaProblem> */
    public function schemaProblems(string $path, Site $site): array
    {
        $placed = $this->form === null || $site->hasForm($this->form)
            ? []
            : [['path' => $path, 'message' => "places the form $this->form, which the Site does not declare"]];

        return [...$placed, ...$this->fields->schemaProblems($path, $site, "the Embed $this->name", $this->form === null ? [] : ['form' => "the Embed's form"])];
    }

    /** @return array{label: string, fields: list<array<string, mixed>>, form?: string} */
    public function toDump(): array
    {
        return ['label' => $this->label, 'fields' => $this->fields->toDump()] + ($this->form === null ? [] : ['form' => $this->form]);
    }
}
