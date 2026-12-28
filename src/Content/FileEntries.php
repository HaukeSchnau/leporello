<?php

declare(strict_types=1);

namespace Leporello\Content;

use Leporello\Json;
use Leporello\Media\Uses;
use Leporello\Schema\Link;

/**
 * What a Page's Content is without some files of the media library, and which of them it can't do without.
 *
 * An **entry** is a list item or an Embed that only lists a file: a link, file or image Field it requires leads to
 * the file, and besides it holds nothing but short values such as a name or a date. It goes with its file. Every
 * other reference keeps the file: a link inside a sentence, a card with a photo of its own, a Field of the Page.
 *
 * @phpstan-type Dumped array<mixed>
 */
final class FileEntries
{
    /** The Field types that say something about an entry rather than hold Content of their own. */
    private const array SHORT = ['text', 'date', 'time', 'number', 'toggle', 'select', 'colour', 'tel', 'email'];
    private const array LEADING = ['link', 'file', 'image'];

    /** @var array<string, true> each file that must stay */
    private array $kept = [];
    /** @var array<string, true> the IDs of the list items that go */
    private array $gone = [];

    /**
     * @param Dumped $dump the Schema dump, decoded to arrays
     * @param array<string, true> $files the media IDs to do without
     */
    private function __construct(private readonly array $dump, private readonly array $files) {}

    /**
     * @param Dumped $dump
     * @param list<string> $files
     * @return array{list<array{string, ?string, mixed, mixed}>, list<string>} each Field to change, with its language, its value and the one without the files; and the files the Page keeps
     */
    public static function without(Page $page, array $dump, array $files): array
    {
        $entries = new self($dump, array_fill_keys($files, true));
        $changes = $entries->page($page);

        return [$changes, array_keys($entries->kept)];
    }

    /** @return list<array{string, ?string, mixed, mixed}> */
    private function page(Page $page): array
    {
        $template = $page->id === Page::SITE ? $this->dump['site'] ?? [] : self::map($this->dump['templates'] ?? [])[$page->template] ?? [];
        $fields = self::fields(self::map($template)['fields'] ?? []);
        $values = (object) $page->fields();
        $changes = [];
        foreach ($this->places($fields, $values) as [$path, $field, $value]) {
            $after = $this->strip($field, $value);
            if ($after !== $value) {
                $changes[] = [$path, null, $value, $after];
            }
        }
        foreach ($page->translations() as $lang => $byPath) {
            foreach ($byPath instanceof \stdClass ? get_object_vars($byPath) : [] as $path => $translation) {
                $path = (string) $path;
                if (array_intersect_key($this->gone, array_flip(explode('/', $path))) !== []) {
                    $changes[] = [$path, $lang, $translation, null];
                    continue;
                }
                $value = $translation instanceof \stdClass ? $translation->value ?? null : null;
                if (!$translation instanceof \stdClass || !$this->names($value)) {
                    continue;
                }
                $after = $this->strip($this->fieldAt($fields, $values, explode('/', $path)), $value);
                if ($after !== $value) {
                    $changed = clone $translation;
                    $changed->value = $after;
                    $changes[] = [$path, $lang, $translation, $after === null ? null : $changed];
                }
            }
        }

        return $changes;
    }

    /**
     * The values a change addresses: each Field of the Page, and each Field inside a Section.
     *
     * @param array<string, Dumped> $fields
     * @return list<array{string, Dumped, mixed}>
     */
    private function places(array $fields, \stdClass $values): array
    {
        $places = [];
        foreach (get_object_vars($values) as $name => $value) {
            $field = $fields[$name] ?? [];
            if (($field['type'] ?? null) !== 'sections' || !is_array($value)) {
                $places[] = [(string) $name, $field, $value];
                continue;
            }
            foreach ($value as $section) {
                if ($section instanceof \stdClass && is_string($section->id ?? null) && ($section->fields ?? null) instanceof \stdClass) {
                    foreach ($this->places($this->sectionFields($section), $section->fields) as [$path, $inner, $held]) {
                        $places[] = ["$name/$section->id/$path", $inner, $held];
                    }
                }
            }
        }

        return $places;
    }

    /**
     * $value without the entries that list one of the files. A file it names in any other way is kept.
     *
     * @param Dumped $field
     */
    private function strip(array $field, mixed $value): mixed
    {
        if (!$this->names($value)) {
            return $value;
        }
        $before = $this->gone;

        return match (true) {
            ($field['type'] ?? null) === 'list' && is_array($value) => $this->filled($field, $value, $this->items(self::fields($field['fields'] ?? []), $value), $before),
            ($field['type'] ?? null) === 'richtext' && $value instanceof \stdClass && is_array($value->content ?? null) => $this->text($field, $value, $value->content),
            default => $this->keep($value),
        };
    }

