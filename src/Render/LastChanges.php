<?php

declare(strict_types=1);

namespace Leporello\Render;

use Leporello\AtomicFiles;
use Leporello\Changes\ChangeLog;
use Leporello\Changes\ChangeSet;
use Leporello\Json;
use Leporello\SiteFiles;

/**
 * When each Page last changed, for the sitemap, as the Change log has it. A content format step changes no Page a
 * visitor sees, so it doesn't count. A Page whose entries were all pruned has no date, nor has one that an adoption found there.
 *
 * On a webspace the dates are kept in `cache/.changed` for the log as it is, so only the first sitemap after a
 * Publish reads the whole log. It is derived: a cleared cache builds it again.
 */
final class LastChanges
{
    /** @return array<string, string> the moment in UTC, as `appliedAt` has it, by Page ID */
    public static function of(SiteFiles $site): array
    {
        $files = new AtomicFiles("$site->content/.changes/tmp");
        $log = new ChangeLog("$site->content/.changes/log", $files);
        // A prune takes entries away and leaves the head as it is.
        $of = [$log->oldest(), $log->head()];
        $stored = $site->webspace === null ? null : "$site->webspace/cache/.changed";
        $kept = $stored === null ? null : json_decode((string) @file_get_contents($stored), true);
        if (is_array($kept) && ($kept['log'] ?? null) === $of && is_array($kept['pages'] ?? null)) {
            return array_filter($kept['pages'], static fn (mixed $at, mixed $id): bool => is_string($at) && is_string($id), ARRAY_FILTER_USE_BOTH);
        }
        $moments = [];
        foreach ($log->stored() as $entry) {
            $at = $entry->appliedAt ?? null;
            if (!is_string($at) || !is_array($entry->changes ?? null) || str_starts_with(is_string($entry->id ?? null) ? $entry->id : '', 'mg_')) {
                continue;
            }
            foreach ($entry->changes as $change) {
                if ($change instanceof \stdClass && is_string($change->page ?? null) && !ChangeSet::onlyAdopts($entry, $change)) {
                    $moments[$change->page] = $at;
                }
            }
        }
        if ($stored !== null && is_dir(dirname($stored)) && is_dir("$site->content/.changes/tmp")) {
            try {
                $files->replace($stored, Json::encode(['log' => $of, 'pages' => (object) $moments]));
            } catch (\Throwable) {
                // Without room for it, the next sitemap reads the log again.
            }
        }

        return $moments;
    }
}
