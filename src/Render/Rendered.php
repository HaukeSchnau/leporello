<?php

declare(strict_types=1);

namespace Leporello\Render;

/** A Page as one render made it. */
final readonly class Rendered
{
    /**
     * @param bool $hasForm whether it holds a form that takes posts, which the HTML cache never stores
     * @param list<string> $lists what it shows of other Pages, as Listing::shown() names it, and the IDs of the media files it read, so a change to one of them changes it too
     * @param array<string, array{string, string, string}> $undeclaredCuts the shapes it cuts photos to that their Fields don't name, as Links::undeclaredCuts() gives them
     */
    public function __construct(
        public string $html,
        public bool $hasForm,
        public array $lists,
        public array $undeclaredCuts = [],
    ) {}
}
