<?php

declare(strict_types=1);

namespace Leporello\Mcp;

use Leporello\Media\Upload;
use Leporello\Schema\FieldType;

/**
 * What an Assistant needs to write a valid value for a Field, read from its entry in the Schema dump:
 * a sentence for `get_page`, and the JSON Schema of the value as MCP carries it for `get_schema`.
 * Over MCP rich text is Markdown, so its schema is a string.
 *
 * The dump is decoded to arrays: a Field entry is `{name, type, label, help?, required?, translatable?, …rules}`.
 */
final readonly class FieldRules
{
    private const string ULID = '[0-9A-HJKMNP-TV-Z]{26}';
    private const array HEX = ['type' => 'string', 'pattern' => '^#[0-9A-Fa-f]{6}$'];

    /** @param array<mixed> $dump the whole Schema dump, for Section types and custom Field types */
    public function __construct(private array $dump) {}

    /** @param array<mixed> $field */
    public function sentence(array $field): string
    {
        $type = self::text($field['type'] ?? null);
        $parts = match ($type) {
            'text' => ['text', ...self::maxLength($field, 'characters'), ($field['multiline'] ?? false) === true ? 'may hold line breaks' : 'one line'],
            'richtext' => [$this->markdown($field), ...self::maxLength($field, 'characters of text')],
            'image' => ['image: a media ID, md_…', ...(isset($field['describedBy']) ? ['its alt text is the field ' . self::text($field['describedBy']) . ' beside it'] : [])],
            'file' => ['file: a media ID, md_…' . (isset($field['types']) ? ', of ' . implode(' or ', array_map(static fn (mixed $kind): string => Upload::KINDS[self::text($kind)] ?? '', self::list($field['types']))) : '')],
            'pages' => ['ordered list of distinct Page IDs (pg_…)'
                . (isset($field['of']) ? ' of ' . implode(' or ', array_map(self::text(...), self::list($field['of']))) : '')
                . (is_int($field['max'] ?? null) ? ", at most {$field['max']}" : '')],
            'link' => [($field['website'] ?? false) === true ? 'link to another website: an https or http URL' : 'link: an https, http, mailto or tel URL, or a page or media ID (pg_…, md_…) with an optional #fragment; pg_…#se_… leads to that Section'],
            'date' => [match ($field['withTime'] ?? false) {
                true => 'date and time as YYYY-MM-DDTHH:MM',
                'optional' => 'date as YYYY-MM-DD, or with a time as YYYY-MM-DDTHH:MM',
                default => 'date as YYYY-MM-DD',
            }],
            'time' => ['time as HH:MM'],
            'number' => [is_int($field['decimals'] ?? null) ? "number with at most {$field['decimals']} decimals" : 'whole number', ...(is_string($field['unit'] ?? null) ? ["in {$field['unit']}"] : [])],
            'select' => [(($field['multiple'] ?? false) === true ? 'a list of any of ' : 'one of ') . self::options($field)],
            'colour' => [implode(', or ', [...(isset($field['options']) ? ['one of the colours ' . self::options($field)] : []), ...(($field['free'] ?? false) === true ? ['a colour as #rrggbb'] : [])])],
            'toggle' => ['true or false'],
            'tel' => ['phone number'],
            'email' => ['email address'],
            'list' => ['list of items {id, fields: {' . implode(', ', array_map(static fn (array $item): string => self::text($item['name'] ?? null), self::entries($field['fields'] ?? null))) . '}}, set as one value; keep each item\'s id, and leave it out for a new item'],
            'sections' => ['sections of the types ' . implode(', ', array_map(self::text(...), self::list($field['allow'] ?? null)))],
            default => ["$type: JSON that get_schema describes"],
        };
        if (($field['required'] ?? false) === true) {
            $parts[] = 'required';
        }
        $when = self::entry($field['when'] ?? null);
        if ($when !== []) {
            $parts[] = 'shown and settable only while ' . self::text($when['field'] ?? null) . ' is ' . (isset($when['filled']) ? 'filled' : implode(' or ', array_map(static fn (mixed $value): string => is_bool($value) ? ($value ? 'true' : 'false') : self::text($value), self::list($when['is'] ?? null))));
        }
        if (is_string($field['after'] ?? null)) {
            $parts[] = "the end of what {$field['after']} begins, and never before it";
        }
        if (($field['translatable'] ?? false) === true) {
            $parts[] = $type === 'list' ? 'translatable as a whole: with lang, the value is the list of that language, which may hold other items in another order; without one, that language shows this list' : 'translatable';
        }
        $help = $field['help'] ?? null;

        return implode(', ', $parts) . (is_string($help) ? ". $help" : '');
    }

    /**
     * The JSON Schema of the Field's value over MCP. An optional Field may also be null, and so may one that
     * shows only at some values of another.
     *
     * @param array<mixed> $field
     * @return array<mixed>
     */
    public function schema(array $field): array
    {
        $string = ['type' => 'string', 'minLength' => 1];
        $type = self::text($field['type'] ?? null);
        $schema = match ($type) {
            'text' => $string
                + (is_int($field['maxLength'] ?? null) ? ['maxLength' => $field['maxLength']] : [])
                + (($field['multiline'] ?? false) === true ? [] : ['pattern' => '^[^\r\n]*$']),
            'richtext', 'link' => $string,
            'pages' => ['type' => 'array', 'minItems' => 1, 'uniqueItems' => true, 'items' => ['type' => 'string', 'pattern' => '^pg_' . self::ULID . '$']]
                + (isset($field['max']) ? ['maxItems' => $field['max']] : []),
            'image', 'file' => ['type' => 'string', 'pattern' => '^md_' . self::ULID . '$'],
            'date' => ['type' => 'string', 'pattern' => '^\d{4}-\d{2}-\d{2}' . match ($field['withTime'] ?? false) {
                true => 'T([01]\d|2[0-3]):[0-5]\d',
                'optional' => '(T([01]\d|2[0-3]):[0-5]\d)?',
                default => '',
            } . '$'],
            'time' => ['type' => 'string', 'pattern' => '^([01]\d|2[0-3]):[0-5]\d$'],
            'number' => ['type' => is_int($field['decimals'] ?? null) ? 'number' : 'integer'],
            'select' => ($field['multiple'] ?? false) === true ? ['type' => 'array', 'minItems' => 1, 'uniqueItems' => true, 'items' => self::enum($field)] : self::enum($field),
            'colour' => match (true) {
                !isset($field['options']) => self::HEX,
                ($field['free'] ?? false) === true => ['anyOf' => [self::enum($field), self::HEX]],
                default => self::enum($field),
            },
            'toggle' => ['type' => 'boolean'],
            'tel' => ['type' => 'string', 'pattern' => '^\+?[0-9 ()/-]{3,30}$'],
            'email' => ['type' => 'string', 'format' => 'email'],
            'list' => ['type' => 'array', 'minItems' => 1, 'items' => JsonSchema::object([
                'id' => ['type' => 'string', 'pattern' => '^it_' . self::ULID . '$'],
                'fields' => $this->fields(self::entries($field['fields'] ?? null)),
            ], optional: ['id'])],
            'sections' => ['type' => 'array', 'minItems' => 1, 'items' => ['oneOf' => array_map($this->section(...), array_map(self::text(...), self::list($field['allow'] ?? null)))]],
            default => FieldType::isCore($type) ? [] : self::entry($this->named('fieldTypes', $type)['shape'] ?? null),
        };
        $described = ['title' => self::text($field['label'] ?? null), 'description' => $this->sentence($field)];

        return ($field['required'] ?? false) === true && !isset($field['when']) ? $described + $schema : $described + JsonSchema::nullable($schema);
    }

    /**
     * An object with a key for each Field.
     *
     * @param list<array<mixed>> $fields
     * @return array<string, mixed>
     */
    public function fields(array $fields): array
    {
        $properties = [];
        foreach ($fields as $field) {
            $properties[self::text($field['name'] ?? null)] = $this->schema($field);
        }

        return ['type' => 'object', 'properties' => (object) $properties, 'required' => array_keys($properties), 'additionalProperties' => false];
    }

    /**
     * A Section of a type from the Kit: its ID (left out for a new one), type, Variant, Tone, whether it is hidden, and its Fields.
     *
     * @return array<string, mixed>
     */
    public function section(string $name): array
    {
        $type = $this->named('sectionTypes', $name);

        return ['title' => self::text($type['label'] ?? null)] + JsonSchema::object([
            'id' => ['type' => 'string', 'pattern' => '^se_' . self::ULID . '$'],
            'type' => ['const' => $name],
            'variant' => ['type' => 'string', 'enum' => array_map('strval', array_keys(self::entry($type['variants'] ?? null)))],
            'tone' => self::list($type['tones'] ?? null) === [] ? ['type' => 'null', 'description' => 'It takes the tone of its page.'] : ['type' => 'string', 'enum' => array_map(self::text(...), self::list($type['tones'] ?? null))],
            'hidden' => ['const' => true],
            'fields' => $this->fields(self::entries($type['fields'] ?? null)),
        ], optional: ['id', 'hidden']);
    }

    /**
     * The Markdown a rich text Field takes, from its allowed nodes, marks and Embeds.
     *
     * @param array<mixed> $field
     */
    private function markdown(array $field): string
    {
        $nodes = array_map(self::text(...), self::list($field['nodes'] ?? null));
        $levels = array_map(static fn (mixed $level): string => is_int($level) ? str_repeat('#', $level) : '', self::list($field['headingLevels'] ?? null));
        $blocks = array_map(static fn (string $node): string => match ($node) {
            'paragraph' => 'paragraphs',
            'heading' => implode(' ', $levels) . ' headings',
            'bulletList' => '"- " lists',
            'orderedList' => '"1. " lists',
            default => $node,
        }, $nodes);
        $marks = array_map(static fn (mixed $mark): string => match ($mark) {
            'bold' => '**bold**',
            'italic' => '*italic*',
            default => '[links](url)',
        }, self::list($field['marks'] ?? null));
        $embeds = array_map(self::text(...), self::list($field['embeds'] ?? null));

        return 'rich text as Markdown with ' . implode(', ', $blocks)
            . ($marks === [] ? '' : '; ' . implode(', ', $marks))
            . ($embeds === [] ? '' : '; the Embeds ' . implode(', ', $embeds) . ' as ```embed blocks of JSON {"type", "id", "fields"}')
            . '; write \\ before a literal * [ ] or \\';
    }

    /** @return array<mixed> the dump's entry of a kind, such as a Section type, by name */
    private function named(string $kind, string $name): array
    {
        return self::entry(self::entry($this->dump[$kind] ?? null)[$name] ?? null);
    }

    /** @param array<mixed> $field */
    private static function options(array $field): string
    {
        return implode(', ', array_map(static fn (array $option): string => self::text($option['value'] ?? null) . ' (' . self::text($option['label'] ?? null) . ')', self::entries($field['options'] ?? null)));
    }

    /**
     * @param array<mixed> $field
     * @return array{type: 'string', enum: list<string>}
     */
    private static function enum(array $field): array
    {
        return ['type' => 'string', 'enum' => array_map(static fn (array $option): string => self::text($option['value'] ?? null), self::entries($field['options'] ?? null))];
    }

    /**
     * @param array<mixed> $field
     * @return list<string>
     */
    private static function maxLength(array $field, string $unit): array
    {
        return is_int($field['maxLength'] ?? null) ? ["at most {$field['maxLength']} $unit"] : [];
    }

    /** @return list<array<mixed>> the objects in a list from the dump */
    private static function entries(mixed $list): array
    {
        return array_values(array_map(self::entry(...), array_filter(self::list($list), is_array(...))));
    }

    /** @return array<mixed> */
    private static function entry(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    /** @return list<mixed> */
    private static function list(mixed $value): array
    {
        return is_array($value) ? array_values($value) : [];
    }

    /** A string from the dump, which the Schema writes, so it always is one. */
    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
