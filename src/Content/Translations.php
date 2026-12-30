<?php

declare(strict_types=1);

namespace Leporello\Content;

use Leporello\Json;
use Leporello\Render\UrlTree;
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
 * A list that each language has of its own (Items::perLanguage()) is translated whole, at its own path, and
 * nothing inside it has a Translation. Its items keep the IDs of those they were copied from.
 *
 * A Translation is `{value, source}`, where `source` is the hash of the source value it was made from. It
 * is stale when that no longer matches the current source value. Stale is derived here, never stored.
 *
 * `$slug` holds the Page's slug in the language, made from its folder name. A slug names a Page rather
 * than saying something, so a new German slug leaves the English one as good as it was: it is never
 * stale, and Publish never restamps it.
 *
 * @phpstan-type Problem array{field?: string, lang: string, message: string}
 * @phpstan-type Stale array{lang: string, field: string}
 */
final class Translations
{
    /** How a problem says that a Translation lies in a Section whose type the Kit has no more. */
    public const string NO_TYPE = 'has no Section type of the Kit';

    private const string NOT_A_PATH = 'is not a Translation path: it names a Field, and inside sections and lists a Section or list item by its se_ or it_ ID';

    /** How insideOwnList() starts. */
    public const string INSIDE_OWN_LIST = 'has no Translation of its own:';

    /** Why a Translation gets no source: its source text is empty. */
    public const string NOTHING = 'translates nothing: the text in the source language is empty';

