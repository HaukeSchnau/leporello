<?php

declare(strict_types=1);

namespace Leporello\Render;

/** A Page as one render made it. */
final readonly class Rendered
{
    /**
     * @param bool $hasForm whether it holds a form that takes posts, which the HTML cache never stores
     * @param list<string> $lists the Templates whose Pages it lists, so a change to one of them changes it too
     */
    public function __construct(
        public string $html,
        public bool $hasForm,
        public array $lists,
    ) {}
}