    /**
     * @param array<string, Dumped> $fields
     * @param array<mixed> $items
     * @return list<mixed>
     */
    private function items(array $fields, array $items): array
    {
        $left = [];
        foreach ($items as $item) {
            $values = $item instanceof \stdClass ? $item->fields ?? null : null;
            if (!$item instanceof \stdClass || !$values instanceof \stdClass) {
                $left[] = $this->keep($item);
                continue;
            }
            if ($this->isEntry($fields, $values)) {
                $this->gone[is_string($item->id ?? null) ? $item->id : ''] = true;
                continue;
            }
            $left[] = $this->inside($item, $fields, $values);
        }

        return $left;
    }

    /**
     * @param Dumped $field
     * @param array<mixed> $nodes
     */
    private function text(array $field, \stdClass $doc, array $nodes): mixed
    {
        $left = [];
        $embeds = self::map($this->dump['embeds'] ?? []);
        foreach ($nodes as $node) {
            $attrs = $node instanceof \stdClass && ($node->type ?? null) === 'embed' ? $node->attrs ?? null : null;
            $values = $attrs instanceof \stdClass ? $attrs->fields ?? null : null;
            if (!$node instanceof \stdClass || !$attrs instanceof \stdClass || !$values instanceof \stdClass) {
                $left[] = $this->keep($node);
                continue;
            }
            $fields = self::fields(self::map($embeds[is_string($attrs->type ?? null) ? $attrs->type : ''] ?? [])['fields'] ?? []);
            if ($this->isEntry($fields, $values)) {
                continue;
            }
            $inside = $this->inside($attrs, $fields, $values);
            if ($inside !== $attrs) {
                $node = clone $node;
                $node->attrs = $inside;
            }
            $left[] = $node;
        }
        if ($left === $nodes) {
            return $doc;
        }
        if ($left === [] && ($field['required'] ?? false) === true) {
            return $this->keep($doc);
        }
        $changed = clone $doc;
        $changed->content = $left;

        return $left === [] ? null : $changed;
    }

    /**
     * An item or an Embed with each of its Fields stripped.
     *
     * @param array<string, Dumped> $fields
     */
    private function inside(\stdClass $holder, array $fields, \stdClass $values): \stdClass
    {
        $changed = null;
        foreach (get_object_vars($values) as $name => $value) {
            $after = $this->strip($fields[$name] ?? [], $value);
            if ($after !== $value) {
                $changed ??= clone $values;
                $changed->{$name} = $after;
            }
        }
        if ($changed === null) {
            return $holder;
        }
        $holder = clone $holder;
        $holder->fields = $changed;

        return $holder;
    }

    /**
     * The list with what is left of it, or as it was when it may not be empty.
     *
     * @param Dumped $field
     * @param array<mixed> $items
     * @param list<mixed> $left
     * @param array<string, true> $gone
     */
    private function filled(array $field, array $items, array $left, array $gone): mixed
    {
        if ($left === [] && ($field['required'] ?? false) === true) {
            $this->gone = $gone;

            return $this->keep($items);
        }

        return $left === [] ? null : ($left === $items ? $items : $left);
    }

    /** @param array<string, Dumped> $fields */
    private function isEntry(array $fields, \stdClass $values): bool
    {
        $leads = false;
        foreach (get_object_vars($values) as $name => $value) {
            $type = $fields[$name]['type'] ?? null;
            if ($value === null || in_array($type, self::SHORT, true)) {
                continue;
            }
            if ($leads || !in_array($type, self::LEADING, true) || ($fields[$name]['required'] ?? false) !== true || !$this->names($value)) {
                return false;
            }
            $leads = true;
        }

        return $leads;
    }

    /** Marks every file that $value names as one that stays. */
    private function keep(mixed $value): mixed
    {
        foreach ($this->named($value) as $file) {
            $this->kept[$file] = true;
        }

        return $value;
    }

    private function names(mixed $value): bool
    {
        return $this->named($value) !== [];
    }

    /** @return list<string> the files that $value names, in any place inside it */
    private function named(mixed $value): array
    {
        $found = array_column(Uses::inFields((object) ['value' => $value]), 0);

        return array_values(array_filter($found, fn (string $file): bool => isset($this->files[$file])));
    }

    /**
     * The Field at a Translation's path, whose every second part names a Section or a list item.
     *
     * @param array<string, Dumped> $fields
     * @param list<string> $path
     * @return Dumped
     */
    private function fieldAt(array $fields, \stdClass $values, array $path): array
    {
        $field = $fields[$path[0] ?? ''] ?? [];
        if (count($path) < 3) {
            return $field;
        }
        foreach (is_array($values->{$path[0]} ?? null) ? $values->{$path[0]} : [] as $item) {
            if ($item instanceof \stdClass && ($item->id ?? null) === $path[1] && ($item->fields ?? null) instanceof \stdClass) {
                $inner = ($field['type'] ?? null) === 'sections' ? $this->sectionFields($item) : self::fields($field['fields'] ?? []);

                return $this->fieldAt($inner, $item->fields, array_slice($path, 2));
            }
        }

        return [];
    }

