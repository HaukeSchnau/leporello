<?php

declare(strict_types=1);

namespace Leporello\Render;

/** A Page as one render made it. */
final readonly class Rendered
{
    /** @param bool $hasForm whether it holds a form that takes posts, which the HTML cache never stores */
    public function __construct(
        public string $html,
        public bool $hasForm,
    ) {}
}
