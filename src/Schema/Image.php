<?php

declare(strict_types=1);

namespace Leporello\Schema;

use Leporello\Content\Ids;
use Leporello\ContentError;

/** An image from the media library, referenced by its media ID and never by a path. */
final class Image extends Field
{
    /** What a file used here without alt text is told, after its ID. */
    public const string NO_ALT = 'has no alt text, which this Field requires';

    private bool $requireAlt = false;

    /** @var list<string> */
    private array $crops = [];

    private ?string $describedBy = null;

    /** The file must have alt text in the source language, since the image carries meaning a reader needs. */
    public function requireAlt(): static
    {
        $this->requireAlt = true;

        return $this;
    }

    /**
     * The shapes the Site's templates cut this Field's photo to, wherever they show it, by their names in the Site's
     * crops(). The panel shows a person these shapes beside the photo, and none for a Field that names none.
     */
    public function crops(string ...$names): static
    {
        $this->crops = array_values($names);

        return $this;
    }

    /**
     * The text Field beside this one that says what the image shows, such as a partner's name beside its logo. It is the
     * image's alt text wherever this Field shows it, and nobody is asked to describe the file as well.
     */
    public function describedBy(string $field): static
    {
        $this->describedBy = $field;

        return $this;
    }

    public function descriptionField(): ?string
    {
        return $this->describedBy;
    }

    public function requiresAlt(): bool
    {
        return $this->requireAlt;
    }

    protected function type(): string
    {
        return 'image';
    }

    protected function rules(): array
    {
        return ($this->requireAlt ? ['requireAlt' => true] : []) + ($this->describedBy === null ? [] : ['describedBy' => $this->describedBy]) + ($this->crops === [] ? [] : ['crops' => $this->crops]);
    }

    protected function ruleProblems(string $path, Site $site): array
    {
        return array_map(
            static fn (string $name): array => ['path' => $path, 'message' => "is cut to $name, which is no shape of the Site: declare it in crops() on the Site"],
            array_values(array_diff($this->crops, $site->cropNames())),
        );
    }

    protected function problemsAt(string $path, mixed $value, Site $site): array
    {
        $problems = parent::problemsAt($path, $value, $site);
        if ($problems === [] && is_string($value)) {
            $problems = self::at($path, File::kindProblems($value, ['image'], $site));
        }
        if ($problems !== [] || !$this->requireAlt || !is_string($value)) {
            return $problems;
        }
        try {
            $file = $site->library()?->get($value);
        } catch (ContentError) {
            // `check` reports a broken record on its own.
            return [];
        }

        return $file !== null && $file->field('alt') === null ? self::at($path, ["$value " . self::NO_ALT]) : [];
    }

    protected function valueProblems(mixed $value): array
    {
        return is_string($value) && Ids::isMedia($value) ? [] : ['must be a media ID (md_ and a ULID), got ' . self::show($value)];
    }
}