    /** @return array<string, Dumped> */
    private function sectionFields(\stdClass $section): array
    {
        $type = self::map($this->dump['sectionTypes'] ?? [])[is_string($section->type ?? null) ? $section->type : ''] ?? [];

        return self::fields(self::map($type)['fields'] ?? []);
    }

    /** @return array<string, Dumped> by name */
    private static function fields(mixed $fields): array
    {
        $byName = [];
        foreach (is_array($fields) ? $fields : [] as $field) {
            if (is_array($field) && is_string($field['name'] ?? null)) {
                $byName[$field['name']] = $field;
            }
        }

        return $byName;
    }

    /** @return array<string, mixed> */
    private static function map(mixed $value): array
    {
        $map = [];
        foreach (is_array($value) ? $value : [] as $key => $inner) {
            $map[(string) $key] = $inner;
        }

        return $map;
    }

    /**
     * $now with every entry again that $after lacks and $before has, if $takes takes it, each behind the neighbour it
     * had, so that what a colleague changed in the meantime stays.
     *
     * @param \Closure(mixed): bool $takes
     */
    public static function putBack(mixed $now, mixed $before, mixed $after, \Closure $takes): mixed
    {
        if ($before instanceof \stdClass && is_array($before->content ?? null)) {
            $doc = $now instanceof \stdClass && is_array($now->content ?? null) ? clone $now : (object) ['type' => 'doc', 'content' => []];
            $doc->content = self::putBack($doc->content, $before->content, $after instanceof \stdClass ? $after->content ?? [] : [], $takes);

            return $doc->content === [] ? $now : $doc;
        }
        if (!is_array($before)) {
            return $now;
        }
        $list = array_values(is_array($now) ? $now : []);
        $left = array_values(is_array($after) ? $after : []);
        $previous = null;
        foreach ($before as $entry) {
            $at = self::find($list, $entry);
            $was = self::find($left, $entry);
            if ($at === null && $was === null) {
                if (!$takes($entry)) {
                    continue;
                }
                $behind = $previous === null ? -1 : self::find($list, $previous) ?? count($list) - 1;
                $list = [...array_slice($list, 0, $behind + 1), $entry, ...array_slice($list, $behind + 1)];
            } elseif ($at !== null && $was !== null && !Json::equal($entry, $left[$was])) {
                $list = array_replace($list, [$at => self::filledAgain($list[$at], $entry, $left[$was], $takes)]);
            }
            $previous = $entry;
        }

        return $list === [] ? $now : $list;
    }

    /**
     * The item or Embed $now with the entries again that went from the lists inside it.
     *
     * @param \Closure(mixed): bool $takes
     */
    private static function filledAgain(mixed $now, mixed $before, mixed $after, \Closure $takes): mixed
    {
        [$from, $was, $is] = array_map(static fn (mixed $holder): mixed => $holder instanceof \stdClass ? $holder->fields ?? $holder->attrs ?? null : null, [$before, $after, $now]);
        if (!$now instanceof \stdClass || !$from instanceof \stdClass || !$was instanceof \stdClass || !$is instanceof \stdClass) {
            return $now;
        }
        $now = clone $now;
        if (isset($now->attrs)) {
            $now->attrs = self::filledAgain($is, $from, $was, $takes);

            return $now;
        }
        $fields = clone $is;
        foreach (get_object_vars($from) as $name => $value) {
            if (!Json::equal($value, $was->{$name} ?? null)) {
                $fields->{$name} = self::putBack($is->{$name} ?? null, $value, $was->{$name} ?? null, $takes);
            }
        }
        $now->fields = $fields;

        return $now;
    }

    /**
     * Where $list has the entry: by its ID, or as it is for a node of a text.
     *
     * @param array<mixed> $list
     */
    private static function find(array $list, mixed $entry): ?int
    {
        $id = self::id($entry);
        foreach (array_values($list) as $i => $other) {
            if ($id === null ? Json::equal($other, $entry) : self::id($other) === $id) {
                return $i;
            }
        }

        return null;
    }

    private static function id(mixed $entry): ?string
    {
        $attrs = $entry instanceof \stdClass ? $entry->attrs ?? null : null;
        $id = $entry instanceof \stdClass ? $entry->id ?? ($attrs instanceof \stdClass ? $attrs->id ?? null : null) : null;

        return is_string($id) ? $id : null;
    }
}
