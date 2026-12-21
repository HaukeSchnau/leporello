<?php

declare(strict_types=1);

namespace Leporello\Search;

use Leporello\Content\Ids;
use Leporello\Content\Page;
use Leporello\Render\Values;

/**
 * The text a visitor reads on a Page, Field by Field as its type says: plain text and rich text,
 * also inside list items, visible Sections and Embeds. IDs, references, links, dates, times,
 * numbers, toggles, options, phone numbers, email addresses, custom values and hidden Sections
 * hold none of it. A Field or Template marked `search: false` is left out, and so is the Template's
 * own fixed text, which every Page of it repeats.
 *
 * Each value is read in the language asked for, as the Renderer reads it: its Translation at its
 * full path, or the source value without one.
 */
final readonly class PageText
{
    /** @param array<mixed> $dump the Schema dump, decoded to arrays */
    public function __construct(private array $dump) {}

    /**
     * @param ?string $translation the language, unless it is the source language
     * @return array{string, string}|null the title and the rest of the text, one paragraph or value per line;
     *     null for a Page of a Template that is not searched
     */
    public function of(Page $page, ?string $translation): ?array
    {
        $read = $this->read($page, $translation);

        return $read === null ? null : [$read[0], implode("\n", array_column($read[1], 1))];
    }

    /**
     * The same text by the Field that holds it, as `get_page` lists Fields: a Section's Field at its
     * own path, an Embed's text in its rich text, and a list item's text in the list unless it is
     * translatable, which gives it a path of its own.
     *
     * @return array<string, string> each Field's text by path, one paragraph or value per line, in
     *     the Template's order; empty for a Page of a Template that is not searched
     */
    public function fields(Page $page, ?string $translation): array
    {
        [$title, $lines] = $this->read($page, $translation) ?? ['', []];
        $fields = $title === '' ? [] : ['title' => $title];
        foreach ($lines as [$path, $line]) {
            $fields[$path] = isset($fields[$path]) ? "$fields[$path]\n$line" : $line;
        }

        return $fields;
    }

    /** @return array{string, list<array{string, string}>}|null the title, and each line with the path of the Field that holds it */
    private function read(Page $page, ?string $translation): ?array
    {
        $template = $this->entry('templates', $page->template);
        if ($template === null || ($template['search'] ?? true) === false) {
            return null;
        }
        $title = '';
        $lines = [];
        foreach (Values::fields($template) as $name => $field) {
            $value = self::value($page, $translation, $name, $page->field($name));
            if ($name === 'title' && ($field['search'] ?? true) !== false) {
                $title = is_string($value) ? $value : '';
            } else {
                $this->collect($field, $name, $name, $value, $page, $translation, $lines);
            }
        }

        return [$title, $lines];
    }

    /**
     * @param array<mixed> $field the Field's entry in the dump
     * @param string $owner the path of the Field that holds the text, as `get_page` lists it
     * @param list<array{string, string}> $lines
     */
    private function collect(array $field, string $path, string $owner, mixed $value, Page $page, ?string $translation, array &$lines): void
    {
        if (($field['search'] ?? true) === false) {
            return;
        }
        match ($field['type'] ?? null) {
            'text' => is_string($value) ? $lines[] = [$owner, $value] : null,
            'richtext' => $value instanceof \stdClass && is_array($value->content ?? null) ? $this->richText($value->content, $path, $owner, $page, $translation, $lines) : null,
            'list' => is_array($value) ? $this->inside($value, 'it', Values::fields($field), $path, $owner, $page, $translation, $lines) : null,
            'sections' => is_array($value) ? $this->sections($value, $field, $path, $page, $translation, $lines) : null,
            default => null,
        };
    }

    /**
     * @param array<mixed> $sections
     * @param array<mixed> $field
     * @param list<array{string, string}> $lines
     */
    private function sections(array $sections, array $field, string $path, Page $page, ?string $translation, array &$lines): void
    {
        $allow = is_array($field['allow'] ?? null) ? $field['allow'] : [];
        foreach ($sections as $section) {
            $type = $section instanceof \stdClass ? $section->type ?? null : null;
            $entry = is_string($type) && in_array($type, $allow, true) ? $this->entry('sectionTypes', $type) : null;
            if ($entry !== null && ($section->hidden ?? false) !== true) {
                $this->inside([$section], 'se', Values::fields($entry), $path, $path, $page, $translation, $lines);
            }
        }
    }

    /**
     * The Fields of each Section, list item or Embed, at its ID's path.
     *
     * @param array<mixed> $objects
     * @param array<string, array<mixed>> $fields
     * @param string $owner the path of the Field that holds the objects, as `get_page` lists it
     * @param list<array{string, string}> $lines
     */
    private function inside(array $objects, string $prefix, array $fields, string $path, string $owner, Page $page, ?string $translation, array &$lines): void
    {
        foreach ($objects as $object) {
            $id = $object instanceof \stdClass ? $object->id ?? null : null;
            $values = $object instanceof \stdClass ? $object->fields ?? null : null;
            if (!is_string($id) || !Ids::is($prefix, $id) || !$values instanceof \stdClass) {
                continue;
            }
            foreach ($fields as $name => $field) {
                $at = "$path/$id/$name";
                $own = $prefix === 'se' || ($prefix === 'it' && ($field['translatable'] ?? false) === true) ? $at : $owner;
                $this->collect($field, $at, $own, self::value($page, $translation, $at, $values->{$name} ?? null), $page, $translation, $lines);
            }
        }
    }

    /**
     * Each paragraph, heading or list item of rich text as one line: the text of its text nodes run
     * together, as a mark may split a word. An Embed's Fields sit at the rich text's path and the Embed's ID.
     *
     * @param array<mixed> $nodes
     * @param list<array{string, string}> $lines
     */
    private function richText(array $nodes, string $path, string $owner, Page $page, ?string $translation, array &$lines): void
    {
        $line = '';
        $flush = static function () use (&$line, &$lines, $owner): void {
            if (trim($line) !== '') {
                $lines[] = [$owner, $line];
            }
            $line = '';
        };
        foreach ($nodes as $node) {
            if (!$node instanceof \stdClass) {
                continue;
            }
            if (($node->type ?? null) === 'text') {
                $line .= is_string($node->text ?? null) ? $node->text : '';
                continue;
            }
            $flush();
            $attrs = $node->attrs ?? null;
            $embed = ($node->type ?? null) === 'embed' && $attrs instanceof \stdClass && is_string($attrs->type ?? null) ? $this->entry('embeds', $attrs->type) : null;
            if ($embed !== null) {
                $this->inside([$attrs], 'em', Values::fields($embed), $path, $owner, $page, $translation, $lines);
            } elseif (is_array($node->content ?? null)) {
                $this->richText($node->content, $path, $owner, $page, $translation, $lines);
            }
        }
        $flush();
    }

    private static function value(Page $page, ?string $translation, string $path, mixed $stored): mixed
    {
        $translated = $translation === null ? null : $page->translation($translation, $path);

        return $translated instanceof \stdClass && property_exists($translated, 'value') ? $translated->value : $stored;
    }

    /** @return array<mixed>|null a Template's, Section type's or Embed's entry in the dump */
    private function entry(string $kind, string $name): ?array
    {
        $entries = $this->dump[$kind] ?? null;
        $entry = is_array($entries) ? $entries[$name] ?? null : null;

        return is_array($entry) ? $entry : null;
    }
}
