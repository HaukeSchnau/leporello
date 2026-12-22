<?php

declare(strict_types=1);

// Format 2 to 3 with nothing to rewrite, so a rollback to format 1 takes one step down before the next one fails.

return [
    'from' => 2,
    'to' => 3,
    'up' => static fn (\stdClass $page) => $page,
    'down' => static fn (\stdClass $page) => $page,
    'upPath' => static fn (string $field) => $field,
    'downPath' => static fn (string $field) => $field,
];
