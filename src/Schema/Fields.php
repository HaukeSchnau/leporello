<?php

declare(strict_types=1);

namespace Leporello\Schema;

/**
 * The Fields of a Template, a Section type, an Embed or a list item, in declared order. Their values
 * sit in one object with a key for every Field, `null` for an empty one.
 *
 * @phpstan-import-type Problem from Field
 */
final readonly class Fields
{
    /** @param array<string, Field> $byName in declared order */
    private function __construct(private array $byName) {}

    public static function of(Field ...$fields): self
    {
        $byName = [];
        foreach ($fields as $field) {
            $byName[$field->name] = $field;
        }

        return new self($byName);
    }

    public function get(string $name): ?Field
    {
        return $this->byName[$name] ?? null;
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
            } elseif (!array_key_exists($name, $values)) {
                $here = [['field' => $path, 'message' => 'is missing; an empty value is stored as null']];
            } else {
                $here = $this->problem($name, $values[$name], $path, $site, $owner);
            }
            array_push($problems, ...$here);
        }

        return $problems;
    }

    /** @return list<array<string, mixed>> */
    public function toDump(): array
    {
        return array_values(array_map(static fn (Field $field) => $field->toDump(), $this->byName));
    }
}
