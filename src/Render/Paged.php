<?php

declare(strict_types=1);

namespace Leporello\Render;

/**
 * One page of a list, from `$page->paged()`: its entries, which page it is of how many, and where the others are.
 *
 * @template-covariant T
 */
final readonly class Paged
{
    /**
     * @param list<T> $entries
     * @param \Closure(int): Url $url
     */
    public function __construct(
        public array $entries,
        public int $number,
        public int $count,
        private \Closure $url,
    ) {}

    /** The URL of page $number, from 1 to `count`. */
    public function url(int $number): Url
    {
        return ($this->url)($number);
    }
}
