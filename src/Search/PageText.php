<?php

declare(strict_types=1);

namespace Leporello\Search;

use Leporello\Content\Ids;
use Leporello\Content\Page;
use Leporello\Media\MediaFile;
use Leporello\Render\Values;
use Leporello\Schema\Link;
use Leporello\Schema\When;

/**
 * The text a visitor reads on a Page, Field by Field as its type says: plain text and rich text,
 * also inside list items, visible Sections and Embeds. IDs, references, links, dates, times,
 * numbers, toggles, options, phone numbers, email addresses, custom values, hidden Sections and
 * hidden Fields hold none of it. A Field or Template marked `search: false` is left out, and so is the Template's
 * own fixed text, which every Page of it repeats.
 *
 * Each value is read in the language asked for, as the Renderer reads it: its Translation at its
 * full path, or the source value without one.
 *
 * A PDF, a sound file and a film have text too: their title, their caption and what was read from the
 * PDF. They are searched while a searched Page holds them in a file Field, or links them in a link Field
 * or in rich text, the same rule that keeps drafts, unlisted Pages and hidden Sections out.
 *
 * For the team (`$forTeam`) nothing is left out that someone typed: what `search: false` keeps from visitors,
 * hidden Sections, phone numbers and email addresses are there too.
 *
 * A line is its text with the path of the Field that holds it before it, and after it the path it is edited at, its kind
 * and its own Field's path. One of the kind `file` has a media ID for its text, and one of a rich text lies below its Field.
 *
 * @phpstan-type Line array{string, string, string, 'text'|'value'|'name'|'file', string}
 */
