<?php

declare(strict_types=1);

namespace Leporello\Render;

/** One heading of a rich text, for a table of contents: `<a href="#<?= $heading->id ?>"><?= $heading->text ?></a>`. */
final readonly class Heading
{
    /** @param string $id the `id` the rich text prints on it */
    public function __construct(
        public string $id,
        public Text $text,
        public int $level,
    ) {}
}
