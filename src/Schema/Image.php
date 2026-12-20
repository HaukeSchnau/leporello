<?php

declare(strict_types=1);

namespace Leporello\Schema;

use Leporello\Content\Ids;
use Leporello\ContentError;

/** A file from the media library, referenced by its media ID and never by a path. */
final class Image extends Field
{
    private bool $requireAlt = false;

    /** The file must have alt text in the source language, since the image carries meaning a reader needs. */
    public function requireAlt(): static
    {
        $this->requireAlt = true;

        return $this;
    }

    protected function type(): string
    {
        return 'image';
    }

    protected function rules(): array
    {
        return $this->requireAlt ? ['requireAlt' => true] : [];
    }

    protected function problemsAt(string $path, mixed $value, Site $site): array
    {
        $problems = parent::problemsAt($path, $value, $site);
        if ($problems !== [] || !$this->requireAlt || !is_string($value)) {
            return $problems;
        }
        try {
            $file = $site->library()?->get($value);
        } catch (ContentError) {
            // `check` reports a broken record on its own.
            return [];
        }

        return $file !== null && $file->field('alt') === null ? self::at($path, ["$value has no alt text, which this Field requires"]) : [];
    }

    protected function valueProblems(mixed $value): array
    {
        return is_string($value) && Ids::isMedia($value) ? [] : ['must be a media ID (md_ and a ULID), got ' . self::show($value)];
    }
}
