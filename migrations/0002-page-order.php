<?php

declare(strict_types=1);

// A Page may have a `sort`, which a release that reads format 1 refuses. Up changes nothing but the
// `format`; down drops each `sort`, and each pending change of one, so the older release shows the Pages
// by folder name again.

return [
    'from' => 1,
    'to' => 2,
    'up' => static fn (\stdClass $page): \stdClass => $page,
    'down' => static function (\stdClass $page): \stdClass {
        unset($page->sort);

        return $page;
    },
    'upPath' => static fn (string $field): string => $field,
    'downPath' => static fn (string $field): ?string => $field === '$sort' ? null : $field,
];
