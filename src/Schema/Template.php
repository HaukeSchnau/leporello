<?php

declare(strict_types=1);

namespace Leporello\Schema;

/**
 * A kind of Page, with its own Fields.
 *
 * @phpstan-import-type Problem from Field
 * @phpstan-import-type SchemaProblem from Site
 */
final class Template
{
    /** The name of the Template that holds the Site Fields (Site::site()), and the folder in `content/` its one Page has. */
    public const string SITE = 'site';

    private Fields $fields;
    private bool $searched = true;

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

    /** Whether the search index holds its Pages, such as not for a listing with no text of its own. */
    public function search(bool $searched): self
    {
        $this->searched = $searched;

        return $this;
    }

    /** @return list<Field> in declared order */
    public function allFields(): array
    {
        return $this->fields->all();
    }

    public function field(string $name): ?Field
    {
        return $this->fields->get($name);
    }

    /**
     * What is wrong with one top-level Field's value on a Page of this Template.
     *
     * @return list<Problem>
     */
    public function problems(string $field, mixed $value, Site $site): array
    {
        return $this->fields->problem($field, $value, $field, $site, "the Template $this->name");
    }

    /**
     * What is wrong with all the values of a Page of this Template. Every Field has its key, and an
     * empty one holds `null`.
     *
     * @param array<string, list<string>> $found problems found before the values could be read, which replace checking them
     * @return list<Problem>
     */
    public function pageProblems(\stdClass $values, Site $site, array $found = []): array
    {
        return $this->fields->problems($values, '', $site, "the Template $this->name", $found);
    }

    /** @return list<SchemaProblem> */
    public function schemaProblems(string $path, Site $site): array
    {
        return $this->fields->schemaProblems($path, $site, "the Template $this->name");
    }

    /** @return array{label: string, search?: false, fields: list<array<string, mixed>>} */
    public function toDump(): array
    {
        return ['label' => $this->label] + ($this->searched ? [] : ['search' => false]) + ['fields' => $this->fields->toDump()];
    }
}
