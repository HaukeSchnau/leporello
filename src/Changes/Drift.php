<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\AtomicFiles;
use Leporello\Content\FieldPath;
use Leporello\Content\Page;
use Leporello\Content\Pages;
use Leporello\ContentError;
use Leporello\Json;
use Leporello\Media\Library;
use Leporello\Media\MediaFile;

/**
 * Hand edits to `page.json` and `media.json`: every Field path whose current value differs from what
 * the log says it holds. That is the `after` of the newest log entry that touched the path, carried
 * forward through later changes inside it, and a whole Page from `$page` carries every later Field
 * change and Translation. A later change that replaces a path, such as removing its Section, ends what the log
 * says about it. A path no log entry touched has nothing to differ from.
 *
 * A media file's record is replayed whole from the `$media` change that added it, so each of its
 * Fields, Translations and its `$file` is known from then on. A record deleted or restored by hand
 * differs as a whole, under `$media`. `$media` and `$file` carry no language, as their changes do.
 *
 * @phpstan-type Finding array{path: ?string, page: string, field: string, lang: ?string, now: mixed, after: mixed, seq: int, id: string}
 * What the log says about one path: seq, Change set ID, lang, the change without its values, its Field path (none for
 * `$page` and `$path`), and the value the path holds.
 * @phpstan-type Expected array{int, string, string, FieldChange, ?FieldPath, mixed}
 */
