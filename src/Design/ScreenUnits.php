<?php

declare(strict_types=1);

namespace Leporello\Design;

/**
 * The Site's styles for the panel's preview, whose frame is as tall as its page, so that the panel
 * scrolls. There `100vh` would be the height of the page, and the frame and a Section that tall would make
 * each other taller without end. So every unit of the viewport's height, and a percentage height on the
 * root element, counts in `--leporello-vh` instead: a hundredth of the height a visitor's screen has, which
 * the panel sets on the page (panel/src/Canvas.ts). Everything else stays as the Site wrote it, media
 * queries too, which take no `var()`.
 */
final readonly class ScreenUnits
{
    /** What the query of the bundle's URL starts with that asks for the bundle in these units. */
    private const string QUERY = 'vorschau';

    /** A hundredth of the screen's height. Until the panel has named it, the frame's. */
    private const string UNIT = 'var(--leporello-vh, 1vh)';

    /** What holds no length: strings, comments, `url()`, the conditions of at-rules, and in selectors escaped names and attributes. */
    private const string SKIPPED = '"(?:[^"\\\\]|\\\\.)*+"|\'(?:[^\'\\\\]|\\\\.)*+\'|/\*.*?\*/|\burl\(\s*(?:"(?:[^"\\\\]|\\\\.)*+"|\'(?:[^\'\\\\]|\\\\.)*+\'|[^)]*+)\s*\)|\\\\[^\s{}]*+|\[[^\]{};]*\]|@(?:media|container|supports)\b[^{;]*';

    /** That query, with a hash of this file: a release of Leporello may turn the same bundle into other bytes. */
    public static function query(): string
    {
        return self::QUERY . '=' . substr((string) hash_file('sha256', __FILE__), 0, 8);
    }

    /** Whether $query asks for the bundle in these units, now or as an earlier release did. */
    public static function isAskedBy(string $query): bool
    {
        return explode('=', $query)[0] === self::QUERY;
    }

    /** A stylesheet, or the declarations of a `style` attribute. */
    public static function css(string $css): string
    {
        $css = self::replace(
            '~(?:' . self::SKIPPED . ')(*SKIP)(*FAIL)|(?<![\w.#\\\\-])([+-]?(?:\d+(?:\.\d+)?|\.\d+))[sld]?v(h|b|max|min)(?![\w-])~is',
            static fn (array $length): string => match (strtolower($length[2])) {
                'max', 'min' => 'calc(' . strtolower($length[2]) . '(1vw, ' . self::UNIT . ") * $length[1])",
                default => 'calc(' . self::UNIT . " * $length[1])",
            },
            $css,
        );

        // `html { height: 100% }` starts a chain of percentages that ends in a Section as tall as the screen.
        return self::replace(
            // Up to its end or the last declaration before a nested rule. After `@media … {` comes a rule, so that is none.
            '~(?<![^{};])([^{};]++)\{(?:[^{}]*+(?=\}|\z)|[^{}]*;)~',
            static fn (array $rule): string => preg_match('~(?:^|,|\*/)\s*(?:html|:root)(?![\w-])[^\s,>+\~]*\s*(?:,|\z)~i', $rule[1]) !== 1 ? $rule[0] : self::replace(
                '~(?<![\w-])((?:min-|max-)?(?:height|block-size)\s*:\s*)(\d+(?:\.\d+)?|\.\d+)%~i',
                static fn (array $height): string => "$height[1]calc(" . self::UNIT . " * $height[2])",
                $rule[0],
            ),
            $css,
        );
    }

    /** A page's HTML: its `<style>` elements, its `style` attributes and its link to the bundle. */
    public static function html(string $html): string
    {
        $html = self::replace('~(<style\b[^>]*>)(.*?)(?=</style)~is', static fn (array $style): string => $style[1] . self::css($style[2]), $html);
        $html = self::replace('~(<[a-z][^<>]*?\sstyle\s*=\s*)("[^"]*"|\'[^\']*\')~i', static fn (array $style): string => $style[1] . $style[2][0] . self::css(substr($style[2], 1, -1)) . $style[2][0], $html);

        return self::replace('~(<link\b[^>]*\shref="/assets/[\w-]+\.[0-9a-f]{16}\.css)"~', static fn (array $link): string => "$link[1]?" . self::query() . '"', $html);
    }

    /**
     * $text with each match replaced, or as it was when PHP gives up on it, since a page with its own units beats none.
     *
     * @param \Closure(array<string>): string $with
     */
    private static function replace(string $pattern, \Closure $with, string $text): string
    {
        return preg_replace_callback($pattern, $with, $text) ?? $text;
    }
}
