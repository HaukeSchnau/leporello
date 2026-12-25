<?php

declare(strict_types=1);

namespace Leporello\Design;

/**
 * One CSS file read just far enough for the design checks: its style rules, declarations and
 * at-rules, each with its line, and the context it sits in. It doesn't validate CSS; the browser does.
 *
 * @phpstan-type Rule array{selector: string, line: int, within: list<string>, nesting: list<string>}
 * @phpstan-type Declaration array{property: string, value: string, line: int, block: int}
 * @phpstan-type AtRule array{name: string, prelude: string, line: int}
 * @phpstan-type UrlUse array{url: string, line: int, offset: int, length: int}
 */
final readonly class Stylesheet
{
    /**
     * @param list<Rule> $rules each style rule; `within` lists what encloses it, outermost first:
     *     an at-rule's name such as `@media`, or `rule` for a nested rule; `nesting` lists the
     *     selectors of the rules around it, outermost first
     * @param list<Declaration> $declarations each with the number of the `{…}` it stands in, 0 outside of all
     * @param list<AtRule> $atRules
     * @param list<UrlUse> $urls each `url()` with where its whole `url(…)` sits in the source
     * @param int|null $unbalancedAt the line of a `}` that closes nothing, or of the last line when a `{` stays open
     */
    private function __construct(
        public string $source,
        public array $rules,
        public array $declarations,
        public array $atRules,
        public array $urls,
        public ?int $unbalancedAt,
    ) {}

    public static function read(string $source): self
    {
        $masked = self::withoutComments($source);
        $line = static fn (int $offset): int => substr_count($masked, "\n", 0, $offset) + 1;
        [$rules, $declarations, $atRules] = [[], [], []];
        $within = [];
        $nesting = [];
        $blocks = [0];
        $opened = 0;
        $unbalancedAt = null;
        $start = 0;
        $parens = 0;
        $length = strlen($masked);
        for ($i = 0; $i < $length; $i++) {
            $char = $masked[$i];
            if ($char === '"' || $char === "'") {
                $i = self::stringEnd($masked, $i);
                continue;
            }
            if ($char === '(' || $char === ')') {
                $parens += $char === '(' ? 1 : -1;
                continue;
            }
            if ($parens > 0 || !in_array($char, ['{', ';', '}'], true)) {
                continue;
            }
            $text = substr($masked, $start, $i - $start);
            $trimmed = trim($text);
            $at = $line($start + strlen($text) - strlen(ltrim($text)));
            $start = $i + 1;
            if ($char === '{') {
                $blocks[] = ++$opened;
                if (str_starts_with($trimmed, '@')) {
                    $atRules[] = self::atRule($trimmed, $at);
                    $within[] = $atRules[array_key_last($atRules)]['name'];
                } else {
                    $rules[] = ['selector' => $trimmed, 'line' => $at, 'within' => $within, 'nesting' => $nesting];
                    $within[] = 'rule';
                    $nesting[] = $trimmed;
                }
                continue;
            }
            if (str_starts_with($trimmed, '@')) {
                $atRules[] = self::atRule($trimmed, $at);
            } elseif (str_contains($trimmed, ':')) {
                [$property, $value] = explode(':', $trimmed, 2);
                $declarations[] = ['property' => strtolower(trim($property)), 'value' => trim($value), 'line' => $at, 'block' => $blocks[count($blocks) - 1] ?? 0];
            }
            if ($char === '}') {
                array_pop($blocks);
                if ($within === []) {
                    $unbalancedAt ??= $line($i);
                }
                if (array_pop($within) === 'rule') {
                    array_pop($nesting);
                }
            }
        }
        if ($within !== []) {
            $unbalancedAt ??= $line($length);
        }

        $urls = [];
        preg_match_all('~\burl\(\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\')]*))\s*\)~i', $masked, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($found as $match) {
            $urls[] = [
                'url' => ($match[1][0] ?? '') . ($match[2][0] ?? '') . ($match[3][0] ?? ''),
                'line' => $line($match[0][1]),
                'offset' => $match[0][1],
                'length' => strlen($match[0][0]),
            ];
        }

        return new self($source, $rules, $declarations, $atRules, $urls, $unbalancedAt);
    }

    /** $source with each `url(…)` this stylesheet found replaced by the URL $replace gives for it, or kept. */
    public function withUrls(\Closure $replace): string
    {
        $css = $this->source;
        foreach (array_reverse($this->urls) as $use) {
            $url = $replace($use['url']);
            if (is_string($url)) {
                $css = substr_replace($css, 'url("' . $url . '")', $use['offset'], $use['length']);
            }
        }

        return $css;
    }

    /** @return AtRule */
    private static function atRule(string $text, int $line): array
    {
        preg_match('~\A@([\w-]+)\s*(.*)\z~s', $text, $match);

        return ['name' => '@' . strtolower($match[1] ?? ''), 'prelude' => $match[2] ?? '', 'line' => $line];
    }

    /** Where the string that opens at $start closes, or the end of the source. */
    private static function stringEnd(string $css, int $start): int
    {
        $quote = $css[$start];
        $length = strlen($css);
        for ($i = $start + 1; $i < $length; $i++) {
            if ($css[$i] === '\\') {
                $i++;
            } elseif ($css[$i] === $quote || $css[$i] === "\n") {
                return $i;
            }
        }

        return $length;
    }

    /** $css with each comment blanked out, its newlines kept, so every offset and line stays where it was. */
    private static function withoutComments(string $css): string
    {
        return (string) preg_replace_callback(
            '~"(?:\\\\.|[^"\\\\\n])*"|\'(?:\\\\.|[^\'\\\\\n])*\'|/\*.*?(?:\*/|\z)~s',
            static fn (array $match): string => str_starts_with($match[0], '/*') ? (string) preg_replace('~[^\n]~', ' ', $match[0]) : $match[0],
            $css,
        );
    }
}
