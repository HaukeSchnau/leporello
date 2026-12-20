<?php

declare(strict_types=1);

namespace Leporello\Schema;

/** A text Field is translatable unless it opts out, for a value that is the same in every language. */
trait Translatable
{
    private bool $translatable = true;

    public function translatable(bool $translatable = true): static
    {
        $this->translatable = $translatable;

        return $this;
    }

    protected function isTranslatable(): bool
    {
        return $this->translatable;
    }
}
