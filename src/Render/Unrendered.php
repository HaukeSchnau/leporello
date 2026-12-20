<?php

declare(strict_types=1);

namespace Leporello\Render;

/**
 * The base of the typed classes for Sections, list items and Embeds, whose Fields templates
 * cannot read yet. Their generated classes already declare those Fields, so PHPStan checks a
 * template against them.
 */
abstract readonly class Unrendered
{
    public function __get(string $name): never
    {
        throw new \LogicException("Reading $name: rendering Sections, list items and Embeds is not built yet.");
    }
}
