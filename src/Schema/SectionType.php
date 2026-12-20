<?php

declare(strict_types=1);

namespace Leporello\Schema;

/**
 * One entry of the Kit: a kind of Section with its own Fields, the Variants it offers and the Tones it
 * accepts. A Section is `{"id": "se_…", "type", "variant", "tone", "hidden"?, "fields": {…}}`.
 *
 * @phpstan-import-type Problem from Field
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

    private function __construct(
        public readonly string $name,
        private readonly string $label,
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
                throw new SchemaError("Section type $this->name: name each Variant, as in variants(geteilt: 'Bild daneben').");
            }
            $this->variants[$name] = $label;
        }

        return $this;
    }

    /** The names of the Site's Tones this type accepts. The first one is the default. */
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
        if (!in_array($tone, $this->tones, true)) {
            $problems[] = ['field' => "$path/\$tone", 'message' => "the Section type $this->name does not accept the Tone " . json_encode($tone) . '; Tones: ' . implode(', ', $this->tones)];
        }
        if (property_exists($section, 'hidden') && $section->hidden !== true) {
            $problems[] = ['field' => $path, 'message' => 'hidden is true or left out'];
        }

        return [...$problems, ...$this->fields->problems($section->fields ?? null, $path, $site, "the Section type $this->name")];
    }

    /** @return array<string, mixed> */
    public function toDump(): array
    {
        if ($this->variants === [] || $this->tones === []) {
            throw new SchemaError("Section type $this->name needs at least one Variant and one Tone: call variants() and tones() on it.");
        }

        return ['label' => $this->label]
            + ($this->description === null ? [] : ['description' => $this->description])
            + ['variants' => $this->variants, 'tones' => $this->tones, 'fields' => $this->fields->toDump()];
    }
}
