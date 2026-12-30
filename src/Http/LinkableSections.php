<?php

declare(strict_types=1);

namespace Leporello\Http;

use Leporello\Content\Ids;
use Leporello\Content\Page;
use Leporello\Schema\Sections;
use Leporello\Schema\Site;
use Leporello\Schema\Text;

/** The Sections of a Page a link can lead to, as `pg_…#se_…`: those a visitor sees, in order. */
final class LinkableSections
{
    /** @return list<array{id: string, type: string, text: ?string}> `text` is the first text in the Section, which tells two of one type apart */
    public static function of(Page $page, Site $schema): array
    {
        $template = $schema->template($page->template);
        $sections = [];
        foreach ($page->fields() as $name => $stack) {
            if (!$template?->field($name) instanceof Sections || !is_array($stack)) {
                continue;
            }
            foreach ($stack as $section) {
                if (!$section instanceof \stdClass || ($section->hidden ?? false) === true) {
                    continue;
                }
                [$id, $type] = [$section->id ?? null, $section->type ?? null];
                if (Ids::is('se', $id) && is_string($type) && $schema->hasSectionType($type)) {
                    $sections[] = ['id' => $id, 'type' => $type, 'text' => self::text($schema, $type, $section->fields ?? null)];
                }
            }
        }

        return $sections;
    }

    private static function text(Site $schema, string $type, mixed $fields): ?string
    {
        // A Field that another one's value hides says nothing on the Page.
        foreach ($fields instanceof \stdClass ? array_diff_key(get_object_vars($fields), $schema->sectionType($type)->hidden($fields)) : [] as $name => $value) {
            if (is_string($value) && $schema->sectionType($type)->field((string) $name) instanceof Text) {
                return $value;
            }
        }

        return null;
    }
}
