<?php

declare(strict_types=1);

namespace Leporello\Schema;

/**
 * One entry of the Kit: a kind of Section with its own Fields, the Variants it offers and the Tones it
 * accepts. One that names no Tones takes the Page's, and its Sections store the Tone `null`. A Section is `{"id": "se_…", "type", "variant", "tone", "hidden"?, "fields": {…}}`.
 *
 * @phpstan-import-type Problem from Field
 * @phpstan-import-type SchemaProblem from Site
 */
final class SectionType
{
    private const array KEYS = ['id', 'type', 'variant', 'tone', 'hidden', 'fields'];

    private ?string $description = null;
    /** @var array<string, string> name => label */
    private array $variants = [];
    /** @var list<string> */
    private array $tones = [];
    private Fields $fields;
    private bool $unnamedVariant = false;
    private ?string $form = null;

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

    public function description(string $description): self
    {
        $this->description = $description;

        return $this;
    }

    /** Named arguments, name: 'Label'. The first one is the default. */
    public function variants(string ...$variants): self
    {
        foreach ($variants as $name => $label) {
            if (!is_string($name)) {
                $this->unnamedVariant = true;
                continue;
            }
            $this->variants[$name] = $label;
        }

        return $this;
    }

    /** The names of the Site's Tones this type accepts. The first one is the default. Without a call, its Sections take the Page's Tone. */
    public function tones(string ...$tones): self
    {
        $this->tones = array_values($tones);

        return $this;
    }

    public function fields(Field ...$fields): self
    {
        $this->fields = Fields::of(...$fields);

        return $this;
    }

    /** Places the Site's form $name in every Section of this type, where its template prints `$section->form`. */
    public function form(string $name): self
    {
        $this->form = $name;

        return $this;
    }

    /** Whether its Sections choose a Tone, rather than take the Page's. */
    public function hasTones(): bool
    {
        return $this->tones !== [];
    }

    /** @return array<true> the names of the Fields that a Section's $values hide */
    public function hidden(\stdClass $values): array
    {
        return $this->fields->hidden($values);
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
     * What is wrong with a Section of this type, whose ID is checked already.
     *
     * @param string $path the Section's path: its sections Field's path, then its ID
     * @return list<Problem>
     */
    public function problems(\stdClass $section, string $path, Site $site): array
    {
        $unknown = array_diff(array_keys(get_object_vars($section)), self::KEYS);
        if ($unknown !== []) {
            return [['field' => $path, 'message' => 'a Section has only ' . implode(', ', self::KEYS) . ', not ' . implode(', ', $unknown)]];
        }
        $problems = [];
        $variant = $section->variant ?? null;
        if (!is_string($variant) || !isset($this->variants[$variant])) {
            $problems[] = ['field' => "$path/\$variant", 'message' => "the Section type $this->name has no Variant " . json_encode($variant) . '; Variants: ' . implode(', ', array_keys($this->variants))];
        }
        $tone = $section->tone ?? null;
        if (!$this->hasTones()) {
            // A Tone from before the type gave up its own stays and counts for nothing, since no editor could take it away.
            if (!property_exists($section, 'tone') || ($tone !== null && !is_string($tone))) {
                $problems[] = ['field' => "$path/\$tone", 'message' => "must be null: the Section type $this->name takes the Page's Tone"];
            }
        } elseif (!in_array($tone, $this->tones, true)) {
            $problems[] = ['field' => "$path/\$tone", 'message' => "the Section type $this->name does not accept the Tone " . json_encode($tone) . '; Tones: ' . implode(', ', $this->tones)];
        }
        if (property_exists($section, 'hidden') && $section->hidden !== true) {
            $problems[] = ['field' => $path, 'message' => 'hidden is true or left out'];
        }

        return [...$problems, ...$this->fields->problems($section->fields ?? null, $path, $site, "the Section type $this->name")];
    }

    /**
     * What is wrong with the Field values of this type's sample Content, each at its Field's path.
     *
     * @return list<Problem>
     */
    public function sampleProblems(mixed $fields, Site $site): array
    {
        return $this->fields->problems($fields, '', $site, "the Section type $this->name");
    }

    /**
     * What breaks the Schema's rules in this Section type.
     *
     * @return list<SchemaProblem>
     */
    public function schemaProblems(string $path, Site $site): array
    {
        $messages = [];
        if ($this->unnamedVariant) {
            $messages[] = "name each Variant, as in variants(geteilt: 'Bild daneben')";
        }
        if ($this->variants === []) {
            $messages[] = 'needs at least one Variant: call variants() on it';
        }
        if (!$this->hasTones() && $site->toneNames() === []) {
            $messages[] = "takes the Page's Tone, but the Site declares none: call tones() on the Site";
        }
        foreach ($this->tones as $tone) {
            if (!$site->hasTone($tone)) {
                $messages[] = "accepts the Tone $tone, which the Site does not declare";
            }
        }
        if ($this->form !== null && !$site->hasForm($this->form)) {
            $messages[] = "places the form $this->form, which the Site does not declare";
        }

        return [
            ...array_map(static fn (string $message) => ['path' => $path, 'message' => $message], $messages),
            ...Site::nameProblems($path, 'Variant', array_keys($this->variants)),
            ...$this->fields->schemaProblems($path, $site, "the Section type $this->name", [
                'id' => "the Section's ID", 'variant' => "the Section's Variant", 'tone' => "the Section's Tone",
            ] + ($this->form === null ? [] : ['form' => "the Section's form"])),
        ];
    }

    /** @return array<string, mixed> */
    public function toDump(): array
    {
        return ['label' => $this->label]
            + ($this->description === null ? [] : ['description' => $this->description])
            + ['variants' => $this->variants, 'tones' => $this->tones, 'fields' => $this->fields->toDump()]
            + ($this->form === null ? [] : ['form' => $this->form]);
    }
}
