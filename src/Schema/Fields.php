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
    /** How a problem says that a value has no Field, as when an update of the Site removed it. */
    public const string UNKNOWN = 'is not a Field of';

    /** A Field name is a template's property name and a segment of a Field path. */
    private const string NAME = '/\A[a-z][a-zA-Z0-9]*\z/';

    /**
     * @param list<Field> $fields in declared order
     * @param array<string, Field> $byName the first Field of each name
     * @param array<string, array{when: null|array{field: string, is: list<string|bool>}|array{field: string, filled: true}}> $conditions when each Field shows
     */
    private function __construct(
        private array $fields,
        private array $byName,
        private array $conditions,
    ) {}

    public static function of(Field ...$fields): self
    {
        $byName = [];
        foreach ($fields as $field) {
            $byName[$field->name] ??= $field;
        }

        return new self(array_values($fields), $byName, array_map(static fn (Field $field): array => ['when' => $field->condition()?->toDump()], $byName));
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
                !$defaults && $field->isSetting() => [['path' => $path, 'message' => 'is a setting, which only a Field of a Template can be: the panel shows it beside the address of a Page']],
                $field->isSetting() && $field instanceof Sections => [['path' => $path, 'message' => 'is a sections Field, which is the body of the Page and no setting']],
                !$defaults && $field->start(new \DateTimeImmutable()) !== null => [['path' => $path, 'message' => 'has a default, which only a Field of a Template can have: a new Page starts with it']],
                isset($seen[$field->name]) => [['path' => $path, 'message' => "is declared twice; each Field of $owner needs its own name"]],
                default => [...$this->conditionProblems($field, $path, $seen), ...$this->startProblems($field, $path, $seen), ...$this->descriptionProblems($field, $path), ...$field->schemaProblems($path, $site)],
            }];
            $seen[$field->name] = true;
        }

        return [...$problems, ...$this->groupProblems($at)];
    }

    /**
     * What is wrong with the headings: one that other Fields interrupt would stand twice in the form.
     *
     * @return list<SchemaProblem>
     */
    private function groupProblems(string $at): array
    {
        $problems = [];
        foreach ([false, true] as $setting) {
            [$seen, $last] = [[], null];
            foreach (array_filter($this->fields, static fn (Field $field): bool => $field->isSetting() === $setting) as $field) {
                $heading = $field->heading();
                if ($heading !== null && $heading !== $last && isset($seen[$heading])) {
                    $problems[] = ['path' => "$at/$field->name", 'message' => "is in the group $heading, which other Fields interrupt; put the Fields of a group one after the other"];
                }
                $last = $heading;
                $seen[$heading ?? ''] = true;
            }
        }

        return $problems;
    }

    /**
     * What is wrong with the start that a date is the end of.
     *
     * @param array<string, true> $above the names of the Fields above it
     * @return list<SchemaProblem>
     */
    private function startProblems(Field $field, string $path, array $above): array
    {
        $start = $field instanceof Date ? $field->startField() : null;

        return $start === null || (isset($above[$start]) && $this->byName[$start] instanceof Date)
            ? []
            : [['path' => $path, 'message' => "comes after $start, which is no date above it among the same Fields"]];
    }

    /**
     * What is wrong with the Field that describes an image.
     *
     * @return list<SchemaProblem>
     */
    private function descriptionProblems(Field $field, string $path): array
    {
        if (!$field instanceof Image || $field->descriptionField() === null) {
            return [];
        }
        $by = $field->descriptionField();
        $message = match (true) {
            !($this->byName[$by] ?? null) instanceof Text => "is described by $by, which is no text among the same Fields",
            $field->requiresAlt() => "is described by $by, so it needs no alt text of its own: call required() on $by in place of requireAlt() here",
            default => null,
        };

        return $message === null ? [] : [['path' => $path, 'message' => $message]];
    }

    /**
     * What is wrong with when a Field shows.
     *
     * @param array<string, true> $above the names of the Fields above it
     * @return list<SchemaProblem>
     */
    private function conditionProblems(Field $field, string $path, array $above): array
    {
        $when = $field->condition();
        if ($when === null) {
            return [];
        }
        $on = isset($above[$when->field]) ? $this->byName[$when->field] : null;
        $wrong = match (true) {
            $when->values === null => [],
            $on instanceof Select => array_diff(array_filter($when->values, is_string(...)), $on->values()) + array_filter($when->values, is_bool(...)),
            $on instanceof Toggle => array_filter($when->values, is_string(...)),
            default => [],
        };
        $message = match (true) {
            $field instanceof Sections => 'is a sections Field, which always shows: call when() on the Fields of its Section types',
            $when->values === null => $on instanceof Link || $on instanceof Pages || $on instanceof Image || $on instanceof File ? null : "shows once $when->field is filled, which is no link, pages, image or file above it among the same Fields",
            !$on instanceof Select && !$on instanceof Toggle => "shows by $when->field, which is no select and no toggle above it among the same Fields",
            $when->values === [] => "names no value of $when->field to show at, as in when('$when->field', " . ($on instanceof Toggle ? 'true' : "'" . ($on->values()[0] ?? '') . "'") . ')',
            $wrong !== [] => "shows when $when->field is " . implode(' or ', array_map(json_encode(...), $wrong)) . ', which it never is',
            default => null,
        };

        return $message === null ? [] : [['path' => $path, 'message' => $message]];
    }

    /** @return array<true> the names of the Fields that $values hides (When) */
    public function hidden(\stdClass $values): array
    {
        return When::hidden($this->conditions, $values);
    }

    /**
     * @param list<string> $names
     * @return list<string> $names, every Field that shows or hides by one of them, and every end of a start among them
     */
    public function withDependents(array $names): array
    {
        foreach ($this->byName as $name => $field) {
            if ($field instanceof Date && in_array($field->startField(), $names, true) && !in_array($name, $names, true)) {
                $names[] = $name;
            }
        }
        foreach ($this->conditions as $name => ['when' => $when]) {
            if ($when !== null && in_array($when['field'], $names, true) && !in_array($name, $names, true)) {
                $names[] = $name;
            }
        }

        return $names;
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
     * What is wrong with one Field among $values. Nothing is wrong with a hidden one.
     *
     * @param string $owner what the Fields belong to, as a problem names it: "the Template termin"
     * @return list<Problem>
     */
    public function problem(string $name, \stdClass $values, string $path, Site $site, string $owner): array
    {
        return match (true) {
            !isset($this->byName[$name]) => [['field' => $path, 'message' => self::UNKNOWN . " $owner"]],
            isset($this->hidden($values)[$name]) => [],
            // Content written before the Schema gained a Field has no key for it, which is an empty value.
            default => $this->byName[$name]->problems($values->{$name} ?? null, $path, $site) ?: $this->orderProblem($this->byName[$name], $values, $path),
        };
    }

    /** @return list<Problem> that an end lies before its start */
    private function orderProblem(Field $field, \stdClass $values, string $path): array
    {
        $start = $field instanceof Date ? $field->startField() : null;
        if (!$field instanceof Date || $start === null || isset($this->hidden($values)[$start])) {
            return [];
        }
        $message = $field->beforeStart($values->{$field->name} ?? null, $values->{$start} ?? null);

        return $message === null ? [] : [['field' => $path, 'message' => $message]];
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
        $problems = [];
        foreach ([...array_keys($this->byName), ...array_keys(array_diff_key(get_object_vars($values), $this->byName))] as $name) {
            $name = (string) $name;
            $path = $at === '' ? $name : "$at/$name";
            if (isset($found[$name])) {
                $here = array_map(static fn (string $message) => ['field' => $path, 'message' => $message], $found[$name]);
            } else {
                $here = $this->problem($name, $values, $path, $site, $owner);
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
