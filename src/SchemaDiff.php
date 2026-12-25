<?php

declare(strict_types=1);

namespace Leporello;

use Leporello\Content\Page;
use Leporello\Content\Pages;
use Leporello\Content\Translations;
use Leporello\Media\MediaFile;
use Leporello\Render\UrlTree;
use Leporello\Schema\Template;
use Leporello\Schema\When;

/**
 * What a Schema change does to Content, for `leporello schema:diff`. It compares two Schema dumps,
 * the one Content was written against and the changed one, and reads every Page and media record:
 *
 * - **orphaned:** a stored value that no Field of the new Schema holds. A Section whose type left the
 *   Kit is orphaned whole, and so is a Page whose Template is gone (at the path `$page`).
 * - **missing:** an empty value of a Field that the new Schema requires there and the old one did not.
 * - **stale:** a Translation of a Field whose type changes. The source value must be migrated to the
 *   new type, so the Translation no longer matches it.
 * - **orphanedTranslations:** a Translation the new Schema has no translatable Field for, or one in a
 *   language the Site no longer translates into.
 *
 * Each list groups its entries by where they sit in the Schema. A renamed Field reads as an orphaned
 * one and a new one: only a migration knows they are the same, and it carries the Translations along.
 * What was already wrong before the change is `check`'s to report and is left out, except orphaned
 * values, which read the same either way.
 *
 * @phpstan-type FieldInfo array{type: string, required: bool, translatable: bool, when: mixed}
 * @phpstan-type Shape array{languages: list<string>, owners: array<string, array<string, FieldInfo>>}
 * @phpstan-type Entry array{file: string, page: string, lang?: string, field: string}
 * @phpstan-type Group array{schema: string, from?: string, to?: string, message?: string, pages: list<Entry>}
 */
final class SchemaDiff
{
    /** @var array<'orphaned'|'missing'|'stale'|'orphanedTranslations', array<string, Group>> each list's groups, by what they share */
    private array $found = ['orphaned' => [], 'missing' => [], 'stale' => [], 'orphanedTranslations' => []];

    /**
     * @param Shape $old
     * @param Shape $new
     */
    private function __construct(
        private readonly array $old,
        private readonly array $new,
    ) {}

    /**
     * @param array<mixed> $old the dump Content was written against
     * @param array<mixed> $new the changed Schema's dump
     * @param string $content the Site's `content/` folder
     * @param string $media the Site's `media/` folder
     * @return array<'orphaned'|'missing'|'stale'|'orphanedTranslations', list<Group>>
     */
    public static function of(array $old, array $new, string $content, string $media): array
    {
        $diff = new self(self::shape($old), self::shape($new));
        foreach (Pages::files($content) as $path) {
            $file = 'content' . substr($path, strlen($content));
            $diff->page(Page::fromJson((string) file_get_contents($path), $file), $file);
        }
        foreach (glob("$media/*/media.json") ?: [] as $path) {
            $file = 'media/' . basename(dirname($path)) . '/media.json';
            $record = MediaFile::fromJson((string) file_get_contents($path), $file);
            // A media file's Fields are Leporello's own, so only the Site's languages reach them.
            foreach ($record->translations() as $lang => $byField) {
                foreach ($byField instanceof \stdClass ? array_keys(get_object_vars($byField)) : [] as $field) {
                    $diff->droppedLanguage($lang, ['file' => $file, 'page' => $record->id, 'lang' => $lang, 'field' => (string) $field]);
                }
            }
        }

        return array_map(array_values(...), $diff->found);
    }

    private function page(Page $page, string $file): void
    {
        $owner = self::ownerOf($page);
        if (!isset($this->new['owners'][$owner])) {
            // Its Translations go with it.
            $this->add('orphaned', ['schema' => $owner], ['file' => $file, 'page' => $page->id, 'field' => '$page']);

            return;
        }
        $this->fields($owner, (object) $page->fields(), '', ['file' => $file, 'page' => $page->id]);
        foreach ($page->translations() as $lang => $byPath) {
            foreach ($byPath instanceof \stdClass ? array_keys(get_object_vars($byPath)) : [] as $path) {
                $entry = ['file' => $file, 'page' => $page->id, 'lang' => $lang, 'field' => (string) $path];
                if (!$this->droppedLanguage($lang, $entry) && $path !== UrlTree::SLUG) {
                    $this->translation($page, (string) $path, $entry);
                }
            }
        }
    }

    /** Where a Page's Fields sit in the Schema: `templates/termin`, or `site` for the Site Fields. */
    private static function ownerOf(Page $page): string
    {
        return $page->id === Page::SITE ? Template::SITE : "templates/$page->template";
    }

