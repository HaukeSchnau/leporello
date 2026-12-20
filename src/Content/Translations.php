<?php

declare(strict_types=1);

namespace Leporello\Content;

use Leporello\Json;
use Leporello\Schema\Field;
use Leporello\Schema\Items;
use Leporello\Schema\SchemaError;
use Leporello\Schema\Sections;
use Leporello\Schema\Site;
use Leporello\Schema\Template;

/**
 * A Page's Translations, held against its Template and its source-language Fields. A Translation sits in
 * `translations.<lang>` under the path of the value it translates. The path names a translatable Field and,
 * inside sections and lists, each Section or list item by its ID, never by position:
 *
 *     title
 *     inhalt/se_…/titel
 *     inhalt/se_…/zeiten/it_…/tage
 *
 * A Translation is `{value, source}`, where `source` is the hash of the source value it was made from. It
 * is stale when that no longer matches the current source value. Stale is derived here, never stored.
 *
 * @phpstan-type Problem array{field?: string, lang: string, message: string}
 * @phpstan-type Stale array{lang: string, field: string}
 */
final class Translations
{
    private const string NOT_A_PATH = 'is not a Translation path: it names a Field, and inside sections and lists a Section or list item by its se_ or it_ ID';

    /** The hash a Translation records of its source value: SHA-256 of its canonical JSON, cut to 16 hex characters. */
    public static function source(mixed $value): string
    {
        return substr(hash('sha256', Json::canonical($value)), 0, 16);
    }

    /**
     * What is wrong with every Translation on the Page, and which of the valid ones are stale.
     *
     * @return array{list<Problem>, list<Stale>}
     */
    public static function check(Page $page, Template $template, Site $site): array
    {
        $languages = $site->translationLanguages();
        $problems = [];
        $stale = [];
        foreach ($page->translations() as $lang => $byPath) {
            if (!in_array($lang, $languages, true)) {
                $into = $languages === [] ? 'it has no Translations' : 'it translates into ' . implode(', ', $languages);
                $problems[] = ['lang' => $lang, 'message' => "the Site does not translate into $lang; $into"];
                continue;
            }
            if (!$byPath instanceof \stdClass) {
                $problems[] = ['lang' => $lang, 'message' => 'must be an object of Translations by Field path, got ' . self::show($byPath)];
                continue;
            }
            foreach (get_object_vars($byPath) as $path => $translation) {
                $path = (string) $path;
                [$field, $source, $message] = self::resolve($path, $page, $template, $site);
                $found = $field === null ? [['field' => $path, 'message' => $message]] : self::problems($field, $path, $translation, $site);
                foreach ($found as $problem) {
                    $problems[] = ['field' => $problem['field'], 'lang' => $lang, 'message' => $problem['message']];
                }
                if ($found === [] && $translation instanceof \stdClass && $translation->source !== self::source($source)) {
                    $stale[] = ['lang' => $lang, 'field' => $path];
                }
            }
        }

        return [$problems, $stale];
    }

    /** The hash of the source value a Translation path names, or `null` when it names no translatable Field. */
    public static function sourceOf(string $path, Page $page, Template $template, Site $site): ?string
    {
        [$field, $source] = self::resolve($path, $page, $template, $site);

        return $field === null ? null : self::source($source);
    }

    /**
     * The translatable Field a path names and its source value, or why it names none.
     *
     * @return array{?Field, mixed, string}
     */
    private static function resolve(string $path, Page $page, Template $template, Site $site): array
    {
        $segments = explode('/', $path);
        if (count($segments) % 2 === 0) {
            return [null, null, self::NOT_A_PATH];
        }
        $field = $template->field($segments[0]);
        if ($field === null) {
            return [null, null, "is not a Field of the Template $template->name"];
        }
        $value = $page->field($segments[0]);
        for ($i = 1; $i < count($segments); $i += 2) {
            [$id, $name] = [$segments[$i], $segments[$i + 1]];
            $kind = match (true) {
                $field instanceof Sections => 'Section',
                $field instanceof Items => 'list item',
                default => null,
            };
            if ($kind === null || !Ids::is($kind === 'Section' ? 'se' : 'it', $id)) {
                return [null, null, self::NOT_A_PATH];
            }
            $item = self::item($value, $id);
            if ($item === null) {
                return [null, null, 'has nothing to translate: ' . implode('/', array_slice($segments, 0, $i)) . " has no $kind $id"];
            }
            if ($field instanceof Items) {
                $owner = "the list $field->name";
                $field = $field->field($name);
            } else {
                try {
                    $type = $site->sectionType(is_string($item->type ?? null) ? $item->type : '');
                } catch (SchemaError) {
                    return [null, null, "has nothing to translate: the Section $id has no Section type of the Kit"];
                }
                $owner = "the Section type $type->name";
                $field = $type->field($name);
            }
            if ($field === null) {
                return [null, null, "is not a Field of $owner"];
            }
            $fields = $item->fields ?? null;
            $value = $fields instanceof \stdClass ? $fields->{$name} ?? null : null;
        }

        return $field->isTranslatable() ? [$field, $value, ''] : [null, null, 'is not translatable'];
    }

    /**
     * What is wrong with one Translation of $field, a `{value, source}` at $path.
     *
     * @return list<array{field: string, message: string}>
     */
    public static function problems(Field $field, string $path, mixed $translation, Site $site): array
    {
        $keys = $translation instanceof \stdClass ? array_keys(get_object_vars($translation)) : [];
        sort($keys);
        if (!$translation instanceof \stdClass || $keys !== ['source', 'value']) {
            return [['field' => $path, 'message' => 'a Translation is {"value", "source"}, got ' . self::show($translation)]];
        }
        $problems = [];
        if (!is_string($translation->source) || preg_match('/\A[0-9a-f]{16}\z/', $translation->source) !== 1) {
            $problems[] = ['field' => $path, 'message' => 'source must be 16 lowercase hex characters, got ' . self::show($translation->source)];
        }
        if ($translation->value === null) {
            $problems[] = ['field' => $path, 'message' => 'value is empty; remove the Translation instead'];
        } else {
            array_push($problems, ...$field->problems($translation->value, $path, $site));
        }

        return $problems;
    }

    private static function item(mixed $list, string $id): ?\stdClass
    {
        foreach (is_array($list) ? $list : [] as $item) {
            if ($item instanceof \stdClass && ($item->id ?? null) === $id) {
                return $item;
            }
        }

        return null;
    }

    private static function show(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '?';
    }
}
