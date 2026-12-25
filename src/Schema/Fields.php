<?php

declare(strict_types=1);

namespace Leporello\Schema;

/**
 * The Fields of a Template, a Section type, an Embed or a list item, in declared order. Their values
 * sit in one object with a key for every Field, `null` for an empty one.
 *
 * @phpstan-import-type Problem from Field
 * @phpstan-import-type SchemaProblem from Site
 */
final readonly class Fields
{
    /** A Field name is a template's property name and a segment of a Field path. */
    private const string NAME = '/\A[a-z][a-zA-Z0-9]*\z/';

    /**
     * @param list<Field> $fields in declared order
     * @param array<string, Field> $byName the first Field of each name
     */
    private function __construct(
        private array $fields,
        private array $byName,
    ) {}

    public static function of(Field ...$fields): self
    {
        $byName = [];
        foreach ($fields as $field) {
            $byName[$field->name] ??= $field;
        }

        return new self(array_values($fields), $byName);
    }

    /**
     * What breaks the Schema's rules in these Fields: names that are invalid, reserved or used twice,
     * and each Field's own configuration.
     *
     * @param string $at the owner's path in the Schema
     * @param string $owner as a problem names it: "the Template termin"
     * @param array<string, string> $reserved names the owner's typed class uses already => what for
     * @param bool $defaults whether the owner is a Template, whose new Pages start with what a Field declares
     * @return list<SchemaProblem>
     */
    public function schemaProblems(string $at, Site $site, string $owner, array $reserved = [], bool $defaults = false): array
    {
        $problems = [];
        $seen = [];
        foreach ($this->fields as $field) {
            $path = "$at/$field->name";
            $problems = [...$problems, ...match (true) {
                preg_match(self::NAME, $field->name) !== 1 => [['path' => $path, 'message' => 'is not a valid Field name: use letters and digits, starting with a lower-case letter']],
                isset($reserved[$field->name]) => [['path' => $path, 'message' => "is the name of {$reserved[$field->name]}; choose another name"]],
                !$defaults && $field->start(new \DateTimeImmutable()) !== null => [['path' => $path, 'message' => 'has a default, which only a Field of a Template can have: a new Page starts with it']],
                isset($seen[$field->name]) => [['path' => $path, 'message' => "is declared twice; each Field of $owner needs its own name"]],
                default => $field->schemaProblems($path, $site),
            }];
            $seen[$field->name] = true;
        }

        return $problems;
    }

    public function get(string $name): ?Field
    {
        return $this->byName[$name] ?? null;
    }

    /** @return list<Field> in declared order */
    public function all(): array
    {
        return $this->fields;
    }

    /**
     * @param string $owner what the Fields belong to, as a problem names it: "the Template termin"
     * @return list<Problem>
     */
    public function problem(string $name, mixed $value, string $path, Site $site, string $owner): array
    {
        return isset($this->byName[$name])
            ? $this->byName[$name]->problems($value, $path, $site)
            : [['field' => $path, 'message' => "is not a Field of $owner"]];
    }

    /**
     * What is wrong with all the values of one object of Fields.
     *
     * @param string $at the path the Field names are appended to, '' for a Page's own Fields
     * @param array<string, list<string>> $found problems found before the values could be read, which replace checking them
     * @return list<Problem>
     */
    public function problems(mixed $values, string $at, Site $site, string $owner, array $found = []): array
    {
        if (!$values instanceof \stdClass) {
            return [['field' => $at, 'message' => 'fields must be an object with a key for each Field']];
        }
        $values = get_object_vars($values);
        $problems = [];
        foreach ([...array_keys($this->byName), ...array_keys(array_diff_key($values, $this->byName))] as $name) {
            $name = (string) $name;
            $path = $at === '' ? $name : "$at/$name";
            if (isset($found[$name])) {
                $here = array_map(static fn (string $message) => ['field' => $path, 'message' => $message], $found[$name]);
            } else {
                // Content written before the Schema gained a Field has no key for it, which is an empty value.
                $here = $this->problem($name, $values[$name] ?? null, $path, $site, $owner);
            }
            array_push($problems, ...$here);
        }

        return $problems;
    }

    /** @return list<array<string, mixed>> */
    public function toDump(): array
    {
        return array_map(static fn (Field $field) => $field->toDump(), $this->fields);
    }
}
