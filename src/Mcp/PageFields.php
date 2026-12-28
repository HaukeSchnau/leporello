<?php

declare(strict_types=1);

namespace Leporello\Mcp;

use Leporello\Content\Page;
use Leporello\ContentError;
use Leporello\Schema\Template;
use Leporello\Schema\When;

/**
 * The entries `get_page` lists for one Page, collected Field by Field from the Schema dump. Values come
 * from the Page as stored; only rich text changes form, to Markdown. A rich text value Markdown cannot
 * hold, which `check` reports, is shown as stored.
 *
 * @phpstan-type Entry array{path: string, label: string, type: string, rules: string, value: mixed, translations?: \stdClass}
 * @phpstan-type SectionEntry array{path: string, id: string, type: string, label: string, variant: string, tone: ?string, hidden: bool, variants: list<array{name: string, label: string}>, tones: list<array{name: string, label: string}>}
 */
final class PageFields
{
    /** @var list<Entry> */
    public array $fields = [];

    /** @var list<SectionEntry> */
    public array $sections = [];

    private readonly FieldRules $rules;

    /**
     * @param array<string, array<string, 'current'|'stale'|'missing'>> $states each Translation's state, by language and path
     * @param array<mixed> $dump the Schema dump, decoded to arrays
     * @param bool $forVisitors leaves out what no visitor sees: hidden Sections, and Fields that another Field's value hides (When)
     */
    public function __construct(
        private readonly Page $page,
        private readonly array $states,
        private readonly array $dump,
        private readonly bool $forVisitors = false,
    ) {
        $this->rules = new FieldRules($dump);
    }

    /** Adds every Field of the Page's Template. */
    public function addAll(): void
    {
        $template = self::map($this->page->id === Page::SITE ? $this->dump[Template::SITE] ?? null : self::map($this->dump['templates'] ?? null)[$this->page->template] ?? null);
        foreach ($this->seen($template['fields'] ?? null, (object) $this->page->fields()) as $field) {
            $name = self::text($field['name'] ?? null);
            $this->entry($field, $name, $this->page->field($name));
        }
    }

    /** @param array<mixed> $field */
    private function entry(array $field, string $path, mixed $value): void
    {
        $type = self::text($field['type'] ?? null);
        $entry = ['path' => $path, 'label' => self::text($field['label'] ?? null), 'type' => $type, 'rules' => $this->rules->sentence($field)];
        if ($type === 'sections') {
            $sections = array_values(array_filter(self::objects($value), fn (\stdClass $section): bool => !$this->forVisitors || ($section->hidden ?? false) !== true));
            $this->fields[] = $entry + ['value' => $value === null ? null : array_column($sections, 'id')];
            foreach ($sections as $section) {
                $this->section($section, $path);
            }

            return;
        }
        $this->fields[] = $entry + ['value' => $this->shown($field, $value)] + (($field['translatable'] ?? false) === true ? ['translations' => $this->translations($field, $path)] : []);
        if ($type === 'list') {
            foreach (self::objects($value) as $item) {
                foreach ($this->seen($field['fields'] ?? null, self::fieldsOf($item)) as $inner) {
                    $name = self::text($inner['name'] ?? null);
                    if (($inner['translatable'] ?? false) === true) {
                        $this->entry($inner, $path . '/' . self::text($item->id) . "/$name", self::fieldsOf($item)->{$name} ?? null);
                    }
                }
            }
        }
    }

