<?php

declare(strict_types=1);

namespace Leporello\Schema;

/** A URL. Link Fields and links in rich text allow only `http`, `https` and `mailto`. */
final class Link extends Field
{
    public static function allows(string $href): bool
    {
        return preg_match('~\A(?:https?://[^\s/?#]+|mailto:[^\s@]+@)[^\s\x00-\x1f\x7f]*\z~i', $href) === 1;
    }

    /** @return list<string> */
    public static function hrefProblems(mixed $href): array
    {
        return is_string($href) && self::allows($href) ? [] : ['only http, https and mailto links are allowed, got ' . self::show($href)];
    }

    protected function type(): string
    {
        return 'link';
    }

    protected function valueProblems(mixed $value): array
    {
        return self::hrefProblems($value);
    }
}
