<?php

declare(strict_types=1);

// Format 1 to 2 with no way back, as a major may ship: it has no `down` and no `downPath`.

return [
    'from' => 1,
    'to' => 2,
    'up' => static fn (\stdClass $page) => $page,
    'down' => null,
    'upPath' => static fn (string $field) => $field,
    'downPath' => null,
];
