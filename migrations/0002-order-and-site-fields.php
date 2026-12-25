<?php

declare(strict_types=1);

// Two things a release that reads format 1 doesn't know:
//
// - A Page's `sort`, a key it refuses. Down drops each one, and each pending change of one, so the older
//   release shows the Pages by folder name again.
// - The Page of the Site Fields, which has no address. The older release would serve it at /site/, where its
//   Template is unknown and the visitor gets an error. Down makes it a draft, which has no address there
//   either, with every value kept. Up gives it back the status it had.

$siteFields = 'pg_0000000000000000000000S1TE';

return [
    'from' => 1,
    'to' => 2,
    'up' => static function (\stdClass $page) use ($siteFields): \stdClass {
        if ($page->id === $siteFields) {
            $page->status = 'unlisted';
        }

        return $page;
    },
    'down' => static function (\stdClass $page) use ($siteFields): \stdClass {
        unset($page->sort);
        if ($page->id === $siteFields) {
            $page->status = 'draft';
        }

        return $page;
    },
    'upPath' => static fn (string $field): string => $field,
    'downPath' => static fn (string $field): ?string => in_array($field, ['$sort', '$status'], true) ? null : $field,
];
