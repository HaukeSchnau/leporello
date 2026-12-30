<?php

declare(strict_types=1);

namespace Leporello\Schema;

use Leporello\Design\Design;
use Leporello\Media\Library;
use Leporello\Render\ListPart;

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

    /** @var list<string> */
    private array $languages = [];

    /** @var list<Tone> */
    private array $tones = [];

    /** @var array<string, string> name => `#rrggbb` or a gradient */
    private array $colours = [];

    /** @var list<string> each colour declared without a name */
    private array $unnamedColours = [];

    /** @var list<Crop> */
    private array $crops = [];

    /** @var list<SectionType> */
    private array $kit = [];

    /** @var list<Embed> */
    private array $embeds = [];

    /** @var list<FieldType> */
    private array $fieldTypes = [];

    /** @var list<Template> */
    private array $templates = [];

    /** @var list<Form> */
    private array $forms = [];

    private ?Template $siteFields = null;

    private string $siteLabel = 'Auf allen Seiten';

    private ?Library $library = null;

    /** @var ?\Closure(string, string): ?string */
    private ?\Closure $pageTemplate = null;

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

    public function tones(Tone ...$tones): self
    {
        $this->tones = array_values($tones);

        return $this;
    }

    /**
     * Colours of the design beside the Tones, each `#rrggbb` or a CSS gradient of such colours and of others
     * by `var(--name)`. Every stylesheet has each as a custom property: `blau` is `var(--blau)`.
     */
    public function colours(string ...$colours): self
    {
        $this->colours = array_filter($colours, is_string(...), ARRAY_FILTER_USE_KEY);
        $this->unnamedColours = array_values(array_filter($colours, is_int(...), ARRAY_FILTER_USE_KEY));

        return $this;
    }

    /** The value of a named colour, `#rrggbb` or a gradient, or null when the Site declares none of that name. */
    public function colour(string $name): ?string
    {
        return $this->colours[$name] ?? null;
    }

    /** The shapes the design cuts photos to, in the order the panel shows them. */
    public function crops(Crop ...$crops): self
    {
        $this->crops = array_values($crops);

        return $this;
    }

    /** @return list<string> */
    public function cropNames(): array
    {
        return array_map(static fn (Crop $crop): string => $crop->name, $this->crops);
    }

    /** The CSS that cuts photos to the Site's shapes. */
    public function cropCss(): string
    {
        return implode('', array_map(static fn (Crop $crop): string => $crop->css(), $this->crops));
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
     * The Site Fields: what belongs to the Site and to no Page, such as its phone number. They are a Template
     * of their own, whose one Page (Page::SITE) has no address. Templates read them as `$site`.
     */
    public function site(Field ...$fields): self
    {
        $this->siteFields = Template::make(Template::SITE, $this->siteLabel)->fields(...$fields);

        return $this;
    }

    /** What the panel calls the Site Fields, by what is in them, such as "Kontakt und Fußzeile". */
    public function siteLabel(string $label): self
    {
        $this->siteLabel = $label;

        return $this->siteFields === null ? $this : $this->site(...$this->siteFields->allFields());
    }

    /** @return list<string> the Templates whose Pages are an Area of the panel, by name */
    public function areas(): array
    {
        return array_values(array_map(static fn (Template $template): string => $template->name, array_filter($this->templates, static fn (Template $template): bool => $template->isArea())));
    }

    /** The Template of the Site Fields, or null for a Site that declares none. */
    public function siteFields(): ?Template
    {
        return $this->siteFields;
    }

    /** The forms a Section type or an Embed places on a Page. */
    public function forms(Form ...$forms): self
    {
        $this->forms = array_values($forms);

        return $this;
    }

    public function form(string $name): Form
    {
        return self::named($this->forms, $name) ?? throw new SchemaError("The Schema declares no form $name.");
    }

    /** @return list<string> */
    public function formNames(): array
    {
        return array_column($this->forms, 'name');
    }

    public function hasForm(string $name): bool
    {
        return self::named($this->forms, $name) !== null;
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

    /** @param \Closure(string, string): ?string $lookup Template of a newly chosen Page by Field path and ID */
    public function withPageLookup(\Closure $lookup): self
    {
        $site = clone $this;
        $site->pageTemplate = $lookup;

        return $site;
    }

    public function chosenTemplate(string $path, string $id): ?string
    {
        return $this->pageTemplate === null ? null : ($this->pageTemplate)($path, $id);
    }

    /** @return list<string> */
    public function templateNames(): array
    {
        return array_column($this->templates, 'name');
    }

    /** The Template a Page names, that of the Site Fields included. */
    public function template(string $name): ?Template
    {
        return self::named($this->templates, $name) ?? ($name === Template::SITE ? $this->siteFields : null);
    }

    public function sectionType(string $name): SectionType
    {
        return self::named($this->kit, $name) ?? throw new SchemaError("The Kit has no Section type $name.");
    }

    /** @return list<SectionType> the Kit, in its order */
    public function sectionTypes(): array
    {
        return $this->kit;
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

    /** @return list<string> */
    public function toneNames(): array
    {
        return array_column($this->tones, 'name');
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

    /** @return list<string> */
    public function fieldTypeNames(): array
    {
        return array_map(static fn (FieldType $type): string => $type->name, $this->fieldTypes);
    }

    public function sourceLanguage(): string
    {
        return $this->languages[0] ?? throw new SchemaError('The Schema declares no languages: call languages() on the Site.');
    }

    /** Whether a segment of a URL in one of the Site's languages means a numbered page of a list, such as `seite-2`. */
    public function numbersAPage(string $segment): bool
    {
        return array_filter($this->languages, static fn (string $lang): bool => ListPart::number($segment, $lang) !== null) !== [];
    }

    /** The select Field that a list of the Pages of $template is filtered by, or null when none is. */
    public function filterOf(string $template): ?string
    {
        foreach ($this->templates as $list) {
            [$of, $field] = $list->filter() ?? [null, null];
            if ($of === $template) {
                return $field;
            }
        }

        return null;
    }

    /** @return list<string> the languages that hold Translations */
    public function translationLanguages(): array
    {
        return array_slice($this->languages, 1);
    }

    /** @return list<string> the first URL segments this Schema keeps from Pages: each translation language and the Site Fields' folder */
    public function reservedSlugs(): array
    {
        return [...$this->translationLanguages(), ...($this->siteFields === null ? [] : [Template::SITE])];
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
        array_push($problems, ...$this->colourProblems());
        $kinds = [
            ['tones', 'Tone', $this->tones], ['crops', 'crop', $this->crops], ['sectionTypes', 'Section type', $this->kit], ['embeds', 'Embed', $this->embeds],
            ['fieldTypes', 'Field type', $this->fieldTypes], ['templates', 'Template', $this->templates], ['forms', 'form', $this->forms],
        ];
        foreach ($kinds as [$kind, $noun, $entries]) {
            $seen = [];
            foreach ($entries as $entry) {
                $path = "$kind/$entry->name";
                array_push($problems, ...match (true) {
                    preg_match(self::NAME, $entry->name) !== 1 => [['path' => $path, 'message' => 'is not a valid name: ' . self::NAME_RULE]],
                    isset($seen[$entry->name]) => [['path' => $path, 'message' => "is declared twice; each $noun needs its own name"]],
                    $entry instanceof Tone, $entry instanceof Crop, $entry instanceof FieldType => $entry->schemaProblems($path),
                    default => $entry->schemaProblems($path, $this),
                });
                $seen[$entry->name] = true;
            }
        }
        if ($this->siteFields !== null) {
            if (self::named($this->templates, Template::SITE) !== null) {
                $problems[] = ['path' => 'templates/' . Template::SITE, 'message' => 'has the name of the Site Fields, which site() declares; give the Template another name'];
            }
            array_push($problems, ...$this->siteFields->schemaProblems(Template::SITE, $this));
            foreach ($this->siteFields->allFields() as $field) {
                if ($field instanceof Sections) {
                    $problems[] = ['path' => Template::SITE . "/$field->name", 'message' => 'is a sections Field, which only a Page can hold'];
                }
            }
        }

        return $problems;
    }

    /** @return list<SchemaProblem> */
    private function colourProblems(): array
    {
        $problems = array_map(static fn (string $colour): array => ['path' => 'colours', 'message' => "name each colour, as in colours(blau: '$colour')"], $this->unnamedColours);
        foreach ($this->colours as $name => $value) {
            $path = "colours/$name";
            array_push($problems, ...self::nameProblems($path, 'colour', [$name]));
            preg_match_all('~var\(\s*--([^\s,)]*)~', $value, $used);
            $unknown = array_filter($used[1], fn (string $other): bool => preg_match(Colour::HEX, $this->colours[$other] ?? '') !== 1);
            $others = array_filter(Design::colourLiterals('background', $value), static fn (string $colour): bool => !str_starts_with($colour, '#'));
            $message = match (true) {
                in_array("--$name", Design::ROLES, true) => "is the name of the Tones' role --$name; choose another name",
                preg_match(Colour::HEX, $value) === 1 => null,
                preg_match('~\A(?!.*\burl\()(?:repeating-)?(?:linear|radial|conic)-gradient(\((?:[^(){};]++|(?1))*\))\z~is', $value) !== 1 => "must be a colour as #rrggbb or a gradient, as in linear-gradient(90deg, #1e3a4c, #b46029), got $value",
                $unknown !== [] => 'uses ' . implode(' and ', array_map(static fn (string $other): string => "var(--$other)", $unknown)) . ', which is not a colour as #rrggbb in colours()',
                // The contrast check reads only these.
                $others !== [] => 'names ' . implode(' and ', $others) . ' in a gradient; write each colour as #rrggbb, or as #rrggbbaa where something shines through',
                default => null,
            };
            if ($message !== null) {
                $problems[] = ['path' => $path, 'message' => $message];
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
            'forms' => self::byName($this->forms),
        ] + ($this->siteFields === null ? [] : ['site' => $this->siteFields->toDump()])
            + ($this->colours === [] ? [] : ['colours' => $this->colours])
            + ($this->crops === [] ? [] : ['crops' => self::byName($this->crops)]);
    }

    /** @param list<Tone|Crop|SectionType|Embed|FieldType|Template|Form> $entries */
    private static function byName(array $entries): \stdClass
    {
        $dump = new \stdClass();
        foreach ($entries as $entry) {
            $dump->{$entry->name} = $entry->toDump();
        }

        return $dump;
    }

    /**
     * @template T of Tone|SectionType|Embed|FieldType|Template|Form
     * @param list<T> $entries
     * @return T|null the first entry named $name
     */
    private static function named(array $entries, string $name): Tone|SectionType|Embed|FieldType|Template|Form|null
    {
        foreach ($entries as $entry) {
            if ($entry->name === $name) {
                return $entry;
            }
        }

        return null;
    }
}