    private function section(\stdClass $section, string $field): void
    {
        $name = self::text($section->type ?? null);
        $type = self::map(self::map($this->dump['sectionTypes'] ?? null)[$name] ?? null);
        $toneLabels = self::map($this->dump['tones'] ?? null);
        $variants = [];
        foreach (self::map($type['variants'] ?? null) as $variant => $label) {
            $variants[] = ['name' => (string) $variant, 'label' => self::text($label)];
        }
        $tones = [];
        foreach (is_array($type['tones'] ?? null) ? $type['tones'] : [] as $tone) {
            $tone = self::text($tone);
            $tones[] = ['name' => $tone, 'label' => self::text(self::map($toneLabels[$tone] ?? null)['label'] ?? null)];
        }
        $path = $field . '/' . self::text($section->id);
        $this->sections[] = [
            'path' => $path,
            'id' => self::text($section->id),
            'type' => $name,
            'label' => self::text($type['label'] ?? null),
            'variant' => self::text($section->variant ?? null),
            'tone' => $tones === [] ? null : self::text($section->tone ?? null),
            'hidden' => ($section->hidden ?? false) === true,
            'variants' => $variants,
            'tones' => $tones,
        ];
        foreach ($this->seen($type['fields'] ?? null, self::fieldsOf($section)) as $inner) {
            $name = self::text($inner['name'] ?? null);
            $this->entry($inner, "$path/$name", self::fieldsOf($section)->{$name} ?? null);
        }
    }

    /**
     * Each translation language's Translation at $path and its state. A Field with no source value has nothing to translate.
     *
     * @param array<mixed> $field
     */
    private function translations(array $field, string $path): \stdClass
    {
        $translations = new \stdClass();
        foreach ($this->states as $lang => $byPath) {
            $state = $byPath[$path] ?? null;
            if ($state === null) {
                continue;
            }
            $translation = $this->page->translation($lang, $path);
            $translations->{$lang} = ['state' => $state] + ($translation instanceof \stdClass ? ['value' => $this->shown($field, $translation->value ?? null)] : []);
        }

        return $translations;
    }

    /**
     * A value as the Assistant reads it: rich text as Markdown, also inside list items.
     *
     * @param array<mixed> $field
     */
    private function shown(array $field, mixed $value): mixed
    {
        $type = $field['type'] ?? null;
        if ($type === 'richtext' && $value instanceof \stdClass) {
            try {
                return Markdown::fromDocument($value);
            } catch (ContentError) {
                return $value;
            }
        }
        if ($type !== 'list' || !is_array($value)) {
            return $value;
        }

        return array_map(function (mixed $item) use ($field): mixed {
            if (!$item instanceof \stdClass || !($item->fields ?? null) instanceof \stdClass) {
                return $item;
            }
            $shown = clone $item;
            $shown->fields = clone $item->fields;
            $seen = $this->seen($field['fields'] ?? null, $item->fields);
            foreach (self::entries($field['fields'] ?? null) as $inner) {
                $name = self::text($inner['name'] ?? null);
                if (!in_array($inner, $seen, true)) {
                    unset($shown->fields->{$name});
                } elseif (property_exists($shown->fields, $name)) {
                    $shown->fields->{$name} = $this->shown($inner, $shown->fields->{$name});
                }
            }

            return $shown;
        }, $value);
    }

    /** @return list<array<mixed>> the Fields of $fields to tell of, where they hold $values */
    private function seen(mixed $fields, \stdClass $values): array
    {
        $fields = self::entries($fields);
        $hidden = $this->forVisitors ? When::hidden(array_column($fields, null, 'name'), $values) : [];

        return array_values(array_filter($fields, static fn (array $field): bool => !isset($hidden[self::text($field['name'] ?? null)])));
    }

    /** @return list<\stdClass> the Sections or list items in a value, each with an ID */
    private static function objects(mixed $value): array
    {
        return array_values(array_filter(is_array($value) ? $value : [], static fn (mixed $item): bool => $item instanceof \stdClass && is_string($item->id ?? null)));
    }

    private static function fieldsOf(\stdClass $item): \stdClass
    {
        return ($item->fields ?? null) instanceof \stdClass ? $item->fields : new \stdClass();
    }

    /** @return list<array<mixed>> the objects in a list from the dump */
    public static function entries(mixed $list): array
    {
        return array_values(array_map(self::map(...), array_filter(is_array($list) ? $list : [], is_array(...))));
    }

    /** @return array<mixed> */
    private static function map(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    /** A string from the dump or the Page, or '' when it holds something else. */
    public static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
