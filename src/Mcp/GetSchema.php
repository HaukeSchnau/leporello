<?php

declare(strict_types=1);

namespace Leporello\Mcp;

use Leporello\SiteFiles;
use Leporello\Users\AssistantToken;

/**
 * `get_schema`: the JSON Schema of what an Assistant writes for one Template or Section type, made
 * from the Schema dump. For a Template it is the Page's `fields`; for a Section type it is a whole
 * Section, whose Variant and Tone are enums. Rich text is a Markdown string here, as everywhere
 * over MCP, and a sections Field lists the Section types it allows, each with its own schema.
 */
final readonly class GetSchema implements Tool
{
    public function __construct(private SiteFiles $site) {}

    public function definition(): array
    {
        $dump = $this->dump();
        $string = ['type' => 'string'];
        $named = JsonSchema::object(['name' => $string, 'label' => $string]);

        return [
            'name' => 'get_schema',
            'title' => 'Field rules for a template or section type',
            'description' => 'The exact JSON Schema for the fields of one page template, or for one section of a section type with its variants and tones. '
                . 'Read it before you create a page or add a section. Name either template or sectionType.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'template' => ['type' => 'string', 'enum' => array_map('strval', array_keys(self::map($dump['templates'] ?? null))), 'description' => 'A page template'],
                    'sectionType' => ['type' => 'string', 'enum' => array_map('strval', array_keys(self::map($dump['sectionTypes'] ?? null))), 'description' => 'A section type'],
                ],
                'additionalProperties' => false,
            ],
            'outputSchema' => JsonSchema::object([
                'kind' => ['type' => 'string', 'enum' => ['template', 'sectionType']],
                'name' => $string,
                'label' => $string,
                'description' => JsonSchema::nullable($string),
                'variants' => ['type' => 'array', 'items' => $named],
                'tones' => ['type' => 'array', 'items' => $named],
                'schema' => ['type' => 'object'],
            ]),
            'annotations' => ['readOnlyHint' => true, 'openWorldHint' => false],
        ];
    }

    public function call(\stdClass $arguments, AssistantToken $caller): array
    {
        $given = get_object_vars($arguments);
        $unknown = array_diff(array_keys($given), ['template', 'sectionType']);
        if ($unknown !== [] || count($given) !== 1) {
            throw new ToolError('get_schema takes either template or sectionType' . ($unknown === [] ? '.' : ', not ' . implode(', ', $unknown) . '.'));
        }
        $dump = $this->dump();
        $rules = new FieldRules($dump);
        $kind = array_key_first($given);
        $name = $given[$kind];
        $entries = self::map($dump[$kind === 'template' ? 'templates' : 'sectionTypes'] ?? null);
        if (!is_string($name) || !isset($entries[$name])) {
            throw new ToolError(($kind === 'template' ? 'Templates' : 'Section types') . ' are ' . implode(', ', array_keys($entries)) . '; not ' . json_encode($name, JSON_UNESCAPED_UNICODE) . '.');
        }
        $entry = self::map($entries[$name]);
        $label = is_string($entry['label'] ?? null) ? $entry['label'] : '';
        $schema = $kind === 'template' ? $rules->fields(PageFields::entries($entry['fields'] ?? null)) + ['title' => $label] : $rules->section($name);
        $tones = self::map($dump['tones'] ?? null);

        return [
            'kind' => $kind,
            'name' => $name,
            'label' => $label,
            'description' => is_string($entry['description'] ?? null) ? $entry['description'] : null,
            'variants' => array_map(
                static fn (int|string $variant, mixed $label): array => ['name' => (string) $variant, 'label' => is_string($label) ? $label : ''],
                array_keys(self::map($entry['variants'] ?? null)),
                self::map($entry['variants'] ?? null),
            ),
            'tones' => array_map(
                static fn (mixed $tone): array => ['name' => self::text($tone), 'label' => self::text(self::map($tones[self::text($tone)] ?? null)['label'] ?? null)],
                array_values(is_array($entry['tones'] ?? null) ? $entry['tones'] : []),
            ),
            'schema' => ['$schema' => 'https://json-schema.org/draft/2020-12/schema'] + $schema,
        ];
    }

    /** @return array<mixed> the Schema dump, decoded to arrays */
    private function dump(): array
    {
        $dump = json_decode(json_encode($this->site->schema()->toDump(), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);

        return is_array($dump) ? $dump : [];
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    /** @return array<mixed> */
    private static function map(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }
}
