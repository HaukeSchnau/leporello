<?php

declare(strict_types=1);

namespace Leporello\Schema;

use Leporello\Content\Ids;

/**
 * A named, typed value on a Page or a Section. Each Field type adds its own rules and checks a value
 * against them. An empty value is stored as `null`, which only an optional Field may hold.
 *
 * A problem names the Field path it sits at:
 * @phpstan-type Problem array{field: string, message: string}
 * @phpstan-import-type SchemaProblem from Site
 */
abstract class Field
{
    /** The problem of a required Field that is empty. */
    /** How a problem says that a Section or an Embed is of a type its Field doesn't take, or that is gone. */
    public const string NOT_ALLOWED = ' is not allowed in';

    public const string REQUIRED = 'is required';

    private ?string $help = null;
    private bool $required = false;
    private ?When $when = null;
    private ?string $group = null;
    private bool $setting = false;
    private bool $searched = true;
    /** @var list<string>|string|int|float|bool|null */
    private array|string|int|float|bool|null $default = null;
    /** @var list<string> what a builder call got wrong, reported by `check` rather than thrown */
    private array $mistakes = [];

    final protected function __construct(
        public readonly string $name,
        public readonly string $label,
    ) {}

    public static function make(string $name, string $label): static
    {
        return new static($name, $label);
    }

    public function help(string $help): static
    {
        $this->help = $help;

        return $this;
    }

    public function required(): static
    {
        $this->required = true;

        return $this;
    }

    /**
     * Shows the Field only while $field, a select or a toggle above it, holds one of $values: an option's
     * value, or `true` or `false`. See When for what a hidden Field is.
     */
    public function when(string $field, string|bool ...$values): static
    {
        $this->when = new When($field, array_values($values));

        return $this;
    }

    /** Shows the Field only while $field, a link, pages, an image or a file above it, is filled: the format of a video once there is one. */
    public function whenFilled(string $field): static
    {
        $this->when = new When($field, null);

        return $this;
    }

    /** Puts the Field under a short heading in the panel, together with those beside it that name the same one. */
    public function group(string $heading): static
    {
        $this->group = $heading;

        return $this;
    }

    public function heading(): ?string
    {
        return $this->group;
    }

    /** Puts the Field of a Template under "Einstellungen" in the panel, beside the Page's address: what is about the Page rather than on it. */
    public function setting(): static
    {
        $this->setting = true;

        return $this;
    }

    public function isSetting(): bool
    {
        return $this->setting;
    }

    public function condition(): ?When
    {
        return $this->when;
    }

    /** Whether the search index holds the Field's text. A Field of a type that holds no text never has any. */
    public function search(bool $searched): static
    {
        $this->searched = $searched;

        return $this;
    }

    /**
     * What the Field of a new Page starts with. A date Field takes `today` too.
     *
     * @param list<string>|string|int|float|bool $value
     */
    public function default(array|string|int|float|bool $value): static
    {
        $this->default = $value;

        return $this;
    }

    /**
     * The value a new Page made at $now, on the Site's clock, starts with, or null for an empty one.
     *
     * @return list<string>|string|int|float|bool|null
     */
    public function start(\DateTimeImmutable $now): array|string|int|float|bool|null
    {
        return $this->default;
    }

    /** @return array<string, mixed> the dump entry: name, type, label, help, group, setting, required, when, default, translatable, search, then the type's rules */
    final public function toDump(): array
    {
        return ['name' => $this->name, 'type' => $this->type(), 'label' => $this->label]
            + ($this->help === null ? [] : ['help' => $this->help])
            + ($this->group === null ? [] : ['group' => $this->group])
            + ($this->setting ? ['setting' => true] : [])
            + ($this->required ? ['required' => true] : [])
            + ($this->when === null ? [] : ['when' => $this->when->toDump()])
            + ($this->default === null ? [] : ['default' => $this->default])
            + ($this->isTranslatable() ? ['translatable' => true] : [])
            + ($this->searched ? [] : ['search' => false])
            + $this->rules();
    }

    /**
     * What is wrong with $value, each at its Field path. A Field inside a Section or a list item
     * has a path below $path, which names items by ID, never by position.
     *
     * @param string $path this Field's own path
     * @return list<Problem> empty when $value is valid
     */
    final public function problems(mixed $value, string $path, Site $site): array
    {
        if ($value === null) {
            return $this->required ? [['field' => $path, 'message' => self::REQUIRED]] : [];
        }

        return $this->problemsAt($path, $value, $site);
    }

