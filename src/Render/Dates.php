<?php

declare(strict_types=1);

namespace Leporello\Render;

/**
 * Leporello's date helpers, the only way a template reads the clock. A render reads it once, so
 * every part of a Page sees the same instant. `check` flags templates that read it any other way.
 */
final readonly class Dates
{
    public function __construct(private \DateTimeImmutable $now) {}

    /** The instant of this render, in UTC. */
    public function now(): \DateTimeImmutable
    {
        return $this->now;
    }
}
