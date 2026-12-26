<?php

declare(strict_types=1);

namespace Leporello\Schema;

use Leporello\Content\Pages;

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
    private bool $unlistedSearched = false;
    /** @var list<string> */
    private array $folders = [];
    private bool $once = false;
    private ?string $newestFirst = null;
    private ?int $pageSize = null;
    /** @var array{string, string}|null */
    private ?array $filter = null;
    private ?string $tone = null;
    private ?string $toneField = null;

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

    /**
     * Whether the search index holds its Pages, such as not for a listing with no text of its own. It holds
     * the listed ones. With $unlisted it holds those that are public but in no menu too.
     */
    public function search(bool $searched = true, bool $unlisted = false): self
    {
        $this->searched = $searched;
        $this->unlistedSearched = $unlisted;

        return $this;
    }

    /**
     * Where its Pages may lie: right under one of these paths in `content/`. While the Site has none of
     * them, such as after a client moved the folder, a Page may lie anywhere (folders()).
     */
    public function under(string ...$folders): self
    {
        $this->folders = array_values($folders);

        return $this;
    }

    /** The Site has one Page of it at most, such as the home Page. */
    public function once(): self
    {
        $this->once = true;

        return $this;
    }

    /**
     * A list on its Pages shows $size entries at a time, and the rest at `/aktuelles/seite-2/` and so on
     * (`$page->paged()` in a template).
     */
    public function paged(int $size): self
    {
        $this->pageSize = $size;

        return $this;
    }

    /**
     * Its Pages list the Pages of $template, and each option of their select Field $field has an address of
     * its own for the entries that chose it, `/aktuelles/oberstufe/` (`$page->filter()` in a template).
     */
    public function filteredBy(string $template, string $field): self
    {
        $this->filter = [$template, $field];

        return $this;
    }

    /** Lists its Pages by a date Field, the newest first, everywhere Pages have an order. No editor gives them a place (Pages::inOrder()). */
    public function newestFirst(string $field): self
    {
        $this->newestFirst = $field;

        return $this;
    }

    /** Whether the search finds its unlisted Pages. */
    public function searchesUnlisted(): bool
    {
        return $this->searched && $this->unlistedSearched;
    }

    /** The Tone its Pages have, which a Section without Tones of its own takes. The Site's first Tone when it names none. */
    public function tone(string $tone): self
    {
        $this->tone = $tone;

        return $this;
    }

    /** The select Field an editor sets a Page's Tone with. Its options are Tones; while it is empty, tone() counts. */
    public function toneField(string $field): self
    {
        $this->toneField = $field;

        return $this;
    }

    public function isOnce(): bool
    {
        return $this->once;
    }

    /** The date Field its Pages are listed by, if any. */
    public function dateField(): ?string
    {
        return $this->newestFirst;
    }

    /** How many entries a list on its Pages shows at a time, or null when it shows all. */
    public function pageSize(): ?int
    {
        return $this->pageSize;
    }

    /** @return array{string, string}|null the Template and its select Field that a list on its Pages can be filtered by */
    public function filter(): ?array
    {
        return $this->filter;
    }

    /** @return list<string> the options that filter a list on its Pages, each a segment of a URL */
    public function filters(Site $site): array
    {
        $select = $this->filter === null ? null : $site->template($this->filter[0])?->field($this->filter[1]);

        return $select instanceof Select ? $select->values() : [];
    }

    /**
     * @param list<string> $paths the path of every Page in `content/`; a folder without a Page of its own is there as long as it holds one
     * @return list<string> the folders its Pages may lie in; empty when they may lie anywhere
     */
    public function folders(array $paths): array
    {
        return array_values(array_filter(
            $this->folders,
            static fn (string $folder): bool => array_filter($paths, static fn (string $path): bool => str_starts_with("$path/", "$folder/")) !== [],
        ));
    }

    /** @return array<string, mixed> what a new Page holds from the start, by Field: each default */
    public function defaults(\DateTimeImmutable $now): array
    {
        $defaults = [];
        foreach ($this->fields->all() as $field) {
            $defaults[$field->name] = $field->start($now);
        }

        return array_filter($defaults, static fn (mixed $value): bool => $value !== null);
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
     * What is wrong with one top-level Field on a Page of this Template that holds $values.
     *
     * @return list<Problem>
     */
    public function problems(string $field, \stdClass $values, Site $site): array
    {
        return $this->fields->problem($field, $values, $field, $site, "the Template $this->name");
    }

    /** @return array<true> the names of the Fields that a Page's $values hide */
    public function hidden(\stdClass $values): array
    {
        return $this->fields->hidden($values);
    }

    /**
     * @param list<string> $names
     * @return list<string> $names and every Field that shows or hides by one of them
     */
    public function withDependents(array $names): array
    {
        return $this->fields->withDependents($names);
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
        $problems = $this->fields->schemaProblems($path, $site, "the Template $this->name", defaults: $this->name !== self::SITE);
        foreach ($this->folders as $folder) {
            if (!Pages::isPath($folder)) {
                $problems[] = ['path' => $path, 'message' => "lies under $folder, which is no path in content/, such as aktuelles"];
            }
        }
        if ($this->newestFirst !== null && !$this->field($this->newestFirst) instanceof Date) {
            $problems[] = ['path' => $path, 'message' => "is listed by $this->newestFirst, which is not one of its date Fields"];
        }
        if ($this->pageSize !== null && $this->pageSize < 1) {
            $problems[] = ['path' => $path, 'message' => "is paged($this->pageSize), but a list shows at least 1 entry at a time"];
        }
        if ($this->filter !== null && !$site->template($this->filter[0])?->field($this->filter[1]) instanceof Select) {
            $problems[] = ['path' => $path, 'message' => "is filtered by {$this->filter[1]} of {$this->filter[0]}, which is no select Field of a Template"];
        }
        [$of, $by] = $this->filter ?? ['', ''];
        foreach (array_filter($this->filters($site), $site->numbersAPage(...)) as $option) {
            $problems[] = ['path' => $path, 'message' => "is filtered by $by of $of, whose option $option is the address of a numbered page; give the option another name"];
        }
        if ($this->tone !== null && !$site->hasTone($this->tone)) {
            $problems[] = ['path' => $path, 'message' => "has the Tone $this->tone, which the Site does not declare"];
        }
        if ($this->toneField !== null) {
            $field = $this->field($this->toneField);
            $strange = $field instanceof Select && !$field->isMultiple() ? array_filter($field->values(), static fn (string $tone): bool => !$site->hasTone($tone)) : null;
            if ($strange === null) {
                $problems[] = ['path' => $path, 'message' => "takes its Tone from $this->toneField, which is not one of its select Fields with one option to choose"];
            } elseif ($strange !== []) {
                $problems[] = ['path' => "$path/$this->toneField", 'message' => 'sets the Tone, but offers ' . implode(', ', $strange) . ', which the Site does not declare as a Tone'];
            }
        }

        return $problems;
    }

    /** @return array{label: string, search?: false|'unlisted', under?: list<string>, once?: true, newestFirst?: string, paged?: int, filteredBy?: array{string, string}, tone?: string, toneField?: string, fields: list<array<string, mixed>>} */
    public function toDump(): array
    {
        return ['label' => $this->label]
            + ($this->searched ? ($this->unlistedSearched ? ['search' => 'unlisted'] : []) : ['search' => false])
            + ($this->folders === [] ? [] : ['under' => $this->folders])
            + ($this->once ? ['once' => true] : [])
            + ($this->newestFirst === null ? [] : ['newestFirst' => $this->newestFirst])
            + ($this->pageSize === null ? [] : ['paged' => $this->pageSize])
            + ($this->filter === null ? [] : ['filteredBy' => $this->filter])
            + ($this->tone === null ? [] : ['tone' => $this->tone])
            + ($this->toneField === null ? [] : ['toneField' => $this->toneField])
            + ['fields' => $this->fields->toDump()];
    }
}
