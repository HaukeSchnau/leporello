<?php

declare(strict_types=1);

namespace Leporello\Content;

use Leporello\ContentError;
use Leporello\Json;
use Leporello\Schema\Template;

/** One `page.json`: the truth for a Page's current state, always written in this key order. */
final readonly class Page
{
    /** The field of a Change set's change that sets a Page's place among its siblings. */
    public const string SORT = '$sort';

    /** The field of a Change set's change that sets who sees the Page, one of STATUSES. */
    public const string STATUS = '$status';

    /** What a Change set sets on the Page itself, which reads and writes like a Field (field(), withField()). */
    public const array OWN = [self::SORT, self::STATUS];

    /** Public and in menus and lists, public only, and not public. */
    public const array STATUSES = ['listed', 'unlisted', 'draft'];

    /** The ID of the one Page without an address, which holds the Site Fields. It is the same on every Site, so it can be edited before its file exists. */
    public const string SITE = 'pg_0000000000000000000000S1TE';

    private const array KEYS = ['format', 'id', 'template', 'status', 'sort', 'fields', 'translations'];

    /**
     * @param ?int $sort the Page's place among the Pages of its folder, from 1; null when no one gave it one (Pages::inOrder())
     * @param \stdClass $fields Field values in their stored order; never changed after construction
     */
    private function __construct(
        public int $format,
        public string $id,
        public string $template,
        public string $status,
        public ?int $sort,
        private \stdClass $fields,
        private ?\stdClass $translations,
    ) {}

    /** The Page of the Site Fields while it has no file: every value is empty. */
    public static function emptySite(int $format): self
    {
        return new self($format, self::SITE, Template::SITE, 'unlisted', null, new \stdClass(), null);
    }

    public static function fromJson(string $json, string $path): self
    {
        try {
            $page = Json::decode($json);
        } catch (\JsonException $e) {
            throw new ContentError("$path is not valid JSON: {$e->getMessage()}");
        }

        return self::fromDecoded($page, $path);
    }

    public static function fromDecoded(mixed $page, string $path): self
    {
        if (!$page instanceof \stdClass) {
            throw new ContentError("$path must hold a JSON object.");
        }
        $unknown = array_diff(array_keys(get_object_vars($page)), self::KEYS);
        if ($unknown !== []) {
            throw new ContentError("$path has unknown keys: " . implode(', ', $unknown) . '.');
        }
        $translations = $page->translations ?? null;
        if (
            !is_int($page->format ?? null)
            || !is_string($page->id ?? null) || !Ids::isPage($page->id)
            || !is_string($page->template ?? null)
            || !is_string($page->status ?? null)
            || !($page->fields ?? null) instanceof \stdClass
            || !($translations === null || $translations instanceof \stdClass)
        ) {
            throw new ContentError("$path needs format, a pg_ id, template, status and fields.");
        }

        $sort = null;
        if (property_exists($page, 'sort')) {
            $sort = self::isSort($page->sort) ? $page->sort : throw new ContentError("$path: sort must be a whole number from 1.");
        }

        return new self($page->format, $page->id, $page->template, $page->status, $sort, $page->fields, $translations);
    }

    /** Names the Page as it is, so that a reader can say later which state they read. Any change to it gives another. */
    public function version(): string
    {
        return substr(hash('sha256', $this->toJson()), 0, 12);
    }

    /** A Field's value, or what OWN names. */
    public function field(string $name): mixed
    {
        return match ($name) {
            self::SORT => $this->sort,
            self::STATUS => $this->status,
            default => $this->fields->{$name} ?? null,
        };
    }

    /** A Field's value in $lang: its Translation's value, or the source value when it has none. Null is the source language. */
    public function fieldIn(string $name, ?string $lang): mixed
    {
        $translation = $lang === null ? null : $this->translation($lang, $name);

        return $translation instanceof \stdClass && property_exists($translation, 'value') ? $translation->value : $this->field($name);
    }

    /** @return array<string, mixed> every stored Field value by name, `null` for an empty one */
    public function fields(): array
    {
        $fields = [];
        foreach (get_object_vars($this->fields) as $name => $value) {
            $fields[(string) $name] = $value;
        }

        return $fields;
    }

    /** @throws ContentError when $value is no place, at SORT, or no status, at STATUS */
    public function withField(string $name, mixed $value): self
    {
        if ($name === self::SORT) {
            $sort = $value === null || self::isSort($value) ? $value : throw new ContentError('must be a whole number from 1, or null');

            return new self($this->format, $this->id, $this->template, $this->status, $sort, $this->fields, $this->translations);
        }
        if ($name === self::STATUS) {
            return new self($this->format, $this->id, $this->template, self::status($value), $this->sort, $this->fields, $this->translations);
        }
        $fields = clone $this->fields;
        $fields->{$name} = $value;

        return new self($this->format, $this->id, $this->template, $this->status, $this->sort, $fields, $this->translations);
    }

    /** @return array<string, mixed> each language's Translations, as stored, by language */
    public function translations(): array
    {
        $translations = [];
        foreach (get_object_vars($this->translations ?? new \stdClass()) as $lang => $byPath) {
            $translations[(string) $lang] = $byPath;
        }

        return $translations;
    }

    /** The Translation at a Field path, `null` when there is none. */
    public function translation(string $lang, string $path): mixed
    {
        $byPath = $this->translations->{$lang} ?? null;

        return $byPath instanceof \stdClass ? $byPath->{$path} ?? null : null;
    }

    /** A Translation set at the end of its language, or removed by `null`. An empty language and block go. */
    public function withTranslation(string $lang, string $path, mixed $translation): self
    {
        $translations = $this->translations === null ? new \stdClass() : clone $this->translations;
        $byPath = $translations->{$lang} ?? null;
        $byPath = $byPath instanceof \stdClass ? clone $byPath : new \stdClass();
        if ($translation === null) {
            unset($byPath->{$path});
        } else {
            $byPath->{$path} = $translation;
        }
        if (get_object_vars($byPath) === []) {
            unset($translations->{$lang});
        } else {
            $translations->{$lang} = $byPath;
        }

        return new self($this->format, $this->id, $this->template, $this->status, $this->sort, $this->fields, get_object_vars($translations) === [] ? null : $translations);
    }

    public function toJson(): string
    {
        $page = [
            'format' => $this->format,
            'id' => $this->id,
            'template' => $this->template,
            'status' => $this->status,
        ]
            + ($this->sort === null ? [] : ['sort' => $this->sort])
            + ['fields' => $this->fields];
        if ($this->translations !== null) {
            $page['translations'] = $this->translations;
        }

        return Json::encode($page);
    }

    /** @throws ContentError when $value is none of STATUSES */
    public static function status(mixed $value): string
    {
        return is_string($value) && in_array($value, self::STATUSES, true) ? $value : throw new ContentError('must be one of ' . implode(', ', self::STATUSES));
    }

    /** @phpstan-assert-if-true int<1, max> $value */
    private static function isSort(mixed $value): bool
    {
        return is_int($value) && $value >= 1;
    }
}