    /**
     * The values of one object of Fields, and what each Field holds inside.
     *
     * @param string $owner where the Fields sit in the Schema: `templates/termin`, `sectionTypes/hero`
     * @param string $at their Field path, '' for a Page's own Fields
     * @param array{file: string, page: string, lang?: string} $record the file and ID the values belong to, and the language of a list that has its own
     */
    private function fields(string $owner, \stdClass $values, string $at, array $record): void
    {
        $old = $this->old['owners'][$owner] ?? [];
        $new = $this->new['owners'][$owner] ?? [];
        foreach (get_object_vars($values) as $name => $value) {
            $name = (string) $name;
            $path = $at === '' ? $name : "$at/$name";
            $field = $new[$name] ?? null;
            if ($field === null) {
                $this->add('orphaned', ['schema' => "$owner/$name"], $record + ['field' => $path]);
            } elseif ($value !== null) {
                $this->inside("$owner/$name", $field['type'], $value, $path, $record);
            }
        }
        [$hidden, $wasHidden] = [When::hidden($new, $values), When::hidden($old, $values)];
        foreach ($new as $name => $field) {
            $wasRequired = ($old[$name]['required'] ?? false) && !isset($wasHidden[$name]);
            if ($field['required'] && !isset($hidden[$name]) && !$wasRequired && ($values->{$name} ?? null) === null) {
                $path = $at === '' ? $name : "$at/$name";
                $this->add('missing', ['schema' => "$owner/$name"], $record + ['field' => $path]);
            }
        }
    }

    /**
     * The Fields inside a sections, list or rich text value: its Sections, list items and Embeds.
     *
     * @param array{file: string, page: string, lang?: string} $record
     */
    private function inside(string $schema, string $type, mixed $value, string $path, array $record): void
    {
        $items = match ($type) {
            'sections' => array_map(static fn (array $section) => [$section, "sectionTypes/{$section['type']}"], self::withFields($value)),
            'list' => array_map(static fn (array $item) => [$item, $schema], self::withFields($value)),
            'richtext' => array_map(static fn (array $embed) => [$embed, "embeds/{$embed['type']}"], self::withFields(self::embeds($value))),
            default => [],
        };
        foreach ($items as [$item, $owner]) {
            $itemPath = "$path/{$item['id']}";
            if (!isset($this->new['owners'][$owner])) {
                $this->add('orphaned', ['schema' => $owner], $record + ['field' => $itemPath]);
            } else {
                $this->fields($owner, $item['fields'], $itemPath, $record);
            }
        }
    }

    /** @param array{file: string, page: string, lang: string, field: string} $entry */
    private function translation(Page $page, string $path, array $entry): void
    {
        [, $was] = self::resolve($this->old, $page, $path);
        if ($was === null) {
            return;
        }
        [$schema, $now, $message] = self::resolve($this->new, $page, $path);
        if ($now === null) {
            $this->add('orphanedTranslations', ['schema' => $schema, 'message' => $message], $entry);
        } elseif ($now['type'] !== $was['type']) {
            $this->add('stale', ['schema' => $schema, 'from' => $was['type'], 'to' => $now['type']], $entry);
        } elseif ($now['type'] === 'list') {
            $translation = $page->translation($entry['lang'], $path);
            $this->inside($schema, 'list', $translation instanceof \stdClass ? $translation->value ?? null : null, $path, ['file' => $entry['file'], 'page' => $entry['page'], 'lang' => $entry['lang']]);
        }
    }

    /**
     * Whether the change drops the Translation's language, which orphans it.
     *
     * @param Entry&array{lang: string} $entry
     */
    private function droppedLanguage(string $lang, array $entry): bool
    {
        if (in_array($lang, $this->new['languages'], true)) {
            return false;
        }
        if (in_array($lang, $this->old['languages'], true)) {
            $this->add('orphanedTranslations', ['schema' => 'languages', 'message' => "the Site no longer translates into $lang"], $entry);
        }

        return true;
    }

