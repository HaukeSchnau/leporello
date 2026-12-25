<?php

declare(strict_types=1);

namespace Leporello\Content;

use Leporello\ContentError;

/**
 * Where a Field change points on a Page. A top-level Field is addressed by its name. A sections Field
 * is reached into by Section ID, never by position:
 *
 *     inhalt/$order              the order of its Sections, as a list of their IDs
 *     inhalt/se_…                a whole Section; null when it is not there
 *     inhalt/se_…/$variant       a Section's Variant, and `$tone` its Tone
 *     inhalt/se_…/titel          a Field inside a Section
 *
 * What a Change set sets on the Page itself (Page::OWN), such as its place `$sort`, reads and writes like a
 * top-level Field.
 *
 * Reading and writing work on the stored value of the top-level Field, so adding or moving a Section
 * never touches what other paths address.
 */
final readonly class FieldPath
{
    private const string ORDER = '$order';
    /** Path parts that address a Section's own keys rather than its Fields. */
    private const array SECTION_KEYS = ['$variant' => 'variant', '$tone' => 'tone'];

    private function __construct(
        public string $path,
        /** The top-level Field. */
        public string $field,
        private ?string $section,
        private ?string $part,
    ) {}

    public static function parse(string $path): self
    {
        if (in_array($path, Page::OWN, true)) {
            return new self($path, $path, null, null);
        }
        $segments = explode('/', $path);
        [$field, $second, $third] = [$segments[0], $segments[1] ?? null, $segments[2] ?? null];
        $name = '/\A[^\/$][^\/]*\z/';
        return match (true) {
            preg_match($name, $field) !== 1 => throw new ContentError("$path is not a Field path."),
            count($segments) === 1 => new self($path, $field, null, null),
            count($segments) === 2 && $second === self::ORDER => new self($path, $field, null, self::ORDER),
            !Ids::is('se', $second) => throw new ContentError("$path is not a Field path: inside a Field, a path names a Section by its se_ ID, or \$order."),
            count($segments) === 2 => new self($path, $field, $second, null),
            count($segments) === 3 && (isset(self::SECTION_KEYS[$third]) || preg_match($name, (string) $third) === 1) => new self($path, $field, $second, $third),
            default => throw new ContentError("$path is not a Field path: a list inside a Section is set as one value, and only Translations address its items."),
        };
    }

    /** Whether this path reaches below the top-level Field, which must then be a sections Field. */
    public function isInsideSections(): bool
    {
        return $this->section !== null || $this->part !== null;
    }

    /**
     * The order a Change set's changes apply in, so the order they are listed in never matters:
     * whole Fields, then whole Sections, then what is inside a Section, then the order of Sections.
     */
    public function rank(): int
    {
        return match (true) {
            $this->part === self::ORDER => 3,
            $this->section === null => 0,
            $this->part === null => 1,
            default => 2,
        };
    }

    /** Whether $path, a change's or a problem's, is this path or lies inside what this path addresses. */
    public function contains(string $path): bool
    {
        return $path === $this->path || str_starts_with($path, "$this->path/");
    }

    /**
     * Whether writing at $other changes what this path reads, though $other does not replace it:
     * $other lies inside it, or adds or removes a Section of the order this path reads.
     */
    public function dependsOn(self $other): bool
    {
        return $other->path !== $this->path && (
            $this->contains($other->path)
            || ($this->part === self::ORDER && $other->field === $this->field && $other->section !== null && $other->part === null)
        );
    }

    /**
     * The value this path addresses in a top-level Field's value, and whether it is there. A Section
     * that is not there reads as null; anything inside it is not there at all.
     *
     * @return array{bool, mixed}
     */
    public function read(mixed $value): array
    {
        if (!$this->isInsideSections()) {
            return [true, $value];
        }
        $sections = self::sections($value);
        if ($sections === null) {
            return [false, null];
        }
        if ($this->section === null) {
            return [true, array_keys($sections)];
        }
        $section = $sections[$this->section] ?? null;
        if ($this->part === null || $section === null) {
            return [$this->part === null, $section];
        }
        if (isset(self::SECTION_KEYS[$this->part])) {
            return [true, $section->{self::SECTION_KEYS[$this->part]} ?? null];
        }
        $fields = $section->fields ?? null;

        return $fields instanceof \stdClass ? [true, $fields->{$this->part} ?? null] : [false, null];
    }

    /**
     * What lies at a path inside a value: $inside names Sections, list items and Embeds by ID, each followed by
     * the Field in it, as in `[se_…, zeiten, it_…, tage]`. Null when nothing is there.
     *
     * @param list<string> $inside
     */
    public static function inside(mixed $value, array $inside): mixed
    {
        if ($inside === []) {
            return $value;
        }
        $found = null;
        $look = static function (mixed $node) use (&$look, &$found, $inside): void {
            foreach (is_array($node) ? $node : [] as $child) {
                $item = $child instanceof \stdClass && ($child->type ?? null) === 'embed' ? $child->attrs ?? null : $child;
                if ($item instanceof \stdClass && ($item->id ?? null) === $inside[0]) {
                    $found = $item;
                } elseif ($child instanceof \stdClass) {
                    $look($child->content ?? null);
                }
            }
        };
        $look($value instanceof \stdClass ? $value->content ?? null : $value);
        if (!$found instanceof \stdClass || !isset($inside[1])) {
            return $found;
        }

        return self::inside($found->fields->{$inside[1]} ?? null, array_slice($inside, 2));
    }

    /**
     * A top-level Field's value with $after at this path. Input objects are never changed.
     *
     * @throws ContentError when $after cannot go there
     */
    public function write(mixed $value, mixed $after): mixed
    {
        if (!$this->isInsideSections()) {
            return $after;
        }
        $sections = self::sections($value) ?? throw new ContentError("$this->field holds no Sections");
        if ($this->section === null) {
            return self::stack(self::reorder($sections, $after));
        }
        if ($this->part === null) {
            if ($after === null) {
                unset($sections[$this->section]);
            } elseif (!$after instanceof \stdClass || ($after->id ?? null) !== $this->section) {
                throw new ContentError("must be a Section with the id $this->section, or null to remove it");
            } else {
                $sections[$this->section] = $after;
            }

            return self::stack($sections);
        }
        $section = isset($sections[$this->section]) ? clone $sections[$this->section] : throw new ContentError("$this->field has no Section $this->section");
        if (isset(self::SECTION_KEYS[$this->part])) {
            $section->{self::SECTION_KEYS[$this->part]} = $after;
        } else {
            $section->fields = $section->fields instanceof \stdClass ? clone $section->fields : new \stdClass();
            $section->fields->{$this->part} = $after;
        }
        $sections[$this->section] = $section;

        return self::stack($sections);
    }

    /**
     * A top-level Field's value that reads as $value at this path, for working out what a later write
     * below this path does to it.
     */
    public function seed(mixed $value): mixed
    {
        return match (true) {
            !$this->isInsideSections() => $value,
            $this->part === self::ORDER => self::stack(array_map(
                static fn (string $id) => (object) ['id' => $id],
                is_array($value) ? array_values(array_filter($value, 'is_string')) : [],
            )),
            $this->part === null => $value === null ? null : [$value],
            default => throw new \LogicException("Nothing is written below $this->path."),
        };
    }

    /** @return array<string, \stdClass>|null the Sections by ID, or null when $value is no stack of Sections */
    private static function sections(mixed $value): ?array
    {
        if ($value === null) {
            return [];
        }
        if (!is_array($value)) {
            return null;
        }
        $sections = [];
        foreach ($value as $section) {
            $id = $section instanceof \stdClass ? $section->id ?? null : null;
            if (!is_string($id)) {
                return null;
            }
            $sections[$id] = $section;
        }

        return $sections;
    }

    /**
     * @param array<\stdClass> $sections
     * @return list<\stdClass>|null the stored value: an empty stack is null
     */
    private static function stack(array $sections): ?array
    {
        return $sections === [] ? null : array_values($sections);
    }

    /**
     * @param array<string, \stdClass> $sections
     * @return array<string, \stdClass>
     */
    private function reorder(array $sections, mixed $order): array
    {
        if (!is_array($order) || !array_is_list($order)) {
            throw new ContentError("must be a list of the Section IDs of $this->field");
        }
        $listed = array_count_values(array_filter($order, 'is_string'));
        $problems = array_filter([
            'missing' => array_keys(array_diff_key($sections, $listed)),
            'unknown' => array_keys(array_diff_key($listed, $sections)),
            'twice' => array_keys(array_filter($listed, static fn (int $count) => $count > 1)),
            'not an ID' => array_map(static fn (mixed $id) => (string) json_encode($id), array_filter($order, static fn (mixed $id) => !is_string($id))),
        ]);
        if ($problems !== []) {
            $said = array_map(static fn (string $what, array $ids) => "$what " . implode(', ', $ids), array_keys($problems), $problems);
            throw new ContentError("must list each Section of $this->field once; " . implode('; ', $said));
        }
        $reordered = [];
        foreach ($order as $id) {
            /** @var string $id */
            $reordered[$id] = $sections[$id];
        }

        return $reordered;
    }
}
