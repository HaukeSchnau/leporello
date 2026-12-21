<?php

declare(strict_types=1);

namespace Leporello\Schema;

use Leporello\Media\Library;

/**
 * The root of a Site's Schema, returned by its `site/schema.php`.
 *
 * A Schema problem names where it sits in the Schema, as the dump nests it: `sectionTypes/hero`,
 * `templates/termin/title`, or `sectionTypes/oeffnungszeiten/zeiten/tage` inside a list.
 * @phpstan-type SchemaProblem array{path: string, message: string}
 */
final class Site
{
    /** The dump's own format, which the panel and the MCP server read. */
    public const int DUMP_FORMAT = 1;

    /**
     * The name of a Tone, Section type, Embed, Template, Variant or option. It names a file, a CSS
     * hook or a stored value, and its typed class or enum case (see TemplateClasses).
     */
    private const string NAME = '/\A[a-z][a-z0-9]*(?:-[a-z0-9]+)*\z/';
    private const string NAME_RULE = 'use lower-case letters and digits, starting with a letter, words joined by single hyphens';

    /** A host name: lower-case labels of letters, digits and inner hyphens, joined by dots. */
    private const string HOST = '/\A[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)*\z/';

    /** @var list<string> */
    private array $languages = [];

    /** @var list<string> */
    private array $hosts = [];

    private string $zone = 'UTC';

    /** @var list<Tone> */
    private array $tones = [];

    /** @var list<SectionType> */
    private array $kit = [];

    /** @var list<Embed> */
    private array $embeds = [];

    /** @var list<FieldType> */
    private array $fieldTypes = [];

    /** @var list<Template> */
    private array $templates = [];

    private ?Library $library = null;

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
        $this->hosts = [$host, ...array_values($aliases)];

