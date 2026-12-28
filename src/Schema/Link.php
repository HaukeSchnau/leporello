<?php

declare(strict_types=1);

namespace Leporello\Schema;

use Leporello\Content\Ids;

/**
 * A link target. Link Fields and links in rich text allow external URLs with `http`, `https`,
 * `mailto` or `tel`, or a reference to a Page or media file by ID (`pg_…`, `md_…`), which may end
 * in a `#fragment`. A reference renders as the target's current URL.
 */
final class Link extends Field
{
    private const string EXTERNAL = '~\A(?:(?:https?://[^\s/?#]+|mailto:[^\s@]+@)[^\s\x00-\x1f\x7f]*|tel:\+?[0-9][0-9().-]{2,29})\z~i';

    /** URI unreserved characters, plus `=` for fragments such as a PDF's `#page=2`. */
    private const string FRAGMENT = '/\A[A-Za-z0-9._~=-]+\z/';

    private bool $website = false;

    /** Only the address of another website, such as a profile in a social network. The panel then asks for the address alone. */
    public function website(): static
    {
        $this->website = true;

        return $this;
    }

    public static function allows(string $href): bool
    {
        return preg_match(self::EXTERNAL, $href) === 1 || self::reference($href) !== null;
    }

    /**
     * The Page or media ID $href refers to, and its fragment, or null when it is no reference.
     *
     * @return array{string, ?string}|null
     */
    public static function reference(string $href): ?array
    {
        $id = strstr($href, '#', true);
        [$id, $fragment] = $id === false ? [$href, null] : [$id, substr($href, strlen($id) + 1)];
        $isId = Ids::isPage($id) || Ids::isMedia($id);

        return $isId && ($fragment === null || preg_match(self::FRAGMENT, $fragment) === 1) ? [$id, $fragment] : null;
    }

    /** @return list<string> */
    public static function hrefProblems(mixed $href): array
    {
        return is_string($href) && self::allows($href)
            ? []
            : ['only http, https, mailto and tel links, or a pg_ or md_ ID with an optional #fragment, are allowed, got ' . self::show($href)];
    }

    protected function type(): string
    {
        return 'link';
    }

    protected function rules(): array
    {
        return $this->website ? ['website' => true] : [];
    }

    protected function valueProblems(mixed $value): array
    {
        $problems = self::hrefProblems($value);

        return $problems !== [] || !$this->website || (is_string($value) && preg_match('~\Ahttps?://~i', $value) === 1)
            ? $problems
            : ['only the http or https address of a website is allowed here, got ' . self::show($value)];
    }
}
