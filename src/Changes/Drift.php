<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\AtomicFiles;
use Leporello\Content\FieldPath;
use Leporello\Content\Page;
use Leporello\Content\Pages;
use Leporello\Json;

/**
 * Hand edits to `page.json`: every Field path whose current value differs from what the log says it
 * holds. That is the `after` of the newest log entry that touched the path, carried forward through
 * later changes inside it, and a whole Page from `$page` carries every later Field change and
 * Translation. A later change that replaces a path, such as removing its Section, ends what the log
 * says about it. A path no log entry touched has nothing to differ from.
 *
 * @phpstan-type Finding array{path: ?string, page: string, field: string, lang: string, now: mixed, after: mixed, seq: int, id: string}
 * What the log says about one path: seq, Change set ID, lang, the change, its Field path (none for
 * `$page` and `$path`), and the value the path holds.
 * @phpstan-type Expected array{int, string, string, FieldChange, ?FieldPath, mixed}
 */
final readonly class Drift
{
    private Pages $pages;
    private ChangeLog $log;

    /** @param string $content the Site's `content/` folder */
    public function __construct(private string $content, private string $sourceLanguage)
    {
        $files = new AtomicFiles("$content/.changes/tmp");
        $this->pages = new Pages($content, $files);
        $this->log = new ChangeLog("$content/.changes/log", $files);
    }

    /** @return list<Finding> in the order the log first touched each Field path, since it last replaced it */
    public function find(): array
    {
        /** @var array<string, Expected> $expected */
        $expected = [];
        foreach ($this->log->entries() as [$seq, $id, $changes]) {
            foreach ($changes as $change) {
                if ($change->lang !== null && $change->translates($this->sourceLanguage)) {
                    // A Translation is one value under its path, apart from the source Fields around it.
                    $expected["$change->page\0$change->lang\0$change->field"] = [$seq, $id, $change->lang, $change, null, $change->after];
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
                $expected["$change->page\0" . $this->sourceLanguage . "\0$change->field"] = [$seq, $id, $this->sourceLanguage, $change, null, $change->after];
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
                $expected[$scope . $change->field] = [$seq, $id, $lang, $change, $path, $change->after];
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

        return $drift;
    }

    /** The whole Page a `$page` change left, as a later Field change leaves it. */
    private static function withField(\stdClass $page, FieldPath $path, mixed $after): \stdClass
    {
        $page = clone $page;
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
                $expected[$key] = [$seq, $id, $lang, new FieldChange($known->page, '$path', null, $known->before, $after), null, $after];
            }
        }

        return $expected;
    }
}
