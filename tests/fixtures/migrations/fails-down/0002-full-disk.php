<?php

declare(strict_types=1);

// Format 1 to 2 that can be reversed, but fails on the way down while the webspace's disk is full,
// which the file storage/full stands for.

return [
    'from' => 1,
    'to' => 2,
    'up' => static fn (\stdClass $page) => $page,
    'down' => static function (\stdClass $page): \stdClass {
        // From releases/<ID>/vendor/leporello/cms/migrations/, since a shared host's DOCUMENT_ROOT may name another folder.
        if (is_file(dirname(__DIR__, 6) . '/storage/full')) {
            throw new \RuntimeException('no space left on the webspace');
        }

        return $page;
    },
    'upPath' => static fn (string $field) => $field,
    'downPath' => static fn (string $field) => $field,
];