        return $this;
    }

    /**
     * The Site's time zone by IANA name, such as `Europe/Berlin`. Templates write dates and times
     * on the wall clock of this zone, and Leporello turns them into UTC instants. UTC if unset.
     */
    public function zone(string $name): self
    {
        $this->zone = $name;

        return $this;
    }

    public function tones(Tone ...$tones): self
    {
        $this->tones = array_values($tones);

        return $this;
    }

    /** The Section types a page body may be built from. */
    public function kit(SectionType ...$types): self
    {
        $this->kit = array_values($types);

        return $this;
    }

    public function embeds(Embed ...$embeds): self
    {
        $this->embeds = array_values($embeds);

        return $this;
    }

    /** The custom Field types a `Custom` Field may name. */
    public function fieldTypes(FieldType ...$fieldTypes): self
    {
        $this->fieldTypes = array_values($fieldTypes);

        return $this;
    }

    public function templates(Template ...$templates): self
    {
        $this->templates = array_values($templates);

        return $this;
    }

    /**
     * The media library that Field values point into, which a Field such as an image needing alt
     * text checks. Leporello sets it when it loads the Schema; a Site's `schema.php` does not.
     */
    public function withLibrary(Library $library): self
    {
        $this->library = $library;

        return $this;
    }

    public function library(): ?Library
    {
        return $this->library;
    }

    public function template(string $name): ?Template
    {
        return self::named($this->templates, $name);
    }

    public function sectionType(string $name): SectionType
    {
        return self::named($this->kit, $name) ?? throw new SchemaError("The Kit has no Section type $name.");
    }

    public function hasSectionType(string $name): bool
    {
        return self::named($this->kit, $name) !== null;
    }

    public function embed(string $name): Embed
    {
        return self::named($this->embeds, $name) ?? throw new SchemaError("The Schema declares no Embed $name.");
    }

    public function hasEmbed(string $name): bool
    {
        return self::named($this->embeds, $name) !== null;
    }

    public function tone(string $name): Tone
    {
        return self::named($this->tones, $name) ?? throw new SchemaError("The Site declares no Tone $name.");
    }

    public function hasTone(string $name): bool
    {
        return self::named($this->tones, $name) !== null;
    }

    public function fieldType(string $name): FieldType
    {
        return self::named($this->fieldTypes, $name) ?? throw new SchemaError("The Site declares no Field type $name.");
    }

    public function hasFieldType(string $name): bool
    {
        return self::named($this->fieldTypes, $name) !== null;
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

    /**
     * Everything that breaks the Schema's own rules, in dump order: names that are invalid or used
     * twice, references to Tones, Section types and Embeds the Schema does not declare, and Fields
     * configured against their type's rules. A Schema with problems has no dump.
     *
     * @return list<SchemaProblem>
     */
    public function problems(): array
    {
        $problems = $this->languages === [] ? [['path' => 'languages', 'message' => 'declares no languages: call languages() on the Site']] : [];
        foreach ($this->hosts as $host) {
            if (preg_match(self::HOST, $host) !== 1) {
                $problems[] = ['path' => 'hosts', 'message' => "the host $host must be a lower-case host name without a scheme or port"];
            }
        }
        if (!in_array($this->zone, \DateTimeZone::listIdentifiers(), true) && $this->zone !== 'UTC') {
            $problems[] = ['path' => 'zone', 'message' => "the zone $this->zone is not an IANA time zone name such as Europe/Berlin"];
        }
        $kinds = [
            ['tones', 'Tone', $this->tones], ['sectionTypes', 'Section type', $this->kit], ['embeds', 'Embed', $this->embeds],
            ['fieldTypes', 'Field type', $this->fieldTypes], ['templates', 'Template', $this->templates],
        ];
        foreach ($kinds as [$kind, $noun, $entries]) {
            $seen = [];
            foreach ($entries as $entry) {
                $path = "$kind/$entry->name";
                array_push($problems, ...match (true) {
                    preg_match(self::NAME, $entry->name) !== 1 => [['path' => $path, 'message' => 'is not a valid name: ' . self::NAME_RULE]],
                    isset($seen[$entry->name]) => [['path' => $path, 'message' => "is declared twice; each $noun needs its own name"]],
                    $entry instanceof Tone, $entry instanceof FieldType => $entry->schemaProblems($path),
                    default => $entry->schemaProblems($path, $this),
                });
                $seen[$entry->name] = true;
            }
        }

        return $problems;
    }

    /**
     * The names among $names that break the name rule, each as a problem at $path.
     *
     * @param list<string> $names
     * @return list<SchemaProblem>
     */
    public static function nameProblems(string $path, string $noun, array $names): array
    {
        $problems = [];
        foreach ($names as $name) {
            if (preg_match(self::NAME, $name) !== 1) {
                $problems[] = ['path' => $path, 'message' => "the $noun $name is not a valid name: " . self::NAME_RULE];
            }
        }

        return $problems;
    }

    /** @return array<string, mixed> */
    public function toDump(): array
    {
        $problems = $this->problems();
        if ($problems !== []) {
            throw new SchemaError("The Schema has problems, first {$problems[0]['path']}: {$problems[0]['message']}. leporello check lists them all.");
        }
        return [
            'format' => self::DUMP_FORMAT,
            'sourceLanguage' => $this->sourceLanguage(),
            'languages' => $this->languages,
            'tones' => self::byName($this->tones),
            'sectionTypes' => self::byName($this->kit),
            'embeds' => self::byName($this->embeds),
            'fieldTypes' => self::byName($this->fieldTypes),
            'templates' => self::byName($this->templates),
        ];
    }

    /** @param list<Tone|SectionType|Embed|FieldType|Template> $entries */
    private static function byName(array $entries): \stdClass
    {
        $dump = new \stdClass();
        foreach ($entries as $entry) {
            $dump->{$entry->name} = $entry->toDump();
        }

        return $dump;
    }

    /**
     * @template T of Tone|SectionType|Embed|FieldType|Template
     * @param list<T> $entries
     * @return T|null the first entry named $name
     */
    private static function named(array $entries, string $name): Tone|SectionType|Embed|FieldType|Template|null
    {
        foreach ($entries as $entry) {
            if ($entry->name === $name) {
                return $entry;
            }
        }

        return null;
    }
}
