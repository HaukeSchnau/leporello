<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\Content\Ids;
use Leporello\Content\Translations;
use Leporello\ContentError;
use Leporello\Json;
use Leporello\Media\Focus;
use Leporello\Media\Library;
use Leporello\Media\MediaFile;
use Leporello\Media\Upload;
use Leporello\Schema\Site;

/**
 * The changes of a Change set that address media files rather than Pages. A change names the file by
 * its `md_` ID in `page`, and Publish writes the file's own `media.json`:
 *
 *     $media      the whole record: before null adds the file, after null deletes it
 *     $file       the current version: replacing the file names new bytes in its folder
 *     alt         a metadata Field (title, alt, caption, credit), translated like a Page's Fields
 *
 * @phpstan-import-type Conflict from TreeChanges
 * @phpstan-import-type Problem from Publish
 */
final readonly class MediaChanges
{
    public function __construct(private Library $library, private Site $schema) {}

    public static function addresses(FieldChange $change): bool
    {
        return Ids::isMedia($change->page);
    }

    /**
     * What is wrong with the changes before they are checked against the library.
     *
     * @param list<FieldChange> $changes only those on media files
     * @return list<Problem>
     */
    public function problems(array $changes): array
    {
        $whole = [];
        foreach ($changes as $change) {
            if ($change->field === '$media') {
                $whole[$change->page] = true;
            }
        }
        $problems = [];
        foreach ($changes as $change) {
            $message = match (true) {
                $change->field === '$media' => $this->recordProblem($change),
                isset($whole[$change->page]) => 'a Change set that adds or deletes a file changes nothing else of it',
                $change->field === '$file' => $this->versionProblem($change),
                !MediaFile::hasField($change->field) => Library::notAField($change->field),
                $change->field === Focus::NAME && $change->lang !== null => 'is the same in every language, so it carries no lang',
                $change->lang !== null && $change->translates($this->schema->sourceLanguage())
                    && !in_array($change->lang, $this->schema->translationLanguages(), true) => "the Site does not translate into $change->lang",
                default => null,
            };
            if ($message !== null) {
                $code = str_starts_with($message, 'the Site does not translate into') ? 'unknownLanguage' : 'invalidValue';
                $problems[] = ['page' => $change->page, 'field' => $change->field] + ($change->lang === null ? [] : ['lang' => $change->lang]) + ['message' => $message, 'code' => $code];
            }
        }

        return $problems;
    }

    /**
     * The value a change addresses in the library now, and whether its file is there to hold it: a
     * `$media` change compares the whole record, which is null for a file that is not.
     *
     * @return array{bool, mixed}
     */
    public function now(FieldChange $change): array
    {
        if ($change->field === '$media') {
            return [true, $this->library->decoded($change->page)];
        }
        $file = $this->library->get($change->page);

        return $file === null ? [false, null] : [true, $this->value($file, $change)];
    }

    /**
     * The library as the changes leave it, in memory: each file they touch with its record after
     * them, or gone. A file whose changes cannot apply stays as it is.
     *
     * @param list<FieldChange> $changes the whole Change set
     */
    public function library(array $changes): Library
    {
        $records = [];
        foreach ($this->byFile(array_values(array_filter($changes, self::addresses(...)))) as $id => $fileChanges) {
            $whole = $fileChanges['$media'] ?? null;
            try {
                $now = $this->library->get($id);
                $records[$id] = match (true) {
                    $whole !== null => $whole->after === null ? null : MediaFile::fromDecoded($whole->after, "$id \$media"),
                    $now === null => null,
                    default => $this->applied($now, $fileChanges),
                };
            } catch (ContentError) {
                continue;
            }
        }

        return $this->library->with($records);
    }

    /**
     * $file with $changes of the log applied or undone in memory.
     *
     * @param list<FieldChange> $changes
     */
    public function replayed(MediaFile $file, array $changes): MediaFile
    {
        return $this->applied($file, $this->byFile($changes)[$file->id] ?? []);
    }

    /**
     * Every `before` against the library.
     *
     * @param list<FieldChange> $changes only those on media files
     * @return list<Conflict>
     */
    public function conflicts(array $changes): array
    {
        $conflicts = [];
        foreach ($changes as $change) {
            if ($change->field === '$media') {
                $now = $this->library->decoded($change->page);
            } else {
                $file = $this->library->get($change->page);
                if ($file === null) {
                    $conflicts[] = ['page' => $change->page, 'field' => $change->field, 'now' => null, 'reason' => 'noMedia'];
                    continue;
                }
                $now = $this->value($file, $change);
            }
            if (!Json::equal($now, $change->before)) {
                $conflicts[] = ['page' => $change->page, 'field' => $change->field, 'now' => $now];
            }
        }

        return $conflicts;
    }

    /**
     * The changes with each media Translation's `source` taken from the source value this set
     * publishes, where the set also changes that value. See Publish::stamped().
     *
     * @param list<FieldChange> $changes the whole Change set
     * @return list<FieldChange>
     */
    public function stamped(array $changes): array
    {
        $source = $this->schema->sourceLanguage();

        return array_map(static function (FieldChange $change) use ($changes, $source): FieldChange {
            if (!self::addresses($change) || !$change->translates($source) || !$change->after instanceof \stdClass || !property_exists($change->after, 'source')) {
                return $change;
            }
            foreach ($changes as $other) {
                if ($other->page === $change->page && $other->field === $change->field && !$other->translates($source)) {
                    $after = clone $change->after;
                    $after->source = Translations::source($other->after);

                    return $change->withAfter($after);
                }
            }

            return $change;
        }, $changes);
    }

    /**
     * What is wrong with the files once the changes apply, at the Fields and Translations they touch.
     *
     * @param list<FieldChange> $changes only those on media files
     * @return list<Problem>
     */
    public function valueProblems(array $changes): array
    {
        $problems = [];
        foreach ($this->byFile($changes) as $id => $fileChanges) {
            $file = $this->library->get($id);
            if ($file === null || isset($fileChanges['$media'])) {
                continue;
            }
            [$found] = Library::problems($this->applied($file, $fileChanges), $this->schema);
            foreach ($found as $problem) {
                $key = isset($problem['field']) ? self::key($problem['field'], $problem['lang'] ?? null) : null;
                if ($key !== null && isset($fileChanges[$key])) {
                    $problems[] = ['page' => $id] + $problem + ['code' => 'invalidValue'];
                }
            }
        }

        return $problems;
    }

    /**
     * Writes each file's `media.json` as the changes leave it. Idempotent: a record already as the
     * changes leave it is not written. A value that is neither a change's `before` nor its `after` was
     * edited by hand between a crash and its recovery, and stays (see Publish::apply()).
     *
     * @param list<FieldChange> $changes the whole Change set
     */
    public function apply(array $changes): void
    {
        foreach ($this->byFile(array_values(array_filter($changes, self::addresses(...)))) as $id => $fileChanges) {
            $whole = $fileChanges['$media'] ?? null;
            if ($whole !== null) {
                if (!Json::equal($this->library->decoded($id), $whole->before)) {
                    continue;
                }
                $whole->after === null ? $this->library->remove($id) : $this->library->write(MediaFile::fromDecoded($whole->after, "$id \$media"));
                continue;
            }
            $now = $this->library->get($id);
            if ($now === null) {
                continue;
            }
            $after = $this->applied($now, array_filter($fileChanges, fn (FieldChange $change): bool => Json::equal($this->value($now, $change), $change->before)));
            // One that a crash cut short after its record was written still lacks the marks of its old versions.
            $now->toJson() !== $after->toJson() ? $this->library->write($after) : $this->library->settle($id);
        }
    }

    /**
     * The versions a change on a media file names: the current version of a record in `$media`, and
     * each version of `$file`.
     *
     * @return list<string> their names, as the library chose them
     */
    public static function versions(FieldChange $change): array
    {
        $values = match ($change->field) {
            '$media' => array_map(static fn (mixed $record) => $record instanceof \stdClass ? $record->file ?? null : null, [$change->before, $change->after]),
            '$file' => [$change->before, $change->after],
            default => [],
        };
        $names = [];
        foreach ($values as $version) {
            $name = $version instanceof \stdClass ? $version->name ?? null : null;
            if (is_string($name) && preg_match(Upload::STORED_NAME, $name) === 1) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * The files this set deletes.
     *
     * @param list<FieldChange> $changes
     * @return list<string>
     */
    public static function deletes(array $changes): array
    {
        $deleted = array_filter($changes, static fn (FieldChange $change) => self::addresses($change) && $change->field === '$media' && $change->after === null);

        return array_values(array_map(static fn (FieldChange $change) => $change->page, $deleted));
    }

    private function recordProblem(FieldChange $change): ?string
    {
        if ($change->lang !== null || ($change->before === null) === ($change->after === null)) {
            return 'a $media change carries no lang, and adds a file (before null) or deletes one (after null)';
        }
        try {
            $file = MediaFile::fromDecoded($change->before ?? $change->after, "$change->page \$media");
        } catch (ContentError $e) {
            return $e->getMessage();
        }
        [$problems] = Library::problems($file, $this->schema);

        return match (true) {
            $file->id !== $change->page => "holds the file $file->id",
            $change->after !== null && !$this->library->has($file->id, $file->file()) => 'names ' . $file->file()['name'] . ', which is not in the file\'s folder',
            $change->after !== null && $problems !== [] => implode('; ', array_map(static fn (array $problem) => trim(($problem['field'] ?? '') . ' ' . $problem['message']), $problems)),
            default => null,
        };
    }

    private function versionProblem(FieldChange $change): ?string
    {
        if ($change->lang !== null || $change->before === null || $change->after === null) {
            return 'a $file change carries no lang, and replaces one version with another';
        }
        try {
            $before = MediaFile::version($change->before, "$change->page \$file before");
            $version = MediaFile::version($change->after, "$change->page \$file");
        } catch (ContentError $e) {
            return $e->getMessage();
        }

        return MediaFile::replacementProblem($before, $version)
            ?? ($this->library->has($change->page, $version) ? null : "names {$version['name']}, which is not in the file's folder");
    }

    private function value(MediaFile $file, FieldChange $change): mixed
    {
        return match (true) {
            $change->field === '$file' => (object) $file->file(),
            $change->lang !== null && $change->translates($this->schema->sourceLanguage()) => $file->translation($change->lang, $change->field),
            default => $file->field($change->field),
        };
    }

    /** @param array<string, FieldChange> $changes */
    private function applied(MediaFile $file, array $changes): MediaFile
    {
        foreach ($changes as $change) {
            $file = match (true) {
                $change->field === '$file' => $file->withFile(MediaFile::version($change->after, "$change->page \$file")),
                $change->lang !== null && $change->translates($this->schema->sourceLanguage()) => $file->withTranslation($change->lang, $change->field, $change->after),
                default => $file->withField($change->field, $change->after),
            };
        }

        return $file;
    }

    /**
     * @param list<FieldChange> $changes
     * @return array<string, array<string, FieldChange>> each file's changes, by Field and language
     */
    private function byFile(array $changes): array
    {
        $byFile = [];
        foreach ($changes as $change) {
            $lang = $change->lang !== null && $change->translates($this->schema->sourceLanguage()) ? $change->lang : null;
            $byFile[$change->page][self::key($change->field, $lang)] = $change;
        }

        return $byFile;
    }

    private static function key(string $field, ?string $lang): string
    {
        return $lang === null ? $field : "$field ($lang)";
    }
}