    /**
     * What breaks the Schema's rules in this Field's own configuration.
     *
     * @param string $path where the Field sits in the Schema: `templates/termin/title`
     * @return list<SchemaProblem>
     */
    final public function schemaProblems(string $path, Site $site): array
    {
        return [
            ...array_map(static fn (string $message) => ['path' => $path, 'message' => $message], $this->mistakes),
            ...array_map(static fn (array $problem) => ['path' => $path, 'message' => "its default {$problem['message']}"], $this->problemsOfDefault($path, $site)),
            ...$this->ruleProblems($path, $site),
        ];
    }

    /** @return list<Problem> */
    private function problemsOfDefault(string $path, Site $site): array
    {
        $start = $this->start(new \DateTimeImmutable());

        return $start === null ? [] : $this->problemsAt($path, $start, $site);
    }

    abstract protected function type(): string;

    /** Records a builder call that breaks a rule, so `check` lists it with every other problem. */
    final protected function mistake(string $message): void
    {
        $this->mistakes[] = $message;
    }

    /**
     * What breaks the type's rules once every builder call is made, such as a select without options.
     *
     * @return list<SchemaProblem>
     */
    protected function ruleProblems(string $path, Site $site): array
    {
        return [];
    }

    /** @return array<string, mixed> the rules that are set, in the type's fixed dump order */
    protected function rules(): array
    {
        return [];
    }

    /** Whether the Field's value may differ per language, so it holds Translations. */
    public function isTranslatable(): bool
    {
        return false;
    }

    /**
     * Fields that hold other Fields, such as lists, sections and rich text with Embeds, check those
     * at their own paths. A custom Field looks its Field type up on the Site here.
     *
     * @return list<Problem>
     */
    protected function problemsAt(string $path, mixed $value, Site $site): array
    {
        return self::at($path, $this->valueProblems($value));
    }

    /**
     * What is wrong with a value that is not `null`. Each type that holds no other Fields overrides it.
     *
     * @return list<string>
     */
    protected function valueProblems(mixed $value): array
    {
        return [];
    }

    /**
     * @param list<string> $messages
     * @return list<Problem>
     */
    final protected static function at(string $path, array $messages): array
    {
        return array_map(static fn (string $message) => ['field' => $path, 'message' => $message], $messages);
    }

    /** A value as it reads in a problem message. */
    final protected static function show(mixed $value): string
    {
        $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);

        return $json === false ? '?' : $json;
    }

    /**
     * A non-empty string, or the problem with $value. An empty string is never stored: an empty
     * value is `null`.
     *
     * @return list<string>
     */
    final protected static function stringProblems(mixed $value): array
    {
        return match (true) {
            !is_string($value) => ['must be a string, got ' . self::show($value)],
            $value === '' => ['is empty; an empty value is stored as null'],
            default => [],
        };
    }

    /**
     * The objects of a list that each carry their own ID, keyed by it. An object without a valid ID
     * can only be named by its position, and a second object with an ID already used is a problem
     * at that ID's path.
     *
     * @param list<mixed> $list
     * @param string $prefix the ID prefix: `se` or `it`
     * @return array{array<string, \stdClass>, list<Problem>}
     */
    final protected static function byId(array $list, string $prefix, string $kind, string $path): array
    {
        $byId = [];
        $problems = [];
        foreach ($list as $i => $object) {
            $id = $object instanceof \stdClass ? $object->id ?? null : null;
            if (!$object instanceof \stdClass) {
                $problems[] = ['field' => $path, 'message' => "[$i]: must be a $kind, got " . self::show($object)];
            } elseif (!Ids::is($prefix, $id)) {
                $problems[] = ['field' => $path, 'message' => "[$i]: a $kind needs an id, {$prefix}_ and a ULID, got " . self::show($id)];
            } elseif (isset($byId[$id])) {
                $problems[] = ['field' => "$path/$id", 'message' => "is the ID of two {$kind}s; each needs its own"];
            } else {
                $byId[$id] = $object;
            }
        }

        return [$byId, $problems];
    }

    /**
     * A non-empty list, or the problem with $value. An empty list is never stored: an empty value is `null`.
     *
     * @return list<string>
     */
    final protected static function listProblems(mixed $value, string $of): array
    {
        return match (true) {
            !is_array($value) || !array_is_list($value) => ["must be a list of $of, got " . self::show($value)],
            $value === [] => ['is empty; an empty value is stored as null'],
            default => [],
        };
    }
}