    /**
     * The translatable Field a Translation path names under $shape, and where it sits in the Schema,
     * or why it names none.
     *
     * @param Shape $shape
     * @return array{string, ?FieldInfo, string}
     */
    private static function resolve(array $shape, Page $page, string $path): array
    {
        $segments = explode('/', $path);
        [$owner, $noun] = [self::ownerOf($page), "the Template $page->template"];
        $values = (object) $page->fields();
        for ($i = 0; $i < count($segments); $i += 2) {
            $name = $segments[$i];
            $schema = "$owner/$name";
            $field = $shape['owners'][$owner][$name] ?? null;
            if ($field === null) {
                return [$schema, null, "is not a Field of $noun"];
            }
            if (!isset($segments[$i + 1])) {
                return $field['translatable'] ? [$schema, $field, ''] : [$schema, null, 'is not translatable'];
            }
            if ($field['type'] === 'list' && $field['translatable']) {
                return [$schema, null, Translations::insideOwnList($name)];
            }
            $item = null;
            foreach (self::withFields($values->{$name} ?? null) as $candidate) {
                $item = $candidate['id'] === $segments[$i + 1] ? $candidate : $item;
            }
            $holds = implode('/', array_slice($segments, 0, $i + 2));
            if ($item === null) {
                return [$schema, null, "has nothing to translate: the Page has no $holds"];
            }
            [$owner, $noun] = match ($field['type']) {
                'list' => [$schema, "the list $name"],
                'sections' => ["sectionTypes/{$item['type']}", "the Section type {$item['type']}"],
                default => [$schema, ''],
            };
            if (!isset($shape['owners'][$owner])) {
                return [$owner, null, "has nothing to translate: no Field of the Schema holds $holds"];
            }
            $values = $item['fields'];
        }

        return [$path, null, 'is not a Translation path'];
    }

    /**
     * @param 'orphaned'|'missing'|'stale'|'orphanedTranslations' $list
     * @param array{schema: string, from?: string, to?: string, message?: string} $group
     * @param Entry $entry
     */
    private function add(string $list, array $group, array $entry): void
    {
        $key = implode("\0", $group);
        $this->found[$list][$key] ??= $group + ['pages' => []];
        $this->found[$list][$key]['pages'][] = $entry;
    }

    /**
     * The parts of a dump the diff reads: the languages, and each Field by its owner's place in the
     * Schema. A list's own Fields are owned by the list: `sectionTypes/oeffnungszeiten/zeiten`.
     *
     * @param array<mixed> $dump
     * @return Shape
     */
    private static function shape(array $dump): array
    {
        $owners = [];
        foreach (['templates', 'sectionTypes', 'embeds'] as $kind) {
            foreach (is_array($dump[$kind] ?? null) ? $dump[$kind] : [] as $name => $entry) {
                self::owner($owners, "$kind/$name", is_array($entry) ? $entry['fields'] ?? null : null);
            }
        }
        if (is_array($dump[Template::SITE] ?? null)) {
            self::owner($owners, Template::SITE, $dump[Template::SITE]['fields'] ?? null);
        }
        $languages = is_array($dump['languages'] ?? null) ? array_values(array_filter($dump['languages'], is_string(...))) : [];

        return ['languages' => $languages, 'owners' => $owners];
    }

    /** @param array<string, array<string, FieldInfo>> $owners */
    private static function owner(array &$owners, string $owner, mixed $fields): void
    {
        $owners[$owner] = [];
        foreach (is_array($fields) ? $fields : [] as $field) {
            if (!is_array($field) || !is_string($field['name'] ?? null) || !is_string($field['type'] ?? null)) {
                continue;
            }
            $owners[$owner][$field['name']] = [
                'type' => $field['type'],
                'required' => ($field['required'] ?? false) === true,
                'translatable' => ($field['translatable'] ?? false) === true,
                'when' => $field['when'] ?? null,
            ];
            if ($field['type'] === 'list') {
                self::owner($owners, "$owner/{$field['name']}", $field['fields'] ?? null);
            }
        }
    }

    /**
     * The Sections, list items or Embed attributes in $list that carry an ID and their Fields, with
     * their type, '' for a list item. Others are invalid Content, which `check` reports.
     *
     * @return list<array{id: string, fields: \stdClass, type: string}>
     */
    private static function withFields(mixed $list): array
    {
        $found = [];
        foreach (is_array($list) ? $list : [] as $item) {
            if ($item instanceof \stdClass && is_string($item->id ?? null) && ($item->fields ?? null) instanceof \stdClass) {
                $found[] = ['id' => $item->id, 'fields' => $item->fields, 'type' => is_string($item->type ?? null) ? $item->type : ''];
            }
        }

        return $found;
    }

    /**
     * The attributes of every Embed in a rich text value, at any depth.
     *
     * @return list<mixed>
     */
    private static function embeds(mixed $node): array
    {
        if (is_array($node)) {
            return array_merge(...array_map(self::embeds(...), array_values($node)));
        }
        if (!$node instanceof \stdClass) {
            return [];
        }
        if (($node->type ?? null) === 'embed') {
            return [$node->attrs ?? null];
        }

        return self::embeds($node->content ?? null);
    }
}
