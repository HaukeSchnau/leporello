<?php

declare(strict_types=1);

// Format 1 to 2 with a bug: it moves the first Pages along, then throws on the Termin.

return [
    'from' => 1,
    'to' => 2,
    'up' => static function (\stdClass $page): \stdClass {
        if ($page->template === 'termin') {
            throw new \RuntimeException('the migration cannot read this Termin');
        }
        return $page;
    },
    'down' => static fn (\stdClass $page) => $page,
    'upPath' => static fn (string $field) => $field,
    'downPath' => static fn (string $field) => $field,
];
