<?php

declare(strict_types=1);

namespace Leporello\Schema;

/** The root of a Site's Schema, returned by its `site/schema.php`. */
final class Site
{
    /** The dump's own format, which the panel and the MCP server read. */
    public const int DUMP_FORMAT = 1;

    /** A host name: lower-case labels of letters, digits and inner hyphens, joined by dots. */
    private const string HOST = '/\A[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)*\z/';

    /** @var list<string> */
    private array $languages = [];

    /** @var list<string> */
    private array $hosts = [];

    private string $zone = 'UTC';

    /** @var array<string, Tone> */
    private array $tones = [];

    /** @var array<string, SectionType> */
    private array $kit = [];

    /** @var array<string, Embed> */
    private array $embeds = [];

    /** @var array<string, FieldType> */
    private array $fieldTypes = [];

    /** @var list<Template> */
    private array $templates = [];

    private function __construct() {}

    public static function make(): self
    {
        return new self();
    }

    /** The first language is the source language; the others hold Translations. */
    public function languages(string $source, string ...$translations): self
    {
        $this->languages = [$source, ...array_values($translations)];

        return $this;
    }

    /**
     * The host names the Site answers on, without a port. The HTML cache serves and stores pages
     * only for these, and every other host is refused.
     */
    public function hosts(string $host, string ...$aliases): self
    {
        $hosts = [$host, ...array_values($aliases)];
        foreach ($hosts as $name) {
            if (preg_match(self::HOST, $name) !== 1) {
                throw new SchemaError("The host $name must be a lower-case host name without a scheme or port.");
            }
        }
        $this->hosts = $hosts;

        return $this;
    }

    /**
     * The Site's time zone by IANA name, such as `Europe/Berlin`. Templates write dates and times
     * on the wall clock of this zone, and Leporello turns them into UTC instants. UTC if unset.
     */
    public function zone(string $name): self
    {
        if (!in_array($name, \DateTimeZone::listIdentifiers(), true) && $name !== 'UTC') {
            throw new SchemaError("The zone $name is not an IANA time zone name such as Europe/Berlin.");
        }
        $this->zone = $name;

        return $this;
    }

    public function tones(Tone ...$tones): self
    {
        $this->tones = [];
        foreach ($tones as $tone) {
            $this->tones[$tone->name] = $tone;
        }

        return $this;
    }

    /** The Section types a page body may be built from. */
    public function kit(SectionType ...$types): self
    {
        $this->kit = [];
        foreach ($types as $type) {
            $this->kit[$type->name] = $type;
        }

        return $this;
    }

    public function embeds(Embed ...$embeds): self
    {
        $this->embeds = [];
        foreach ($embeds as $embed) {
            $this->embeds[$embed->name] = $embed;
        }

        return $this;
    }

    /** The custom Field types a `Custom` Field may name. */
    public function fieldTypes(FieldType ...$fieldTypes): self
    {
        $this->fieldTypes = [];
        foreach ($fieldTypes as $fieldType) {
            $this->fieldTypes[$fieldType->name] = $fieldType;
        }

        return $this;
    }

    public function templates(Template ...$templates): self
    {
        $this->templates = array_values($templates);

        return $this;
    }

    public function template(string $name): ?Template
    {
        foreach ($this->templates as $template) {
            if ($template->name === $name) {
                return $template;
            }
        }

        return null;
    }

    public function sectionType(string $name): SectionType
    {
        return $this->kit[$name] ?? throw new SchemaError("The Kit has no Section type $name.");
    }

    public function embed(string $name): Embed
    {
        return $this->embeds[$name] ?? throw new SchemaError("The Schema declares no Embed $name.");
    }

    public function fieldType(string $name): FieldType
    {
        return $this->fieldTypes[$name] ?? throw new SchemaError("The Site declares no Field type $name.");
    }

    public function sourceLanguage(): string
    {
        return $this->languages[0] ?? throw new SchemaError('The Schema declares no languages: call languages() on the Site.');
    }

    public function timeZone(): \DateTimeZone
    {
        return new \DateTimeZone($this->zone);
    }

    /** @return list<string> the languages that hold Translations */
    public function translationLanguages(): array
    {
        return array_slice($this->languages, 1);
    }

    /** @return list<string> */
    public function allowedHosts(): array
    {
        return $this->hosts !== [] ? $this->hosts : throw new SchemaError('The Schema declares no hosts: call hosts() on the Site.');
    }

    /** @return array<string, mixed> */
    public function toDump(): array
    {
        $templates = [];
        foreach ($this->templates as $template) {
            $templates[$template->name] = $template->toDump();
        }
        $dump = [
            'format' => self::DUMP_FORMAT,
            'sourceLanguage' => $this->sourceLanguage(),
            'languages' => $this->languages,
            'tones' => (object) array_map(static fn (Tone $tone) => $tone->toDump(), $this->tones),
            'sectionTypes' => (object) array_map(static fn (SectionType $type) => $type->toDump(), $this->kit),
            'embeds' => (object) array_map(static fn (Embed $embed) => $embed->toDump(), $this->embeds),
            'fieldTypes' => (object) array_map(static fn (FieldType $fieldType) => $fieldType->toDump(), $this->fieldTypes),
            'templates' => (object) $templates,
        ];
        $this->checkReferences($dump);

        return $dump;
    }

    /**
     * Every Tone, Section type, Embed and custom Field type that the dump names is declared.
     *
     * @param array<string, mixed> $dump
     */
    private function checkReferences(array $dump): void
    {
        foreach ((array) $dump['sectionTypes'] as $name => $type) {
            foreach (is_array($type) && is_array($type['tones'] ?? null) ? $type['tones'] : [] as $tone) {
                if (is_string($tone) && !isset($this->tones[$tone])) {
                    throw new SchemaError("Section type $name accepts the Tone $tone, which the Site does not declare.");
                }
            }
        }
        foreach (['templates', 'sectionTypes', 'embeds'] as $kind) {
            foreach ((array) $dump[$kind] as $owner) {
                $this->checkFieldReferences(is_array($owner) && is_array($owner['fields'] ?? null) ? $owner['fields'] : []);
            }
        }
    }

    /** @param array<mixed> $fields field entries of the dump */
    private function checkFieldReferences(array $fields): void
    {
        foreach ($fields as $field) {
            if (!is_array($field)) {
                continue;
            }
            if (is_string($field['type'] ?? null) && !FieldType::isCore($field['type']) && !isset($this->fieldTypes[$field['type']])) {
                throw new SchemaError("The Field {$this->show($field['name'] ?? null)} has the type {$field['type']}, which the Site does not declare: add it with fieldTypes().");
            }
            foreach (is_array($field['allow'] ?? null) ? $field['allow'] : [] as $type) {
                if (is_string($type) && !isset($this->kit[$type])) {
                    throw new SchemaError("The sections Field {$this->show($field['name'] ?? null)} allows the Section type $type, which the Kit does not have.");
                }
            }
            foreach (is_array($field['embeds'] ?? null) ? $field['embeds'] : [] as $embed) {
                if (is_string($embed) && !isset($this->embeds[$embed])) {
                    throw new SchemaError("The rich text Field {$this->show($field['name'] ?? null)} allows the Embed $embed, which the Schema does not declare.");
                }
            }
            $this->checkFieldReferences(is_array($field['fields'] ?? null) ? $field['fields'] : []);
        }
    }

    private function show(mixed $name): string
    {
        return is_string($name) ? $name : '?';
    }
}
