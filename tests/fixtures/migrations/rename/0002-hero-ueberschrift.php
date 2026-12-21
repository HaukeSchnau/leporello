<?php

declare(strict_types=1);

// Format 1 to 2: the hero Section's Field `titel` is called `ueberschrift`. Its Translations move
// with it. Other Section types keep their `titel`, so a path rewrite looks the Section up on the Page.

/** @return list<array{string, string, \stdClass, \stdClass}> each hero Section's sections Field, ID, Section and Fields */
$heroes = static function (?\stdClass $page): array {
    $heroes = [];
    $fields = $page->fields ?? null;
    foreach ($fields instanceof \stdClass ? get_object_vars($fields) : [] as $name => $value) {
        foreach (is_array($value) ? $value : [] as $section) {
            $id = $section instanceof \stdClass ? $section->id ?? null : null;
            $fields = $section instanceof \stdClass ? $section->fields ?? null : null;
            if ($section instanceof \stdClass && ($section->type ?? null) === 'hero' && $fields instanceof \stdClass && is_string($id)) {
                $heroes[] = [(string) $name, $id, $section, $fields];
            }
        }
    }

    return $heroes;
};

$rename = static function (\stdClass $page, string $old, string $new) use ($heroes): \stdClass {
    foreach ($heroes($page) as [$name, $id, $section, $fields]) {
        $renamed = new \stdClass();
        foreach (get_object_vars($fields) as $key => $field) {
            $renamed->{$key === $old ? $new : $key} = $field;
        }
        $section->fields = $renamed;
        $translations = $page->translations ?? null;
        foreach ($translations instanceof \stdClass ? get_object_vars($translations) : [] as $lang => $byPath) {
            $moved = new \stdClass();
            foreach ($byPath instanceof \stdClass ? get_object_vars($byPath) : [] as $path => $translation) {
                $moved->{$path === "$name/$id/$old" ? "$name/$id/$new" : $path} = $translation;
            }
            $translations->{$lang} = $moved;
        }
    }

    return $page;
};

$path = static fn (string $old, string $new) => static function (string $field, ?\stdClass $page) use ($heroes, $old, $new): string {
    foreach ($heroes($page) as [$name, $id]) {
        if ($field === "$name/$id/$old") {
            return "$name/$id/$new";
        }
    }

    return $field;
};

return [
    'from' => 1,
    'to' => 2,
    'up' => static fn (\stdClass $page) => $rename($page, 'titel', 'ueberschrift'),
    'down' => static fn (\stdClass $page) => $rename($page, 'ueberschrift', 'titel'),
    'upPath' => $path('titel', 'ueberschrift'),
    'downPath' => $path('ueberschrift', 'titel'),
];
