<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\ContentError;

/** One value on one Page, addressed by page, field path and language, with its value before and after. */
final readonly class FieldChange
{
    public function __construct(
        public string $page,
        public string $field,
        public ?string $lang,
        public mixed $before,
        public mixed $after,
    ) {}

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

        return new self($change->page, $change->field, $lang, $change->before, $change->after);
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
}
