<?php

declare(strict_types=1);

namespace Leporello\Mcp;

/**
 * JSON Schema pieces the tools build their schemas from. Each spelling is one the MCP Inspector's
 * strict portability check accepts: one `type` per schema, `anyOf` for a union.
 */
final class JsonSchema
{
    /**
     * An object that requires every property but the optional ones, and allows no other.
     *
     * @param array<string, mixed> $properties
     * @param list<string> $optional
     * @return array<string, mixed>
     */
    public static function object(array $properties, array $optional = []): array
    {
        return ['type' => 'object', 'properties' => $properties, 'required' => array_values(array_diff(array_keys($properties), $optional)), 'additionalProperties' => false];
    }

    /**
     * @param array<mixed> $schema
     * @return array<string, mixed>
     */
    public static function nullable(array $schema): array
    {
        return ['anyOf' => [$schema, ['type' => 'null']]];
    }

    /** @return array<string, mixed> any JSON value */
    public static function any(): array
    {
        return ['anyOf' => array_map(static fn (string $type): array => ['type' => $type], ['string', 'number', 'boolean', 'object', 'array', 'null'])];
    }
}
