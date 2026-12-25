<?php

declare(strict_types=1);

// Two things a release that reads format 1 doesn't know:
//
// - A Page's `sort`, a key it refuses. Down drops each one, so the older release shows the Pages by folder
//   name again. Up puts back those it dropped.
// - The Page of the Site Fields, which has no address. The older release would serve it at /site/, where its
//   Template is unknown and the visitor gets an error. Down makes it a draft, which has no address there
//   either, with every value kept. Up gives it back the status it had.
//
// It can't publish a change of either, nor of a Page's status, so the pending sets that hold one are set aside.

$siteFields = 'pg_0000000000000000000000S1TE';

return [
    'from' => 1,
    'to' => 2,
    'up' => static function (\stdClass $page, ?\stdClass $was) use ($siteFields): \stdClass {
        if (isset($was->sort)) {
            $page->sort = $was->sort;
        }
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
    'downPath' => static fn (string $field, ?\stdClass $page, ?string $id): ?string => $id === $siteFields || in_array($field, ['$sort', '$status'], true) ? null : $field,
];
