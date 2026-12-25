<?php

declare(strict_types=1);

namespace Leporello\Render;

use Leporello\Design\Contrast;

/**
 * A colour Field's value in a template. It prints as `#rrggbb`, also when the client picked one of the
 * Site's named colours, so it goes into a `style`, an SVG or a mail alike.
 */
final readonly class Colour implements \Stringable
{
    public function __construct(public string $page, public string $field, private ?string $hex) {}

    public function __toString(): string
    {
        return $this->hex ?? '';
    }

    /** The one of black and white that reads best on it, as `#rrggbb`: at least 4.58:1 on any colour, above the 4.5:1 of WCAG AA. Empty when the colour is. */
    public function readable(): string
    {
        return $this->hex === null ? '' : Contrast::readableOn($this->hex);
    }

    public function isEmpty(): bool
    {
        return $this->hex === null;
    }
}
