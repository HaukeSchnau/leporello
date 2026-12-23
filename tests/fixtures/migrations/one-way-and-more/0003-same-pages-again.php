<?php

declare(strict_types=1);

// Format 2 to 3 with nothing to rewrite: each Page keeps its Fields, so only its `format` moves.

return [
    'from' => 2,
    'to' => 3,
    'up' => static fn (\stdClass $page) => $page,
    'down' => static fn (\stdClass $page) => $page,
    'upPath' => static fn (string $field) => $field,
    'downPath' => static fn (string $field) => $field,
];
