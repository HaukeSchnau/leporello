<?php

declare(strict_types=1);

namespace Leporello\Schema;

/**
 * What a custom Field type's value looks like, as JSON Schema. Only the keywords below are read,
 * because the panel builds an editing form from them: each node has one `type`, and objects and
 * lists say what they hold. A keyword outside the set is a SchemaError, so PHP and the panel never
 * read the same shape two ways.
 */
final readonly class ValueShape
{
    /** The keywords each type reads, beside `type`, `title` and `description`. */
    private const array KEYWORDS = [
        'string' => ['minLength', 'maxLength', 'pattern', 'enum'],
        'number' => ['minimum', 'maximum'],
        'integer' => ['minimum', 'maximum'],
        'boolean' => [],
        'object' => ['properties', 'required', 'additionalProperties'],
        'array' => ['items', 'minItems', 'maxItems'],
    ];

    /** @param array<string, mixed> $node a checked node: `properties` maps names to nodes, `items` is a node */
    private function __construct(private array $node) {}

    /**
     * @param array<mixed> $shape the JSON Schema, written as a PHP array
     * @param string $owner what the shape belongs to, as an error names it
     * @throws SchemaError when the shape uses a keyword outside the set or a keyword's value is wrong
     */
    public static function of(array $shape, string $owner): self
    {
        return new self(self::parse($shape, $owner, ''));
    }

    /**
     * What is wrong with a value that is not `null`. An empty string or list is never stored: an
     * empty value is `null`.
     *
     * @return list<string>
     */
    public function problems(mixed $value): array
    {
        return $value === '' || $value === []
            ? ['is empty; an empty value is stored as null']
            : self::check($this->node, $value, '');
    }

    /** @return array<string, mixed> the shape as JSON Schema; `properties` stays an object even when empty */
    public function toDump(): array
    {
        return self::dump($this->node);
    }

    /**
     * @param string $at where the node sits in the shape, as `properties.von.items`
     * @return array<string, mixed>
     */
    private static function parse(mixed $node, string $owner, string $at): array
    {
        $fail = static fn (string $message) => new SchemaError("The shape of $owner" . ($at === '' ? '' : " at $at") . ": $message");
        if (!is_array($node) || !is_string($node['type'] ?? null)) {
            throw $fail('needs a type, one of ' . implode(', ', array_keys(self::KEYWORDS)) . '.');
        }
        $type = $node['type'];
        if (!isset(self::KEYWORDS[$type])) {
            throw $fail("type $type is not one of " . implode(', ', array_keys(self::KEYWORDS)) . '.');
        }
        $known = ['type', 'title', 'description', ...self::KEYWORDS[$type]];
        foreach (array_keys($node) as $keyword) {
            if (!in_array($keyword, $known, true)) {
                throw $fail("$keyword is not a keyword Leporello reads for a $type; it reads " . implode(', ', $known) . '.');
            }
        }
        $inner = static fn (string $key) => $at === '' ? $key : "$at.$key";
        foreach ($node as $keyword => $value) {
            $wrong = match ($keyword) {
                'title', 'description' => !is_string($value),
                'minLength', 'maxLength', 'minItems', 'maxItems' => !is_int($value) || $value < 0,
                'minimum', 'maximum' => !is_int($value) && !is_float($value),
                'pattern' => !is_string($value) || @preg_match(self::regex($value), '') === false,
                'enum' => !is_array($value) || !array_is_list($value) || $value === [] || array_filter($value, is_string(...)) !== $value,
                'required' => !is_array($value) || !array_is_list($value) || array_filter($value, is_string(...)) !== $value,
                'additionalProperties' => !is_bool($value),
                'properties' => !is_array($value) || ($value !== [] && array_is_list($value)),
                default => false,
            };
            if ($wrong) {
                throw $fail(match ($keyword) {
                    'title', 'description' => "$keyword must be a string.",
                    'minimum', 'maximum' => "$keyword must be a number.",
                    'pattern' => 'pattern must be a regular expression that compiles, got ' . self::show($value) . '.',
                    'enum' => 'enum must be a non-empty list of strings.',
                    'required' => 'required must be a list of property names.',
                    'additionalProperties' => 'additionalProperties must be true or false.',
                    'properties' => 'properties must map each property name to its shape.',
                    default => "$keyword must be a whole number of at least 0.",
                });
            }
        }
        $properties = [];
        foreach (is_array($node['properties'] ?? null) ? $node['properties'] : [] as $name => $property) {
            $properties[$name] = self::parse($property, $owner, $inner("properties.$name"));
        }
        if (isset($node['properties'])) {
            $node['properties'] = $properties;
        }
        foreach (is_array($node['required'] ?? null) ? $node['required'] : [] as $name) {
            if (is_string($name) && !isset($properties[$name])) {
                throw $fail("required: $name is not one of its properties.");
            }
        }
        if ($type === 'array') {
            if (!isset($node['items'])) {
                throw $fail('a list needs items, the shape of each item.');
            }
            $node['items'] = self::parse($node['items'], $owner, $inner('items'));
        }

        /** @var array<string, mixed> $node keyed by the keywords checked above */
        return $node;
    }

    /**
     * @param array<string, mixed> $node
     * @param string $at where the value sits, as `zeiten[0].von`
     * @return list<string>
     */
    private static function check(array $node, mixed $value, string $at): array
    {
        $problems = self::valueProblems($node, $value, $at);
        if ($problems !== null) {
            return array_map(static fn (string $message) => ($at === '' ? '' : "$at: ") . $message, $problems);
        }
        $inner = static fn (string|int $key) => is_int($key) ? "{$at}[$key]" : ($at === '' ? $key : "$at.$key");
        $problems = [];
        if ($value instanceof \stdClass) {
            /** @var array<string, array<string, mixed>> $properties */
            $properties = $node['properties'] ?? [];
            $values = get_object_vars($value);
            foreach (is_array($node['required'] ?? null) ? $node['required'] : [] as $name) {
                if (is_string($name) && !array_key_exists($name, $values)) {
                    $problems[] = $inner($name) . ': is required';
                }
            }
            foreach ($values as $name => $property) {
                if (isset($properties[$name])) {
                    array_push($problems, ...self::check($properties[$name], $property, $inner($name)));
                } elseif (($node['additionalProperties'] ?? true) === false) {
                    $problems[] = $inner($name) . ': is not a property of the shape';
                }
            }
        } elseif (is_array($value) && is_array($node['items'] ?? null)) {
            /** @var array<string, mixed> $items */
            $items = $node['items'];
            foreach ($value as $i => $item) {
                array_push($problems, ...self::check($items, $item, $inner($i)));
            }
        }

        return $problems;
    }

    /**
     * What is wrong with the value itself, before any properties or items are looked at.
     *
     * @param array<string, mixed> $node
     * @return list<string>|null null when the value is an object or a list whose own rules hold, so its contents are checked next
     */
    private static function valueProblems(array $node, mixed $value, string $at): ?array
    {
        $rule = static fn (string $keyword): int|float|null => is_int($node[$keyword] ?? null) || is_float($node[$keyword] ?? null) ? $node[$keyword] : null;
        $problems = [];
        switch ($node['type']) {
            case 'string':
                if (!is_string($value)) {
                    return ['must be a string, got ' . self::show($value)];
                }
                $length = mb_strlen($value);
                if ($rule('minLength') !== null && $length < $rule('minLength')) {
                    $problems[] = "at least {$rule('minLength')} characters, got $length";
                }
                if ($rule('maxLength') !== null && $length > $rule('maxLength')) {
                    $problems[] = "at most {$rule('maxLength')} characters, got $length";
                }
                if (is_string($node['pattern'] ?? null) && preg_match(self::regex($node['pattern']), $value) !== 1) {
                    $problems[] = "must match {$node['pattern']}, got " . self::show($value);
                }
                if (is_array($node['enum'] ?? null) && !in_array($value, $node['enum'], true)) {
                    $problems[] = 'must be one of ' . implode(', ', array_map(self::show(...), $node['enum'])) . ', got ' . self::show($value);
                }

                return $problems;
            case 'number':
            case 'integer':
                // JSON has one number type, so 3.0 is a whole number.
                $fits = (is_int($value) || is_float($value))
                    && ($node['type'] === 'number' || (is_finite((float) $value) && floor((float) $value) === (float) $value));
                if (!$fits) {
                    return [($node['type'] === 'number' ? 'must be a number' : 'must be a whole number') . ', got ' . self::show($value)];
                }
                if ($rule('minimum') !== null && $value < $rule('minimum')) {
                    $problems[] = "at least {$rule('minimum')}, got " . self::show($value);
                }
                if ($rule('maximum') !== null && $value > $rule('maximum')) {
                    $problems[] = "at most {$rule('maximum')}, got " . self::show($value);
                }

                return $problems;
            case 'boolean':
                return is_bool($value) ? [] : ['must be true or false, got ' . self::show($value)];
            case 'object':
                return $value instanceof \stdClass ? null : ['must be an object, got ' . self::show($value)];
            default:
                if (!is_array($value) || !array_is_list($value)) {
                    return ['must be a list, got ' . self::show($value)];
                }
                $count = count($value);
                if ($rule('minItems') !== null && $count < $rule('minItems')) {
                    $problems[] = "at least {$rule('minItems')} items, got $count";
                }
                if ($rule('maxItems') !== null && $count > $rule('maxItems')) {
                    $problems[] = "at most {$rule('maxItems')} items, got $count";
                }

                return $problems === [] ? null : $problems;
        }
    }

    /**
     * @param array<string, mixed> $node
     * @return array<string, mixed>
     */
    private static function dump(array $node): array
    {
        if (is_array($node['properties'] ?? null)) {
            /** @var array<string, array<string, mixed>> $properties */
            $properties = $node['properties'];
            $node['properties'] = (object) array_map(self::dump(...), $properties);
        }
        if (is_array($node['items'] ?? null)) {
            /** @var array<string, mixed> $items */
            $items = $node['items'];
            $node['items'] = self::dump($items);
        }

        return $node;
    }

    /** A JSON Schema pattern as PCRE: unanchored, matched by code point. Braces as delimiters nest, so `\d{4}` needs no escaping. */
    private static function regex(string $pattern): string
    {
        return '{' . $pattern . '}u';
    }

    private static function show(mixed $value): string
    {
        $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE);

        return $json === false ? '?' : $json;
    }
}
