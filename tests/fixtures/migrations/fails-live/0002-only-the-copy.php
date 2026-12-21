<?php

declare(strict_types=1);

// Format 1 to 2 that passes the preflight's dry run and fails on the live Content, as a full disk
// would: it throws only when a Deploy asks the live release to migrate.

return [
    'from' => 1,
    'to' => 2,
    'up' => static function (\stdClass $page): \stdClass {
        $uri = $_SERVER['REQUEST_URI'] ?? null;
        if (is_string($uri) && str_ends_with($uri, '/_leporello/deploy/migrate')) {
            throw new \RuntimeException('no space left on the webspace');
        }

        return $page;
    },
    'down' => static fn (\stdClass $page) => $page,
    'upPath' => static fn (string $field) => $field,
    'downPath' => static fn (string $field) => $field,
];
