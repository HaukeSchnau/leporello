<?php

declare(strict_types=1);

namespace Leporello\Media;

use Leporello\ContentError;

/** An image over the host's pixel budget, refused before anything decoded it. */
final class ImageTooLarge extends ContentError
{
    /** @param int $maxMp the budget in whole megapixels */
    public function __construct(string $name, public readonly int $maxMp)
    {
        parent::__construct("$name: image too large for this host, max $maxMp MP");
    }
}
