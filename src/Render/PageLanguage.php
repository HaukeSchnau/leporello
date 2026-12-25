<?php

declare(strict_types=1);

namespace Leporello\Render;

/** One language a Page exists in, from `$page->languages()`, for a language switch. */
final readonly class PageLanguage
{
    /**
     * @param string $lang such as `en`, for `lang` and `hreflang`
     * @param Url $url where the Page is in it
     */
    public function __construct(
        public string $lang,
        public Url $url,
        private bool $current,
    ) {}

    /** Whether it is the language being rendered, for `aria-current`. */
    public function isCurrent(): bool
    {
        return $this->current;
    }
}
