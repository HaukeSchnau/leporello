<?php

declare(strict_types=1);

namespace Leporello\Forms;

/**
 * What a visitor answered, as a person reads it: each of the form's Fields with its label, a select's
 * option by its label and a ticked toggle as "Ja". The notification mail, the panel and the CSV
 * export all show submissions through here.
 *
 * @phpstan-type Answer array{name: string, label: string, type: string, value: ?string}
 */
final class Answers
{
    /**
     * @param list<array<string, mixed>> $fields the form's Fields in the dump
     * @param array<string, mixed> $values by Field name, as the submission stores them
     * @return list<Answer> in the form's order, `null` for an empty Field; then what is stored under a name the form no longer has
     */
    public static function of(array $fields, array $values): array
    {
        $answers = [];
        foreach ($fields as $field) {
            $name = is_string($field['name'] ?? null) ? $field['name'] : '';
            $value = $values[$name] ?? null;
            $shown = $field['type'] === 'select' && is_string($value) ? self::optionLabel($field, $value) : self::shown($value);
            $answers[] = [
                'name' => $name,
                'label' => is_string($field['label'] ?? null) ? $field['label'] : $name,
                'type' => is_string($field['type']) ? $field['type'] : 'text',
                'value' => $shown,
            ];
            unset($values[$name]);
        }
        foreach ($values as $name => $value) {
            $answers[] = ['name' => $name, 'label' => $name, 'type' => 'text', 'value' => self::shown($value)];
        }

        return $answers;
    }

    private static function shown(mixed $value): ?string
    {
        return $value === true ? 'Ja' : (is_string($value) ? $value : null);
    }

    /** @param array<string, mixed> $field a select's dump entry */
    private static function optionLabel(array $field, string $value): string
    {
        foreach (is_array($field['options'] ?? null) ? $field['options'] : [] as $option) {
            if (is_array($option) && ($option['value'] ?? null) === $value && is_string($option['label'] ?? null)) {
                return $option['label'];
            }
        }

        return $value;
    }
}