final readonly class PageText
{
    /** @param array<mixed> $dump the Schema dump, decoded to arrays */
    public function __construct(private array $dump, private bool $forTeam = false) {}

    /**
     * @param ?string $translation the language, unless it is the source language
     * @return array{string, string, list<string>}|null the title, the rest of the text, one paragraph
     *     or value per line, and the media IDs the text links to; null for a Page of a Template that
     *     is not searched
     */
    public function of(Page $page, ?string $translation): ?array
    {
        $read = $this->read($page, $translation);

        return $read === null ? null : [$read[0], implode("\n", array_column($read[1], 1)), array_values(array_unique($read[2]))];
    }

    /**
     * A media file's text by what holds it: its title and caption Fields, and `$text`, which was read
     * from a PDF, since that is not a Field.
     *
     * @param ?string $translation the language, unless it is the source language
     * @param ?string $text what was read from the PDF, null for any other file and when it could not be read
     * @return array<string, string>
     */
    public static function file(MediaFile $file, ?string $translation, ?string $text): array
    {
        $fields = [];
        foreach (['title', 'caption'] as $name) {
            $translated = $translation === null ? null : $file->translation($translation, $name);
            $value = $translated instanceof \stdClass && property_exists($translated, 'value') ? $translated->value : $file->field($name);
            if (is_string($value)) {
                $fields[$name] = $value;
            }
        }

        return $fields + ($text === null || $text === '' ? [] : ['$text' => rtrim($text, "\n")]);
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

    /**
     * The same text by the Field a person edits it in: a list item's at the path through the item, and an Embed's
     * at the rich text that holds it.
     *
     * @return array<string, string> each Field's text by path, one paragraph or value per line
     */
    public function inputs(Page $page, ?string $translation): array
    {
        [$title, $lines] = $this->read($page, $translation) ?? ['', []];
        $inputs = $title === '' ? [] : ['title' => $title];
        foreach ($lines as [, $line, $path]) {
            $inputs[$path] = isset($inputs[$path]) ? "$inputs[$path]\n$line" : $line;
        }

        return $inputs;
    }

    /**
     * Each line by itself, in the Page's order, at the path a person edits it at, and what it is: the name of an entry that
     * has a phone number or an email address, any other text, or, only here, the value of a date, a time or a number with its unit.
     *
     * @return list<array{path: string, text: string, kind: 'text'|'value'|'name'}>
     */
    public function lines(Page $page, ?string $translation): array
    {
        [$title, $lines] = $this->read($page, $translation, values: true) ?? ['', []];
        $all = $title === '' ? [] : [['path' => 'title', 'text' => $title, 'kind' => 'text']];
        foreach ($lines as [, $text, $path, $kind]) {
            if ($kind !== 'file') {
                $all[] = ['path' => $path, 'text' => $text, 'kind' => $kind];
            }
        }

        return $all;
    }

    /**
     * What the Page says beside a file, in the entry, the Section or the Embed that shows or links it, such as the
     * line below a form. A rich text around it is no word about the file.
     *
     * @return list<array{field: string, text: string}> each with the Field its first text is edited in
     */
    public function beside(Page $page, string $media): array
    {
        $lines = $this->read($page, null, values: true)[1] ?? [];
        $says = [];
        foreach ($lines as [, $id, , $kind, $path]) {
            $texts = $kind !== 'file' || $id !== $media || !str_contains($path, '/') ? [] : array_filter($lines, static fn (array $line): bool => in_array($line[3], ['text', 'name'], true) && dirname($line[4]) === dirname($path) && trim($line[1]) !== '');
            if ($texts !== []) {
                $says[] = ['field' => $texts[array_key_first($texts)][2], 'text' => implode(' · ', array_map(static fn (array $line): string => (string) preg_replace('/\s*\n\s*/u', ', ', trim($line[1])), $texts))];
            }
        }

        return array_values(array_unique($says, SORT_REGULAR));
    }

    /**
     * @return array{string, list<Line>, list<string>}|null the title, each line, and the media IDs linked to
     */
    private function read(Page $page, ?string $translation, bool $values = false): ?array
    {
        $template = $page->id === Page::SITE ? $this->dump['site'] ?? null : $this->entry('templates', $page->template);
        if (!is_array($template) || !$this->isSearched($template)) {
            return null;
        }
        $title = '';
        $lines = [];
        $media = [];
        foreach (self::shown(Values::fields($template), (object) $page->fields()) as $name => $field) {
            [$value, $inside] = self::value($page, $translation, $name, $field, $page->field($name));
            if ($name === 'title' && $this->isSearched($field)) {
                $title = is_string($value) ? $value : '';
            } else {
                $this->collect($field, $name, $name, self::input($name, $translation, $inside), $value, $page, $inside, $lines, $media);
            }
        }

        return [$title, $values ? $lines : array_values(array_filter($lines, static fn (array $line): bool => !in_array($line[3], ['value', 'file'], true))), $media];
    }

    /**
     * @param array<mixed> $field the Field's entry in the dump
     * @param string $owner the path of the Field that holds the text, as `get_page` lists it
     * @param string $input the path of the Field the text is edited in
     * @param list<Line> $lines
     * @param list<string> $media
     */
    private function collect(array $field, string $path, string $owner, string $input, mixed $value, Page $page, ?string $translation, array &$lines, array &$media): void
    {
        if (!$this->isSearched($field)) {
            return;
        }
        match ($field['type'] ?? null) {
            'text' => is_string($value) ? $lines[] = [$owner, $value, $input, isset($field['names']) ? 'name' : 'text', $path] : null,
            'date', 'time' => is_string($value) ? $lines[] = [$owner, $value, $input, 'value', $path] : null,
            'number' => (is_int($value) || is_float($value)) && is_string($field['unit'] ?? null) ? $lines[] = [$owner, number_format($value, 2, ',', '') . " $field[unit]", $input, 'value', $path] : null,
            'tel', 'email' => $this->forTeam && is_string($value) ? $lines[] = [$owner, $value, $input, 'text', $path] : null,
            'image' => is_string($value) ? $lines[] = [$owner, $value, $input, 'file', $path] : null,
            'link', 'file' => self::link($value, $media, $lines, [$owner, $input, $path]),
            'richtext' => $value instanceof \stdClass && is_array($value->content ?? null) ? $this->richText($value->content, $path, $owner, $input, $page, $translation, $lines, $media) : null,
            'list' => is_array($value) ? $this->inside($value, 'it', Values::fields($field), $path, $owner, $input, $page, $translation, $lines, $media) : null,
            'sections' => is_array($value) ? $this->sections($value, $field, $path, $page, $translation, $lines, $media) : null,
            default => null,
        };
    }

    /**
     * @param list<string> $media
     * @param list<Line> $lines
     * @param ?array{string, string, string} $at the paths of the Field it is the value of, null for a link in a rich text
     */
    private static function link(mixed $href, array &$media, array &$lines = [], ?array $at = null): void
    {
        $reference = is_string($href) ? Link::reference($href) : null;
        if ($reference !== null && Ids::isMedia($reference[0])) {
            $media[] = $reference[0];
            if ($at !== null) {
                $lines[] = [$at[0], $reference[0], $at[1], 'file', $at[2]];
            }
        }
    }

    /**
     * @param array<mixed> $sections
     * @param array<mixed> $field
     * @param list<Line> $lines
     * @param list<string> $media
     */
    private function sections(array $sections, array $field, string $path, Page $page, ?string $translation, array &$lines, array &$media): void
    {
        $allow = is_array($field['allow'] ?? null) ? $field['allow'] : [];
        foreach ($sections as $section) {
            $type = $section instanceof \stdClass ? $section->type ?? null : null;
            $entry = is_string($type) && in_array($type, $allow, true) ? $this->entry('sectionTypes', $type) : null;
            if ($entry !== null && ($this->forTeam || ($section->hidden ?? false) !== true)) {
                $this->inside([$section], 'se', Values::fields($entry), $path, $path, $path, $page, $translation, $lines, $media);
            }
        }
    }

    /**
     * The Fields of each Section, list item or Embed, at its ID's path.
     *
     * @param array<mixed> $objects
     * @param array<string, array<mixed>> $fields
     * @param string $owner the path of the Field that holds the objects, as `get_page` lists it
     * @param string $input the path the objects are edited at
     * @param list<Line> $lines
     * @param list<string> $media
     */
    private function inside(array $objects, string $prefix, array $fields, string $path, string $owner, string $input, Page $page, ?string $translation, array &$lines, array &$media): void
    {
        // What has a phone number or an email address is someone, or a place, and the first text says who.
        $types = array_map(static fn (array $field): mixed => $field['type'] ?? null, $fields);
        $named = array_search('text', $types, true);
        if ($named !== false && (in_array('tel', $types, true) || in_array('email', $types, true))) {
            $fields[$named]['names'] = true;
        }
        foreach ($objects as $object) {
            $id = $object instanceof \stdClass ? $object->id ?? null : null;
            $values = $object instanceof \stdClass ? $object->fields ?? null : null;
            if (!is_string($id) || !Ids::is($prefix, $id) || !$values instanceof \stdClass) {
                continue;
            }
            foreach (self::shown($fields, $values) as $name => $field) {
                $at = "$path/$id/$name";
                $own = $prefix === 'se' || ($prefix === 'it' && ($field['translatable'] ?? false) === true) ? $at : $owner;
                [$value, $inside] = self::value($page, $translation, $at, $field, $values->{$name} ?? null);
                $edited = $prefix === 'em' ? $input : self::input("$input/$id/$name", $translation, $inside);
                $this->collect($field, $at, $own, $edited, $value, $page, $inside, $lines, $media);
            }
        }
    }

    /**
     * Each paragraph, heading or list item of rich text as one line: the text of its text nodes run
     * together, as a mark may split a word. An Embed's Fields sit at the rich text's path and the Embed's ID.
     *
     * @param array<mixed> $nodes
     * @param list<Line> $lines
     * @param list<string> $media
     */
    private function richText(array $nodes, string $path, string $owner, string $input, Page $page, ?string $translation, array &$lines, array &$media): void
    {
        $line = '';
        $flush = static function () use (&$line, &$lines, $path, $owner, $input): void {
            if (trim($line) !== '') {
                $lines[] = [$owner, $line, $input, 'text', "$path/"];
            }
            $line = '';
        };
        foreach ($nodes as $node) {
            if (!$node instanceof \stdClass) {
                continue;
            }
            if (($node->type ?? null) === 'text') {
                $line .= is_string($node->text ?? null) ? $node->text : '';
                foreach (is_array($node->marks ?? null) ? $node->marks : [] as $mark) {
                    $attrs = $mark instanceof \stdClass && ($mark->type ?? null) === 'link' ? $mark->attrs ?? null : null;
                    self::link($attrs instanceof \stdClass ? $attrs->href ?? null : null, $media);
                }
                continue;
            }
            $flush();
            $attrs = $node->attrs ?? null;
            $embed = ($node->type ?? null) === 'embed' && $attrs instanceof \stdClass && is_string($attrs->type ?? null) ? $this->entry('embeds', $attrs->type) : null;
            if ($embed !== null) {
                $this->inside([$attrs], 'em', Values::fields($embed), $path, $owner, $input, $page, $translation, $lines, $media);
            } elseif (is_array($node->content ?? null)) {
                $this->richText($node->content, $path, $owner, $input, $page, $translation, $lines, $media);
            }
        }
        $flush();
    }

    /**
     * The Fields visitors see, without those another Field's value hides.
     *
     * @param array<string, array<mixed>> $fields
     * @return array<string, array<mixed>>
     */
    private static function shown(array $fields, \stdClass $values): array
    {
        return array_diff_key($fields, When::hidden($fields, $values));
    }

    /**
     * A Field's value, and the language what it holds is read in: null inside a list of the language's own,
     * where nothing has a Translation.
     *
     * @param array<mixed> $field the Field's entry in the dump
     * @return array{mixed, ?string}
     */
    private static function value(Page $page, ?string $translation, string $path, array $field, mixed $stored): array
    {
        $isList = ($field['type'] ?? null) === 'list';
        $translated = $translation === null || ($isList && ($field['translatable'] ?? false) !== true) ? null : $page->translation($translation, $path);

        return $translated instanceof \stdClass && property_exists($translated, 'value') ? [$translated->value, $isList ? null : $translation] : [$stored, $translation];
    }

    /** Where the panel edits the Field at $path: a list of the language's own has a step of its own there (FieldPath.ts). */
    private static function input(string $path, ?string $translation, ?string $inside): string
    {
        return $translation !== null && $inside === null ? "$path/\$own" : $path;
    }

    /** @param array<mixed> $entry a Template's or Field's entry in the dump */
    private function isSearched(array $entry): bool
    {
        return $this->forTeam || ($entry['search'] ?? true) !== false;
    }

    /** @return array<mixed>|null a Template's, Section type's or Embed's entry in the dump */
    private function entry(string $kind, string $name): ?array
    {
        $entries = $this->dump[$kind] ?? null;
        $entry = is_array($entries) ? $entries[$name] ?? null : null;

        return is_array($entry) ? $entry : null;
    }
}
