<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\Content\Page;
use Leporello\ContentError;

/** One value on one Page, addressed by page, field path and language, with its value before and after. */
final readonly class FieldChange
{
    /** The `lang` that a log entry gives what a Change set sets on the Page itself (Page::OWN): the ISO 639-2 code for "no linguistic content". */
    private const string NO_LANGUAGE = 'zxx';

    public function __construct(
        public string $page,
        public string $field,
        public ?string $lang,
        public mixed $before,
        public mixed $after,
    ) {}

    /** A change as a pending file or a log entry holds it. */
    public static function fromJson(mixed $change, string $at): self
    {
        $lang = $change instanceof \stdClass ? $change->lang ?? null : null;
        if (
            !$change instanceof \stdClass
            || !is_string($change->page ?? null)
            || !is_string($change->field ?? null)
            || !property_exists($change, 'before')
            || !property_exists($change, 'after')
            || !($lang === null || is_string($lang))
        ) {
            throw new ContentError("$at needs page, field, before and after, and lang if any must be a string.");
        }

        $values = ['before' => $change->before, 'after' => $change->after];
        foreach (($change->sort ?? null) instanceof \stdClass ? get_object_vars($change->sort) : [] as $side => $sort) {
            if (($values[$side] ?? null) instanceof \stdClass) {
                $values[$side]->sort = $sort;
            }
        }

        return new self($change->page, $change->field, $lang === self::NO_LANGUAGE && in_array($change->field, Page::OWN, true) ? null : $lang, $values['before'], $values['after']);
    }

    /**
     * Whether this change addresses a Translation in `translations.<lang>` rather than a source-language
     * value in `fields`. Its `before` and `after` are then the whole `{value, source}`, or `null` for none.
     */
    public function translates(string $sourceLanguage): bool
    {
        return $this->lang !== null && $this->lang !== $sourceLanguage;
    }

    /** What this change addresses, without its values, so whoever keeps many of them doesn't keep those. */
    public function address(): self
    {
        return new self($this->page, $this->field, $this->lang, null, null);
    }

    /** The same change with another `after`. */
    public function withAfter(mixed $after): self
    {
        return new self($this->page, $this->field, $this->lang, $this->before, $after);
    }

    /** The change that undoes this one. */
    public function inverse(): self
    {
        return new self($this->page, $this->field, $this->lang, $this->after, $this->before);
    }

    /** @return array<string, mixed> */
    public function toJson(): array
    {
        return ['page' => $this->page, 'field' => $this->field]
            + ($this->lang === null ? [] : ['lang' => $this->lang])
            + ['before' => $this->before, 'after' => $this->after];
    }

    /**
     * The change as a log entry holds it, so that 0.1.0 can read the log after a rollback. It refuses a
     * whole Page with a `sort`, which therefore stands beside `before` and `after`. It takes `$sort` and
     * `$status` for broken Field paths unless they name a language, so they name NO_LANGUAGE.
     *
     * @return array<string, mixed>
     */
    public function toLog(): array
    {
        $json = $this->toJson();
        if (in_array($this->field, Page::OWN, true)) {
            return ['page' => $this->page, 'field' => $this->field, 'lang' => self::NO_LANGUAGE] + $json;
        }
        $sort = [];
        foreach ($this->field === '$page' ? ['before', 'after'] : [] as $side) {
            $page = $json[$side];
            if ($page instanceof \stdClass && isset($page->sort)) {
                $sort[$side] = $page->sort;
                $json[$side] = clone $page;
                unset($json[$side]->sort);
            }
        }

        return $json + ($sort === [] ? [] : ['sort' => $sort]);
    }
}
