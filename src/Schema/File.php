<?php

declare(strict_types=1);

namespace Leporello\Schema;

use Leporello\Content\Ids;
use Leporello\ContentError;
use Leporello\Media\Upload;

/**
 * Any file from the media library, such as an interview, a film or a PDF, referenced by its media ID.
 * `types('audio')` narrows it to some kinds. A photo a Page shows is an Image, whose alt text and
 * widths this Field doesn't know.
 *
 * @phpstan-import-type Kind from Upload
 */
final class File extends Field
{
    /** What a file of a kind the Field doesn't take is told, after its ID and its kind. */
    public const string WRONG_KIND = 'where this Field takes';

    /** @var list<Kind> the kinds it takes, all of them when none is named */
    private array $types = [];

    /** @param string ...$types of `audio`, `video`, `pdf` and `image` */
    public function types(string ...$types): static
    {
        foreach ($types as $type) {
            if (isset(Upload::KINDS[$type])) {
                $this->types[] = $type;
            } else {
                $this->mistake("$type is no type of file: " . implode(', ', array_keys(Upload::KINDS)));
            }
        }

        return $this;
    }

    protected function type(): string
    {
        return 'file';
    }

    protected function rules(): array
    {
        return $this->types === [] ? [] : ['types' => $this->types];
    }

    protected function problemsAt(string $path, mixed $value, Site $site): array
    {
        $problems = parent::problemsAt($path, $value, $site);

        return $problems !== [] || !is_string($value) || $this->types === [] ? $problems : self::at($path, self::kindProblems($value, $this->types, $site));
    }

    protected function valueProblems(mixed $value): array
    {
        return is_string($value) && Ids::isMedia($value) ? [] : ['must be a media ID (md_ and a ULID), got ' . self::show($value)];
    }

    /**
     * What is wrong when the file is of another kind. Nothing when the library lacks it, or holds a
     * broken record: `check` reports both on their own.
     *
     * @param list<Kind> $kinds
     * @return list<string>
     */
    public static function kindProblems(string $id, array $kinds, Site $site): array
    {
        try {
            $file = $site->library()?->get($id);
        } catch (ContentError) {
            return [];
        }
        $kind = $file === null ? null : Upload::kind($file->file()['type']);

        return $kind === null || in_array($kind, $kinds, true) ? [] : ["$id is " . Upload::KINDS[$kind] . ', ' . self::WRONG_KIND . ' ' . implode(' or ', array_map(static fn (string $kind): string => Upload::KINDS[$kind], $kinds))];
    }
}
