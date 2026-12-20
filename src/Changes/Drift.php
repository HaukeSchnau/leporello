<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\AtomicFiles;
use Leporello\Content\FieldPath;
use Leporello\Content\Pages;
use Leporello\Json;

/**
 * Hand edits to `page.json`: every Field path whose current value differs from what the log says it
 * holds. That is the `after` of the newest log entry that touched the path, carried forward through
 * later changes inside it. A later change that replaces it, such as removing its Section, ends what the
 * log says about it. A path no log entry touched has nothing to differ from.
 *
 * @phpstan-type Finding array{path: string, page: string, field: string, lang: string, now: mixed, after: mixed, seq: int, id: string}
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
        /** @var array<string, array{int, string, string, FieldChange, FieldPath, mixed}> $expected seq, Change set ID, lang, the change, its path and the value the log says it holds */
        $expected = [];
        foreach ($this->log->entries() as [$seq, $id, $changes]) {
            foreach (ChangeSet::inApplyOrder($changes) as [$path, $change]) {
                $lang = $change->lang ?? $this->sourceLanguage;
                $scope = "$change->page\0$lang\0";
                foreach ($expected as $key => [, , , , $earlierPath, $value]) {
                    if (!str_starts_with($key, $scope) || $earlierPath->path === $path->path) {
                        continue;
                    }
                    if ($path->contains($earlierPath->path)) {
                        unset($expected[$key]);
                    } elseif ($earlierPath->dependsOn($path)) {
                        $expected[$key][5] = $earlierPath->read($path->write($earlierPath->seed($value), $change->after))[1];
                    }
                }
                $expected[$scope . $change->field] = [$seq, $id, $lang, $change, $path, $change->after];
            }
        }

        $drift = [];
        foreach ($expected as [$seq, $id, $lang, $change, , $after]) {
            [$there, $now] = $this->pages->value($change, $this->sourceLanguage);
            if (!$there || !Json::equal($now, $after)) {
                $drift[] = [
                    'path' => 'content' . substr($this->pages->path($change->page), strlen($this->content)),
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
}
