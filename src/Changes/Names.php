<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\Content\Ids;
use Leporello\Schema\Colour;
use Leporello\Schema\Date;
use Leporello\Schema\Email;
use Leporello\Schema\Field;
use Leporello\Schema\File;
use Leporello\Schema\Image;
use Leporello\Schema\Items;
use Leporello\Schema\Link;
use Leporello\Schema\Number;
use Leporello\Schema\Pages;
use Leporello\Schema\RichText;
use Leporello\Schema\Select;
use Leporello\Schema\Site;
use Leporello\Schema\Tel;
use Leporello\Schema\Text;
use Leporello\Schema\Time;
use Leporello\Schema\Toggle;

/**
 * What a Section, a list's entry and a value are called: by what stands in them. The panel names them the same way
 * (panel/src/Names.ts).
 */
final readonly class Names
{
    private const int NAME = 40;

    private const array MONTHS = ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];

    /** @param \Closure(string): ?string $titleOf the title of the Page or file with an ID, null when nothing says it */
    public function __construct(private Site $schema, private \Closure $titleOf) {}

    /**
     * What a Section says first, and the Field that does, or null when it says nothing: then its type has to do.
     *
     * @return ?array{string, string}
     */
    public function ofSection(\stdClass $section): ?array
    {
        $type = $section->type ?? null;
        $values = $section->fields ?? null;

        return is_string($type) && $this->schema->hasSectionType($type) && $values instanceof \stdClass
            ? $this->firstText($this->schema->sectionType($type)->allFields(), $values)
            : null;
    }

    /**
     * The Field that names an entry with these $values, and what it says: its first text, else what it leads to,
     * else what else it holds.
     *
     * @param list<Field> $fields
     * @return ?array{string, string}
     */
    public function ofEntry(array $fields, \stdClass $values): ?array
    {
        $first = array_values(array_filter($fields, static fn (Field $field): bool => $field instanceof Text || $field instanceof RichText))[0] ?? null;
        $named = $first === null ? null : $this->firstText([$first], $values);
        if ($named !== null) {
            return $named;
        }
        foreach ($fields as $field) {
            $value = $values->{$field->name} ?? null;
            $led = $field instanceof Image || $field instanceof File || $field instanceof Link || $field instanceof Pages ? $this->leadsTo($value) : null;
            if ($led !== null) {
                return [$field->name, $led];
            }
        }
        $named = $this->firstText($fields, $values);
        foreach ($named === null ? $fields : [] as $field) {
            $value = $values->{$field->name} ?? null;
            if ($value !== null && ($field instanceof Link || $field instanceof Select || $field instanceof Date || $field instanceof Email || $field instanceof Tel || $field instanceof Time)) {
                return [$field->name, trim((string) $this->said($field, $value), '„“')];
            }
        }

        return $named;
    }

    /**
     * @param list<Field> $fields
     * @return ?array{string, string}
     */
    private function firstText(array $fields, \stdClass $values): ?array
    {
        foreach ($fields as $field) {
            $value = $values->{$field->name} ?? null;
            $text = match (true) {
                $field instanceof Text && is_string($value) => $value,
                $field instanceof RichText => RichTextWords::of($value)->opening(),
                default => null,
            };
            if ($text !== null && trim($text) !== '') {
                return [$field->name, TextWords::short($text, self::NAME)];
            }
        }

        return null;
    }

    /** The titles of what a reference or a list of them leads to, or null when it leads to nothing with a title. */
    private function leadsTo(mixed $value): ?string
    {
        $titles = [];
        foreach (is_array($value) ? $value : [$value] as $one) {
            $id = is_string($one) ? Link::reference($one)[0] ?? null : null;
            $title = $id === null ? null : ($this->titleOf)($id);
            array_push($titles, ...($title === null ? [] : [$title]));
        }

        return $titles === [] ? null : TextWords::short(implode(', ', $titles), self::NAME);
    }

    /** A Page or a file by its title, or an address as people write it: what a link „führt zu“. */
    public function target(string $href): string
    {
        $id = Link::reference($href)[0] ?? null;
        if ($id === null) {
            return TextWords::quoted((string) preg_replace('~\A(?:https?://(?:www\.)?|mailto:|tel:)|/\z~', '', $href));
        }
        $title = ($this->titleOf)($id);
        $isFile = Ids::isMedia($id);

        return match (true) {
            $title === null => $isFile ? 'einer gelöschten Datei' : 'einer gelöschten Seite',
            $isFile => TextWords::quoted($title),
            default => 'Seite ' . TextWords::quoted($title) . (str_contains($href, '#') ? ', einem Abschnitt darin' : ''),
        };
    }

    /** A value that isn't empty as a person reads it, or null for one no few words say. */
    public function said(Field $field, mixed $value): ?string
    {
        return match (true) {
            $field instanceof Toggle => $value === true ? 'an' : 'aus',
            $field instanceof Select || $field instanceof Colour => implode(', ', array_map(fn (string $one): string => TextWords::quoted($field->labelOf($one) ?? $one), array_filter(is_array($value) ? $value : [$value], is_string(...)))),
            $field instanceof Date && is_string($value) => self::date($value),
            $field instanceof Time && is_string($value) => "$value Uhr",
            $field instanceof Number && (is_int($value) || is_float($value)) => str_replace('.', ',', (string) $value) . (($unit = $field->toDump()['unit'] ?? null) === null || !is_string($unit) ? '' : " $unit"),
            $field instanceof Image || $field instanceof File => is_string($value) ? (($title = ($this->titleOf)($value)) === null ? ($field instanceof Image ? 'Foto ohne Titel' : 'Datei ohne Titel') : TextWords::quoted($title)) : null,
            $field instanceof Link && is_string($value) => str_replace('einer gelöschten', 'eine gelöschte', $this->target($value)),
            $field instanceof Pages && is_array($value) => implode(', ', array_map(fn (string $id): string => TextWords::quoted(($this->titleOf)($id) ?? 'gelöschte Seite'), array_filter($value, is_string(...)))),
            $field instanceof RichText => ($opening = RichTextWords::of($value)->opening()) === null ? null : TextWords::quoted($opening),
            $field instanceof Items => is_array($value) ? (count($value) === 1 ? '1 Eintrag' : count($value) . ' Einträge') : null,
            is_string($value) => TextWords::quoted($value),
            default => null,
        };
    }

    private static function date(string $value): string
    {
        if (preg_match('/\A(\d{4})-(\d\d)-(\d\d)(?:T(\d\d):(\d\d))?\z/', $value, $part) !== 1) {
            return $value;
        }

        return (int) $part[3] . '. ' . (self::MONTHS[(int) $part[2] - 1] ?? '') . " $part[1]" . (isset($part[4], $part[5]) ? ", $part[4]:$part[5] Uhr" : '');
    }
}
