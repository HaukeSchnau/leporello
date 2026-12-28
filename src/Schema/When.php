<?php

declare(strict_types=1);

namespace Leporello\Schema;

/**
 * When a Field shows: while a select or a toggle above it, among the same Fields, holds one of some values, or
 * while a link, pages, an image or a file above it is filled.
 *
 * While it doesn't, the Field is hidden: it keeps its value, but nothing checks it, asks for it, wants it
 * translated or shows it, until it shows again. `Fields` and everything that reads the dump ask
 * hidden() here, and the panel's `Dump.hidden` says the same.
 */
final readonly class When
{
    /** @param ?list<string|bool> $values null for any value at all */
    public function __construct(public string $field, public ?array $values) {}

    /** @return array{field: string, is: list<string|bool>}|array{field: string, filled: true} */
    public function toDump(): array
    {
        return ['field' => $this->field] + ($this->values === null ? ['filled' => true] : ['is' => $this->values]);
    }

    /**
     * The names of the hidden Fields of one Page, Section, list item or Embed.
     *
     * @param array<array<mixed>> $fields each Field's dump entry, or as much of it as its `when`, by name in declared
     *     order. That order settles a chain in one pass, because a Field only follows one above it.
     * @param \stdClass $values the values of all of them
     * @return array<true> by name
     */
    public static function hidden(array $fields, \stdClass $values): array
    {
        $hidden = [];
        foreach ($fields as $name => $field) {
            $when = $field['when'] ?? null;
            if (!is_array($when) || !is_string($when['field'] ?? null)) {
                continue;
            }
            $value = $values->{$when['field']} ?? null;
            $is = $when['is'] ?? null;
            // A toggle nobody touched is off. A select with several options holds a list.
            $holds = is_array($is)
                ? array_filter(is_array($value) ? $value : [$value ?? false], static fn (mixed $one): bool => in_array($one, $is, true)) !== []
                : $value !== null;
            if (!$holds || isset($hidden[$when['field']])) {
                $hidden[$name] = true;
            }
        }

        return $hidden;
    }
}
