<?php

declare(strict_types=1);

namespace Leporello\Render;

/** One entry of `$menu` in a template: a Page's URL and title in the language being rendered. */
final readonly class MenuItem
{
    public function __construct(
        public Url $url,
        public Text $title,
    ) {}
}
