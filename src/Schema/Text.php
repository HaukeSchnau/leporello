<?php

declare(strict_types=1);

namespace Leporello\Schema;

final class Text extends Field
{
    public function maxLength(int $characters): static
    {
        $this->rules['maxLength'] = $characters;

        return $this;
    }

    protected function type(): string
    {
        return 'text';
    }
}
