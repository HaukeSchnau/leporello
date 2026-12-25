<?php

declare(strict_types=1);

namespace Leporello\Render;

use Leporello\Content\Page;

/** What a URL serves: a Page in a language, whole, at one of its List paths, or as a Feed. */
final readonly class Address
{
    /** @param ?string $format the Feed's format, null for the Page as HTML */
    public function __construct(
        public Page $page,
        public string $lang,
        public ListPart $part = new ListPart(),
        public ?string $format = null,
    ) {}

    /** The URL, when the Page's own is $url. */
    public function under(string $url): string
    {
        return $this->format === null ? $url . $this->part->path($this->lang) : Feed::at($url, $this->format);
    }
}
