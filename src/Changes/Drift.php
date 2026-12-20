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

    /** @return list<Finding> in the order the log first touched each Field */
    public function find(): array
    {
        $newest = [];
        foreach ($this->log->entries() as [$seq, $id, $changes]) {
            foreach ($changes as $change) {
                $lang = $change->lang ?? $this->sourceLanguage;
                $newest["$change->page\0$change->field\0$lang"] = [$seq, $id, $lang, $change];
            }
        }

        $drift = [];
        foreach ($newest as [$seq, $id, $lang, $change]) {
            $now = $this->pages->value($change, $this->sourceLanguage);
            if (!Json::equal($now, $change->after)) {
                $drift[] = [
                    'path' => 'content' . substr($this->pages->path($change->page), strlen($this->content)),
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
}
