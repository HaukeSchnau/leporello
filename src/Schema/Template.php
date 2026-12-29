<?php

declare(strict_types=1);

namespace Leporello\Schema;

use Leporello\Content\Page;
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

    /** The icons area() takes. The panel draws them (panel/src/Icon.tsx). */
    public const array ICONS = ['news', 'calendar', 'people', 'book', 'star', 'tag', 'place', 'list'];

    private Fields $fields;
    private ?string $description = null;
    /** @var array{label: string, new: string, icon: string}|null */
    private ?array $area = null;
    private bool $searched = true;
    /** @var list<string> */
    private array $folders = [];
    private bool $once = false;
    private ?string $newestFirst = null;
    private ?int $pageSize = null;
    /** @var array{string, string}|null */
    private ?array $filter = null;
    private ?string $tone = null;
    private ?string $toneField = null;
    /** @var array{field: string, hides: bool}|null */
    private ?array $menuField = null;
    /** @var array{field: string, hides: bool}|null */
    private ?array $cardField = null;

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

    /** What a Page of it is for, in a few words. The panel says it where a new Page may become one of several kinds. */
    public function description(string $description): self
    {
        $this->description = $description;

        return $this;
    }

    public function fields(Field ...$fields): self
    {
        $this->fields = Fields::of(...$fields);

        return $this;
    }

    /** Whether the search index holds its Pages, such as not for a listing with no text of its own. It never holds an unlisted one. */
    public function search(bool $searched = true): self
    {
        $this->searched = $searched;

        return $this;
    }

    /**
     * Its Pages are an Area of the panel: a list of their own, under the name visitors know them by. $new names
     * the button that starts one, and $icon is one of ICONS. Order, date and filter follow from newestFirst(),
     * which an Area needs, filteredBy() and under().
     */
    public function area(string $label, string $new, string $icon = 'list'): self
    {
        $this->area = ['label' => $label, 'new' => $new, 'icon' => $icon];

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

    /**
     * The toggle Field by which the Site's layout decides whether the Page is in the menu: on when it is, or with
     * $hides on when it isn't. The panel makes it one question with who sees the Page.
     */
    public function menuField(string $field, bool $hides = false): self
    {
        $this->menuField = ['field' => $field, 'hides' => $hides];

        return $this;
    }

    /** Whether $page is in the menu by the toggle that decides it, or null for a Template without one. */
    public function isInMenu(Page $page): ?bool
    {
        return $this->menuField === null ? null : ($page->field($this->menuField['field']) === true) !== $this->menuField['hides'];
    }

    /**
     * The toggle Field by which the overview above shows a card of the Page: on when it does, or with $hides on when it
     * doesn't. The panel's list of Pages says it beside one that the menu lacks.
     */
    public function cardField(string $field, bool $hides = false): self
    {
        $this->cardField = ['field' => $field, 'hides' => $hides];

        return $this;
    }

    /** Whether the overview above shows a card of $page by the toggle that decides it, or null for a Template without one. */
    public function hasCard(Page $page): ?bool
    {
        return $this->cardField === null ? null : ($page->field($this->cardField['field']) === true) !== $this->cardField['hides'];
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

    public function isArea(): bool
    {
        return $this->area !== null;
    }

    /**
     * Whether its Pages take place on their date, as events do, rather than being written on it, as news are:
     * a new Page doesn't start with today's.
     */
    public function looksAhead(): bool
    {
        $date = $this->newestFirst === null ? null : $this->field($this->newestFirst);

        return $date !== null && $date->start(new \DateTimeImmutable('@0')) === null;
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
        if ($this->area !== null && (trim($this->area['label']) === '' || trim($this->area['new']) === '')) {
            $problems[] = ['path' => $path, 'message' => "is an area without a name or without one for its button, as in area('Nachrichten', new: 'Neue Nachricht')"];
        }
        if ($this->area !== null && !in_array($this->area['icon'], self::ICONS, true)) {
            $problems[] = ['path' => $path, 'message' => "has the area icon {$this->area['icon']}, but the panel draws " . implode(', ', self::ICONS)];
        }
        if ($this->area !== null && $this->newestFirst === null) {
            $problems[] = ['path' => $path, 'message' => "is an area, whose list goes by a date: call newestFirst() with one of its date Fields"];
        }
        if ($this->area !== null && $this->once) {
            $problems[] = ['path' => $path, 'message' => 'is an area, a list of many Pages, but the Site has one of it at most'];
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
        if ($this->menuField !== null && !$this->field($this->menuField['field']) instanceof Toggle) {
            $problems[] = ['path' => $path, 'message' => "is in the menu by {$this->menuField['field']}, which is not one of its toggle Fields"];
        }
        if ($this->cardField !== null && !$this->field($this->cardField['field']) instanceof Toggle) {
            $problems[] = ['path' => $path, 'message' => "has a card by {$this->cardField['field']}, which is not one of its toggle Fields"];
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

    /** @return array{label: string, description?: string, area?: array{label: string, new: string, icon: string, looksAhead?: true}, search?: false, under?: list<string>, once?: true, newestFirst?: string, paged?: int, filteredBy?: array{string, string}, tone?: string, toneField?: string, menuField?: array{field: string, hides?: true}, cardField?: array{field: string, hides?: true}, fields: list<array<string, mixed>>} */
    public function toDump(): array
    {
        return ['label' => $this->label]
            + ($this->description === null ? [] : ['description' => $this->description])
            + ($this->area === null ? [] : ['area' => $this->area + ($this->looksAhead() ? ['looksAhead' => true] : [])])
            + ($this->searched ? [] : ['search' => false])
            + ($this->folders === [] ? [] : ['under' => $this->folders])
            + ($this->once ? ['once' => true] : [])
            + ($this->newestFirst === null ? [] : ['newestFirst' => $this->newestFirst])
            + ($this->pageSize === null ? [] : ['paged' => $this->pageSize])
            + ($this->filter === null ? [] : ['filteredBy' => $this->filter])
            + ($this->tone === null ? [] : ['tone' => $this->tone])
            + ($this->toneField === null ? [] : ['toneField' => $this->toneField])
            + ($this->menuField === null ? [] : ['menuField' => ['field' => $this->menuField['field']] + ($this->menuField['hides'] ? ['hides' => true] : [])])
            + ($this->cardField === null ? [] : ['cardField' => ['field' => $this->cardField['field']] + ($this->cardField['hides'] ? ['hides' => true] : [])])
            + ['fields' => $this->fields->toDump()];
    }
}
