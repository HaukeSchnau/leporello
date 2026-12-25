<?php

declare(strict_types=1);

namespace Leporello\Render;

/** One entry of `$menu` in a template: a Page's URL and title in the language being rendered. */
final readonly class MenuItem
{
    /** @param \Closure(): PageView $page */
    public function __construct(
        public Url $url,
        public Text $title,
        private \Closure $page,
    ) {}

    /** The Page itself, for the menu's second level: `$item->page()->children()`. */
    public function page(): PageView
    {
        return ($this->page)();
    }
}