    /** What is wrong with a Translation that says nothing. */
    public const string EMPTY = 'value is empty; remove the Translation instead';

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
                if ($path === UrlTree::SLUG) {
                    foreach (self::slugProblems($translation) as $message) {
                        $problems[] = ['field' => $path, 'lang' => $lang, 'message' => $message];
                    }
                    continue;
                }
                [$field, $source, $message, $hidden] = self::resolve($path, $page, $template, $site);
                $found = $field === null ? [['field' => $path, 'message' => $message]] : self::problems($field, $path, $translation, $site, $hidden);
                foreach ($found as $problem) {
                    $problems[] = ['field' => $problem['field'], 'lang' => $lang, 'message' => $problem['message']];
                }
                if ($found === [] && !$hidden && $translation instanceof \stdClass && $translation->source !== self::source($source)) {
                    $stale[] = ['lang' => $lang, 'field' => $path];
                }
            }
        }

        return [$problems, $stale];
    }

    /**
     * The state of every Translation the Page needs: each non-empty source value of a translatable Field, in
     * each translation language, is `current`, `stale` or `missing`. A Translation whose source value was
     * emptied is stale too: it still shows. A hidden Field needs none. A slug is not counted: it names the Page rather than saying
     * something.
     *
     * @return array<string, array<string, 'current'|'stale'|'missing'>> by language, then path
     */
    public static function states(Page $page, Template $template, Site $site): array
    {
        $sources = [];
        $hidden = $template->hidden((object) $page->fields());
        foreach ($page->fields() as $name => $value) {
            $field = $template->field($name);
            if ($field !== null && !isset($hidden[$name])) {
                $sources += iterator_to_array(self::sources($field, $name, $value, $site));
            }
        }
        $states = [];
        foreach ($site->translationLanguages() as $lang) {
            $states[$lang] = [];
            foreach ($sources as $path => $value) {
                $translation = $page->translation($lang, $path);
                $states[$lang][$path] = match (true) {
                    !$translation instanceof \stdClass => 'missing',
                    ($translation->source ?? null) === self::source($value) => 'current',
                    default => 'stale',
                };
            }
            $byPath = $page->translations()[$lang] ?? null;
            foreach ($byPath instanceof \stdClass ? array_keys(get_object_vars($byPath)) : [] as $path) {
                $path = (string) $path;
                [$field, , , $isHidden] = self::resolve($path, $page, $template, $site);
                if (!isset($sources[$path]) && $field !== null && !$isHidden) {
                    $states[$lang][$path] = 'stale';
                }
            }
        }

        return $states;
    }

    /**
     * How many of a Page's Translations are in each state, by language.
     *
     * @param array<string, array<string, 'current'|'stale'|'missing'>> $states
     * @return array<string, array{current: int, stale: int, missing: int}>
     */
    public static function counts(array $states): array
    {
        return array_map(static function (array $byPath): array {
            $counts = ['current' => 0, 'stale' => 0, 'missing' => 0];
            foreach ($byPath as $state) {
                $counts[$state]++;
            }

            return $counts;
        }, $states);
    }

    /**
     * The non-empty source values of translatable Fields at and below $path, by Translation path.
     *
     * @return \Generator<string, mixed>
     */
    private static function sources(Field $field, string $path, mixed $value, Site $site): \Generator
    {
        if ($value === null) {
            return;
        }
        if ($field->isTranslatable()) {
            yield $path => $value;

            return;
        }
        if (!$field instanceof Sections && !$field instanceof Items) {
            return;
        }
        foreach (is_array($value) ? $value : [] as $item) {
            if (!$item instanceof \stdClass || !is_string($item->id ?? null) || !($item->fields ?? null) instanceof \stdClass) {
                continue;
            }
            try {
                $owner = $field instanceof Items ? $field : $site->sectionType(is_string($item->type ?? null) ? $item->type : '');
            } catch (SchemaError) {
                continue;
            }
            $hidden = $owner->hidden($item->fields);
            foreach (get_object_vars($item->fields) as $name => $inner) {
                $innerField = $owner->field((string) $name);
                if ($innerField !== null && !isset($hidden[$name])) {
                    yield from self::sources($innerField, "$path/$item->id/$name", $inner, $site);
                }
            }
        }
    }

    /** The hash of the source value a Translation path names, or `null` when it names no translatable Field. */
    public static function sourceOf(string $path, Page $page, Template $template, Site $site): ?string
    {
        [$field, $source] = self::resolve($path, $page, $template, $site);

        return $field === null ? null : self::source($source);
    }

    /** @return array{?string, string} the hash of the source value a Translation path names, or null and why there is none */
    public static function sourceOrProblem(string $path, Page $page, Template $template, Site $site): array
    {
        [$field, $source, $message] = self::resolve($path, $page, $template, $site);

        return match (true) {
            $field === null => [null, $message],
            $source === null => [null, self::NOTHING],
            default => [self::source($source), ''],
        };
    }

    /**
     * The translatable Field a path names and its source value, or why it names none, and whether the Field
     * or one around it is hidden.
     *
     * @return array{?Field, mixed, string, bool}
     */
    private static function resolve(string $path, Page $page, Template $template, Site $site): array
    {
        $segments = explode('/', $path);
        if (count($segments) % 2 === 0) {
            return [null, null, self::NOT_A_PATH, false];
        }
        $field = $template->field($segments[0]);
        if ($field === null) {
            return [null, null, "is not a Field of the Template $template->name", false];
        }
        $value = $page->field($segments[0]);
        $hidden = isset($template->hidden((object) $page->fields())[$segments[0]]);
        for ($i = 1; $i < count($segments); $i += 2) {
            [$id, $name] = [$segments[$i], $segments[$i + 1]];
            $kind = match (true) {
                $field instanceof Sections => 'Section',
                $field instanceof Items => 'list item',
                default => null,
            };
            if ($kind === null || !Ids::is($kind === 'Section' ? 'se' : 'it', $id)) {
                return [null, null, self::NOT_A_PATH, false];
            }
            if ($field->isTranslatable()) {
                return [null, null, self::insideOwnList($field->name), false];
            }
            $item = self::item($value, $id);
            if ($item === null) {
                return [null, null, 'has nothing to translate: ' . implode('/', array_slice($segments, 0, $i)) . " has no $kind $id", false];
            }
            if ($field instanceof Items) {
                $holder = $field;
                $owner = "the list $field->name";
            } else {
                try {
                    $holder = $site->sectionType(is_string($item->type ?? null) ? $item->type : '');
                } catch (SchemaError) {
                    return [null, null, "has nothing to translate: the Section $id " . self::NO_TYPE, false];
                }
                $owner = "the Section type $holder->name";
            }
            $field = $holder->field($name);
            if ($field === null) {
                return [null, null, "is not a Field of $owner", false];
            }
            $fields = $item->fields ?? null;
            $value = $fields instanceof \stdClass ? $fields->{$name} ?? null : null;
            $hidden = $hidden || ($fields instanceof \stdClass && isset($holder->hidden($fields)[$name]));
        }

        return $field->isTranslatable() ? [$field, $value, '', $hidden] : [null, null, 'is not translatable', false];
    }

    /**
     * What is wrong with one Translation of $field, a `{value, source}` at $path. The value of a hidden Field is
     * nobody's concern in any language.
     *
     * @return list<array{field: string, message: string}>
     */
    public static function problems(Field $field, string $path, mixed $translation, Site $site, bool $hidden = false): array
    {
        $problems = array_map(static fn (string $message) => ['field' => $path, 'message' => $message], self::shapeProblems($translation));
        if ($problems === [] && !$hidden && $translation instanceof \stdClass && $translation->value !== null) {
            array_push($problems, ...$field->problems($translation->value, $path, $site));
        }

        return $problems;
    }

    /** @return list<string> */
    private static function slugProblems(mixed $translation): array
    {
        $problems = self::shapeProblems($translation);
        if ($problems === [] && $translation instanceof \stdClass && (!is_string($translation->value) || preg_match(UrlTree::SEGMENT, $translation->value) !== 1)) {
            $problems[] = 'a slug is lower-case letters and digits joined by single hyphens, got ' . self::show($translation->value);
        }

        return $problems;
    }

    /** Why nothing inside the list $name has a Translation: the list is one itself. */
    public static function insideOwnList(string $name): string
    {
        return self::INSIDE_OWN_LIST . " each language has its own list $name, translated as a whole";
    }

    /** Whether a Translation is `{value}` alone, which says it is made from the source value it is saved with. */
    public static function lacksSource(mixed $translation): bool
    {
        return $translation instanceof \stdClass && array_keys(get_object_vars($translation)) === ['value'];
    }

    /** @return list<string> what is wrong with a Translation's `{value, source}`, whatever it translates */
    private static function shapeProblems(mixed $translation): array
    {
        $keys = $translation instanceof \stdClass ? array_keys(get_object_vars($translation)) : [];
        sort($keys);
        if (self::lacksSource($translation)) {
            return ['has no source, the hash of the text it was made from; leporello translations:stamp fills it in'];
        }
        if (!$translation instanceof \stdClass || $keys !== ['source', 'value']) {
            return ['a Translation is {"value", "source"}, got ' . self::show($translation)];
        }
        $problems = [];
        if (!is_string($translation->source) || preg_match('/\A[0-9a-f]{16}\z/', $translation->source) !== 1) {
            $problems[] = 'source must be 16 lowercase hex characters, got ' . self::show($translation->source);
        }
        if ($translation->value === null) {
            $problems[] = self::EMPTY;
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
