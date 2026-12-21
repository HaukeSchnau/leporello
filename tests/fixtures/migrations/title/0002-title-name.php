<?php

declare(strict_types=1);

// Format 1 to 2: every Page's Field `title` is called `name`. The path rewriter looks at the path
// alone, as the spec's example does, so a media file's own `title` reaches it by name too.

$rename = static function (\stdClass $page, string $old, string $new): \stdClass {
    $fields = new \stdClass();
    foreach ($page->fields instanceof \stdClass ? get_object_vars($page->fields) : [] as $key => $value) {
        $fields->{$key === $old ? $new : $key} = $value;
    }
    $page->fields = $fields;

    return $page;
};

return [
    'from' => 1,
    'to' => 2,
    'up' => static fn (\stdClass $page) => $rename($page, 'title', 'name'),
    'down' => static fn (\stdClass $page) => $rename($page, 'name', 'title'),
    'upPath' => static fn (string $field) => $field === 'title' ? 'name' : $field,
    'downPath' => static fn (string $field) => $field === 'name' ? 'title' : $field,
];
