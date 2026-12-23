<?php

declare(strict_types=1);

namespace Leporello\Media;

/**
 * An image of the library as a page shows it: its master, the files written for each width, and
 * its alt text in the language being rendered. A source lists each file's URL and width, narrowest first.
 *
 * @phpstan-type Source list<array{string, int}>
 */
final readonly class Picture
{
    /**
     * @param Source $webp empty where the host could not write WebP
     * @param Source $fallback JPEG, or PNG for a PNG
     */
    public function __construct(
        public string $url,
        public int $width,
        public int $height,
        public ?string $alt,
        public array $webp,
        public array $fallback,
    ) {}
}
