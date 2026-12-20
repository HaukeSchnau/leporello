<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\AtomicFiles;
use Leporello\Content\Pages;
use Leporello\Json;

/**
 * Hand edits to `page.json`: every Field whose current value differs from the `after` of the newest
 * log entry that touched it. A Field no log entry touched has nothing to differ from.
 *
 * @phpstan-type Finding array{path: ?string, page: string, field: string, lang: string, now: mixed, after: mixed, seq: int, id: string}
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

    /** @return list<Finding> in the order the log first touched each Field */
    public function find(): array
    {
        $newest = [];
        foreach ($this->log->entries() as [$seq, $id, $changes]) {
            foreach ($changes as $change) {
                if ($change->field === '$path' && is_string($change->before) && is_string($change->after)) {
                    $newest = self::carryChildren($newest, $change->before, $change->after, $seq, $id);
                }
                $lang = $change->lang ?? $this->sourceLanguage;
                $newest["$change->page\0$change->field\0$lang"] = [$seq, $id, $lang, $change];
            }
        }

        $drift = [];
        foreach ($newest as [$seq, $id, $lang, $change]) {
            $path = $this->pages->pathOf($change->page);
            if ($path === null && $change->field !== '$page' && $change->field !== '$path') {
                // A deleted Page's Fields have no value. Its `$page` shows whether it was deleted by hand.
                continue;
            }
            $now = $this->pages->value($change, $this->sourceLanguage);
            if (!Json::equal($now, $change->after)) {
                $drift[] = [
                    'path' => $path === null ? null : "content/$path/page.json",
                    'page' => $change->page,
                    'field' => $change->field,
                    'lang' => $lang,
                    'now' => $now,
                    'after' => $change->after,
                    'seq' => $seq,
                    'id' => $id,
                ];
            }
        }

        return $drift;
    }

    /**
     * A move carries the Page's child Pages, so the `$path` each of them should have moves by the same prefix.
     *
     * @param array<string, array{int, string, string, FieldChange}> $newest
     * @return array<string, array{int, string, string, FieldChange}>
     */
    private static function carryChildren(array $newest, string $from, string $to, int $seq, string $id): array
    {
        foreach ($newest as $key => [, , $lang, $known]) {
            if ($known->field === '$path' && is_string($known->after) && str_starts_with($known->after, "$from/")) {
                $after = $to . substr($known->after, strlen($from));
                $newest[$key] = [$seq, $id, $lang, new FieldChange($known->page, '$path', null, $known->before, $after)];
            }
        }

        return $newest;
    }
}