final readonly class Drift
{
    private Pages $pages;
    private ChangeLog $log;
    private Library $library;

    /** @param string $content the Site's `content/` folder */
    public function __construct(private string $content, private string $sourceLanguage)
    {
        $files = new AtomicFiles("$content/.changes/tmp");
        $this->pages = new Pages($content, $files);
        $this->log = new ChangeLog("$content/.changes/log", $files);
        $this->library = new Library(dirname($content) . '/media', $files);
    }

    /** @return list<Finding> in the order the log first touched each Field path, since it last replaced it */
    public function find(): array
    {
        /** @var array<string, Expected> $expected */
        $expected = [];
        foreach ($this->log->seqs() as $seq) {
            unset($changes, $change);
            [$id, $changes] = $this->log->at($seq);
            $changes = array_values(array_filter($changes, static fn (FieldChange $change): bool => !MediaChanges::addresses($change)));
            foreach ($changes as $change) {
                if ($change->lang !== null && $change->translates($this->sourceLanguage)) {
                    // A Translation is one value under its path, apart from the source Fields around it.
                    $expected["$change->page\0$change->lang\0$change->field"] = [$seq, $id, $change->lang, $change->address(), null, $change->after];
                    continue;
                }
                if ($change->field !== '$page' && $change->field !== '$path') {
                    continue;
                }
                if ($change->field === '$page') {
                    // A whole Page replaces everything the log said about its Fields and Translations.
                    foreach (array_keys($expected) as $key) {
                        if (str_starts_with($key, "$change->page\0") && !str_ends_with($key, "\0\$path")) {
                            unset($expected[$key]);
                        }
                    }
                }
                if ($change->field === '$path' && is_string($change->before) && is_string($change->after)) {
                    $expected = self::carryChildren($expected, $change->before, $change->after, $seq, $id);
                }
                $expected["$change->page\0" . $this->sourceLanguage . "\0$change->field"] = [$seq, $id, $this->sourceLanguage, $change->address(), null, $change->after];
            }
            foreach (ChangeSet::inApplyOrder($changes, $this->sourceLanguage) as [$path, $change]) {
                $lang = $change->lang ?? $this->sourceLanguage;
                $scope = "$change->page\0$lang\0";
                foreach ($expected as $key => [, , , , $earlier, $value]) {
                    if ($earlier === null || !str_starts_with($key, $scope) || $earlier->path === $path->path) {
                        continue;
                    }
                    if ($path->contains($earlier->path)) {
                        unset($expected[$key]);
                    } elseif ($earlier->dependsOn($path)) {
                        $expected[$key][5] = $earlier->read($path->write($earlier->seed($value), $change->after))[1];
                    }
                }
                $expected[$scope . $change->field] = [$seq, $id, $lang, $change->address(), $path, $change->after];
                $page = $scope . '$page';
                if ($lang === $this->sourceLanguage && ($expected[$page][5] ?? null) instanceof \stdClass) {
                    $expected[$page][5] = self::withField($expected[$page][5], $path, $change->after);
                }
            }
            // Publish applies Translations after the source Fields, whatever order the set lists them in.
            foreach ($changes as $change) {
                $page = "$change->page\0$this->sourceLanguage\0\$page";
                if ($change->lang !== null && $change->translates($this->sourceLanguage) && ($expected[$page][5] ?? null) instanceof \stdClass) {
                    $expected[$page][5] = Json::decode(Page::fromDecoded($expected[$page][5], "$change->page \$page")->withTranslation($change->lang, $change->field, $change->after)->toJson());
                }
            }
        }

        $drift = [];
        foreach ($expected as [$seq, $id, $lang, $change, , $after]) {
            $path = $this->pages->pathOf($change->page);
            if ($path === null && $change->field !== '$page' && $change->field !== '$path') {
                // A deleted Page's Fields have no value. Its `$page` shows whether it was deleted by hand.
                continue;
            }
            [$there, $now] = $this->pages->value($change, $this->sourceLanguage);
            if (!$there || !Json::equal($now, $after)) {
                $drift[] = [
                    'path' => $path === null ? null : "content/$path/page.json",
                    'page' => $change->page,
                    'field' => $change->field,
                    'lang' => $lang,
                    'now' => $now,
                    'after' => $after,
                    'seq' => $seq,
                    'id' => $id,
                ];
            }
        }

        // media() reads the whole log again. Holding both would double what a large import takes.
        unset($expected, $changes, $change, $after, $now);

        return [...$drift, ...$this->media()];
    }

    /** @return list<Finding> by file in the order the log added them, then `$file`, each Field and each Translation */
    private function media(): array
    {
        /** @var array<string, array{?MediaFile, array<string, array{int, string}>}> $files each file's record as the log leaves it, and the seq and Change set that last set each part */
        $files = [];
        foreach ($this->log->seqs() as $seq) {
            unset($changes, $change);
            [$id, $changes] = $this->log->at($seq);
            foreach (array_filter($changes, MediaChanges::addresses(...)) as $change) {
                if ($change->field === '$media') {
                    $files[$change->page] = [$change->after === null ? null : MediaFile::fromDecoded($change->after, "$change->page \$media"), ['$media' => [$seq, $id]]];
                    continue;
                }
                [$record, $set] = $files[$change->page] ?? [null, []];
                if ($record === null) {
                    continue;
                }
                $lang = $change->translates($this->sourceLanguage) ? $change->lang : null;
                $record = match (true) {
                    $change->field === '$file' => $record->withFile(MediaFile::version($change->after, "$change->page \$file")),
                    $lang !== null => $record->withTranslation($lang, $change->field, $change->after),
                    default => $record->withField($change->field, $change->after),
                };
                $set[self::part($change->field, $lang)] = [$seq, $id];
                $files[$change->page] = [$record, $set];
            }
        }

        $drift = [];
        foreach ($files as $media => [$expected, $set]) {
            try {
                $now = $this->library->get($media);
            } catch (ContentError) {
                // `check` lists the broken record among the Content problems.
                continue;
            }
            // Every part the log has not set since the file was added was set by its `$media` change.
            $finding = static function (string $field, ?string $lang, string $part, mixed $now, mixed $after) use ($media, $set): array {
                [$seq, $id] = $set[$part] ?? $set['$media'];

                return ['path' => "media/$media/media.json", 'page' => $media, 'field' => $field, 'lang' => $lang, 'now' => $now, 'after' => $after, 'seq' => $seq, 'id' => $id];
            };
            if ($expected === null || $now === null) {
                if ($expected !== $now) {
                    $drift[] = $finding('$media', null, '$media', $now?->decoded(), $expected?->decoded());
                }
                continue;
            }
            if (!Json::equal((object) $now->file(), (object) $expected->file())) {
                $drift[] = $finding('$file', null, '$file', (object) $now->file(), (object) $expected->file());
            }
            foreach (array_unique([...array_keys(MediaFile::fields()), ...array_keys($now->storedFields())]) as $field) {
                if (!Json::equal($now->field($field), $expected->field($field))) {
                    $drift[] = $finding($field, $this->sourceLanguage, $field, $now->field($field), $expected->field($field));
                }
            }
            foreach (array_unique([...array_keys($now->translations()), ...array_keys($expected->translations())]) as $lang) {
                $fields = [];
                foreach ([$now, $expected] as $record) {
                    $byField = $record->translations()[$lang] ?? null;
                    array_push($fields, ...array_map('strval', array_keys($byField instanceof \stdClass ? get_object_vars($byField) : [])));
                }
                foreach (array_unique($fields) as $field) {
                    if (!Json::equal($now->translation($lang, $field), $expected->translation($lang, $field))) {
                        $drift[] = $finding($field, $lang, self::part($field, $lang), $now->translation($lang, $field), $expected->translation($lang, $field));
                    }
                }
            }
        }

        return $drift;
    }

    /** Which part of a media file's record a change sets: `$file`, a Field, or a Field's Translation. */
    private static function part(string $field, ?string $lang): string
    {
        return $lang === null ? $field : "$lang\0$field";
    }

    /** The whole Page a `$page` change left, as a later Field change leaves it. */
    private static function withField(\stdClass $page, FieldPath $path, mixed $after): \stdClass
    {
        $page = clone $page;
        if ($path->field === Page::SORT) {
            unset($page->sort);
            if ($after !== null) {
                $page->sort = $after;
            }

            return $page;
        }
        if ($path->field === Page::STATUS) {
            $page->status = $after;

            return $page;
        }
        $page->fields = $page->fields instanceof \stdClass ? clone $page->fields : new \stdClass();
        $page->fields->{$path->field} = $path->write($page->fields->{$path->field} ?? null, $after);

        return $page;
    }

    /**
     * A move carries the Page's child Pages, so the `$path` each of them should have moves by the same prefix.
     *
     * @param array<string, Expected> $expected
     * @return array<string, Expected>
     */
    private static function carryChildren(array $expected, string $from, string $to, int $seq, string $id): array
    {
        foreach ($expected as $key => [, , $lang, $known, , $after]) {
            if ($known->field === '$path' && is_string($after) && str_starts_with($after, "$from/")) {
                $after = $to . substr($after, strlen($from));
                $expected[$key] = [$seq, $id, $lang, $known, null, $after];
            }
        }

        return $expected;
    }
}
