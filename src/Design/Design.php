<?php

declare(strict_types=1);

namespace Leporello\Design;

use Leporello\Http\SiteAssets;
use Leporello\Schema\Site;

/**
 * The Site's CSS as `leporello build` writes it: the tokens stylesheet from the Tones, and one
 * bundle of `site/theme.css`, the tokens and each Section type's `site/sections/<type>.css` in Kit
 * order, under a name made from its bytes. Every file a `url()` names is copied beside it, also
 * under a hashed name. The build refuses a design that breaks the Site's rules, and names the file,
 * the line and a fix for each problem.
 *
 * @phpstan-type DesignProblem array{file: string, line: int, message: string, fix: string}
 * @phpstan-import-type Rule from Stylesheet
 */
final readonly class Design
{
    /** Each colour role and the custom property a Tone sets it in. */
    public const array ROLES = ['bg' => '--bg', 'fg' => '--fg', 'muted' => '--muted', 'accent' => '--accent', 'onAccent' => '--on-accent', 'line' => '--line'];

    private const string THEME = 'site/theme.css';

    private const string SELF_HOST = 'self-host the font: put its woff2 files into assets/fonts/ and declare each with @font-face in site/theme.css';

    private const array NAMED_COLOURS = [
        'aliceblue', 'antiquewhite', 'aqua', 'aquamarine', 'azure', 'beige', 'bisque', 'black', 'blanchedalmond', 'blue',
        'blueviolet', 'brown', 'burlywood', 'cadetblue', 'chartreuse', 'chocolate', 'coral', 'cornflowerblue', 'cornsilk',
        'crimson', 'cyan', 'darkblue', 'darkcyan', 'darkgoldenrod', 'darkgray', 'darkgreen', 'darkgrey', 'darkkhaki',
        'darkmagenta', 'darkolivegreen', 'darkorange', 'darkorchid', 'darkred', 'darksalmon', 'darkseagreen', 'darkslateblue',
        'darkslategray', 'darkslategrey', 'darkturquoise', 'darkviolet', 'deeppink', 'deepskyblue', 'dimgray', 'dimgrey',
        'dodgerblue', 'firebrick', 'floralwhite', 'forestgreen', 'fuchsia', 'gainsboro', 'ghostwhite', 'gold', 'goldenrod',
        'gray', 'green', 'greenyellow', 'grey', 'honeydew', 'hotpink', 'indianred', 'indigo', 'ivory', 'khaki', 'lavender',
        'lavenderblush', 'lawngreen', 'lemonchiffon', 'lightblue', 'lightcoral', 'lightcyan', 'lightgoldenrodyellow',
        'lightgray', 'lightgreen', 'lightgrey', 'lightpink', 'lightsalmon', 'lightseagreen', 'lightskyblue', 'lightslategray',
        'lightslategrey', 'lightsteelblue', 'lightyellow', 'lime', 'limegreen', 'linen', 'magenta', 'maroon',
        'mediumaquamarine', 'mediumblue', 'mediumorchid', 'mediumpurple', 'mediumseagreen', 'mediumslateblue',
        'mediumspringgreen', 'mediumturquoise', 'mediumvioletred', 'midnightblue', 'mintcream', 'mistyrose', 'moccasin',
        'navajowhite', 'navy', 'oldlace', 'olive', 'olivedrab', 'orange', 'orangered', 'orchid', 'palegoldenrod', 'palegreen',
        'paleturquoise', 'palevioletred', 'papayawhip', 'peachpuff', 'peru', 'pink', 'plum', 'powderblue', 'purple',
        'rebeccapurple', 'red', 'rosybrown', 'royalblue', 'saddlebrown', 'salmon', 'sandybrown', 'seagreen', 'seashell',
        'sienna', 'silver', 'skyblue', 'slateblue', 'slategray', 'slategrey', 'snow', 'springgreen', 'steelblue', 'tan', 'teal',
        'thistle', 'tomato', 'turquoise', 'violet', 'wheat', 'white', 'whitesmoke', 'yellow', 'yellowgreen',
    ];

    /**
     * @param list<DesignProblem> $problems
     * @param array<string, string> $files each file to write, by its path under `build/`, when there are no problems
     * @param string $bundle the bundle's path under `build/`
     */
    private function __construct(
        public array $problems,
        public array $files,
        public string $bundle,
    ) {}

    /**
     * @param string $code the folder that holds `site/` and `assets/`
     * @param array<mixed> $dump the Schema dump, decoded to arrays
     */
    public static function of(string $code, Site $schema, array $dump): self
    {
        $problems = [];
        $tones = [];
        foreach (is_array($dump['tones'] ?? null) ? $dump['tones'] : [] as $name => $tone) {
            $tokens = [];
            foreach (is_array($tone) && is_array($tone['tokens'] ?? null) ? $tone['tokens'] : [] as $role => $colour) {
                $tokens[(string) $role] = is_string($colour) ? $colour : '';
            }
            $tones[(string) $name] = $tokens;
            $at = $schema->tone((string) $name)->declaredAt() ?? ['file' => "$code/site/schema.php", 'line' => 1];
            foreach (Contrast::failures($tokens) as $failure) {
                $problems[] = [
                    'file' => self::relative($code, $at['file']),
                    'line' => $at['line'],
                    'message' => "the Tone $name fails WCAG AA for {$failure['message']}",
                    'fix' => $failure['fix'],
                ];
            }
        }
        $tokens = self::tokens($tones);

        $parts = [self::THEME => '', 'tokens' => $tokens];
        $assets = [];
        $sources = [self::THEME => null];
        foreach (is_array($dump['sectionTypes'] ?? null) ? $dump['sectionTypes'] : [] as $type => $entry) {
            $variants = is_array($entry) && is_array($entry['variants'] ?? null) ? array_map(strval(...), array_keys($entry['variants'])) : [];
            $sources["site/sections/$type.css"] = [(string) $type, $variants];
        }
        foreach ($sources as $file => $section) {
            $source = @file_get_contents("$code/$file");
            if ($source === false) {
                if ($section !== null) {
                    $problems[] = [
                        'file' => $file,
                        'line' => 1,
                        'message' => "is missing; every Section type has a stylesheet beside its template",
                        'fix' => "create it with a rule for each Variant: " . implode(', ', array_map(static fn (string $v): string => self::variantSelector($section[0], $v), $section[1])),
                    ];
                }
                continue;
            }
            $css = Stylesheet::read($source);
            $problems = [...$problems, ...self::fileProblems($file, $css, $section, $tones)];
            [$urlProblems, $rewritten, $fileAssets] = self::assets($code, $file, $css);
            $problems = [...$problems, ...$urlProblems];
            $assets += $fileAssets;
            $parts[$file] = "/* $file */\n" . rtrim($rewritten) . "\n";
        }

        $bytes = implode("\n", array_filter($parts));
        $bundle = 'assets/site.' . self::hash($bytes) . '.css';
        $files = ['tokens.css' => $tokens, $bundle => $bytes, 'stylesheet.html' => '<link rel="stylesheet" href="/' . $bundle . "\">\n"];
        foreach ($assets as $name => $assetBytes) {
            $files["assets/$name"] = $assetBytes;
        }

        return new self($problems, $files, $bundle);
    }

    /**
     * The custom properties each Tone sets, and the background and text colour every Section in a
     * Tone gets from them.
     *
     * @param array<string, array<string, string>> $tones
     */
    private static function tokens(array $tones): string
    {
        $css = "/* Generated by leporello build from the Tones in site/schema.php. */\n[data-tone] {\n\tbackground: var(--bg);\n\tcolor: var(--fg);\n}\n";
        foreach ($tones as $name => $tokens) {
            $css .= "\n[data-tone=\"$name\"] {\n";
            foreach (self::ROLES as $role => $property) {
                $css .= "\t$property: " . ($tokens[$role] ?? '') . ";\n";
            }
            $css .= "}\n";
        }

        return $css;
    }

    /**
     * What breaks the rules in one stylesheet: colour literals and `@import` everywhere, and in a
     * Section type's stylesheet a selector outside the Section and a Variant without styles or
     * without a declaration.
     *
     * @param array{string, list<string>}|null $section the Section type and its Variants, or null for the theme
     * @param array<string, array<string, string>> $tones
     * @return list<DesignProblem>
     */
    private static function fileProblems(string $file, Stylesheet $css, ?array $section, array $tones): array
    {
        $problems = [];
        $problem = static function (int $line, string $message, string $fix) use ($file, &$problems): void {
            $problems[] = ['file' => $file, 'line' => $line, 'message' => $message, 'fix' => $fix];
        };
        if ($css->unbalancedAt !== null) {
            $problem($css->unbalancedAt, 'has a { without its } or a } without its {', 'close each block it opens');
        }
        foreach ($css->atRules as $atRule) {
            if ($atRule['name'] === '@import') {
                $problem($atRule['line'], "@import {$atRule['prelude']} loads a stylesheet the bundle does not hold", self::isGoogleFonts($atRule['prelude'])
                    ? self::SELF_HOST
                    : 'put its rules into ' . self::THEME . ' or a Section type\'s stylesheet');
            }
        }
        foreach ($css->declarations as $declaration) {
            foreach (self::colourLiterals($declaration['property'], $declaration['value']) as $literal) {
                $problem($declaration['line'], "{$declaration['property']} uses the colour $literal; colours come from the Tones", self::colourFix($literal, $tones));
            }
        }
        if ($section === null) {
            return $problems;
        }

        [$type, $variants] = $section;
        $styled = [];
        foreach ($css->rules as $rule) {
            if (preg_match_all('~\[data-variant\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([\w-]+))\s*\]~', $rule['selector'], $found, PREG_SET_ORDER) > 0) {
                foreach ($found as $match) {
                    $variant = ($match[1] ?? '') . ($match[2] ?? '') . ($match[3] ?? '');
                    $styled[$variant] = true;
                    if (!in_array($variant, $variants, true)) {
                        $problem($rule['line'], "styles the Variant $variant, which the Section type $type does not declare", "declare it with variants() on the Section type in site/schema.php, or remove the rule; its Variants are " . implode(', ', $variants));
                    }
                }
            }
            foreach (self::outsideSection($type, $rule) as $selector) {
                $problem($rule['line'], "the selector $selector reaches outside the Section $type", preg_match('~\A(?:&|[>+\~]|\.' . preg_quote($type, '~') . '(?![\w-]))~', $selector) === 1
                    ? 'select only what is inside the Section; what stands next to it is styled in its own stylesheet or in ' . self::THEME
                    : "start it with the Section's class, as in .$type " . ltrim($selector, '&'));
            }
        }
        $lastLine = substr_count(rtrim($css->source), "\n") + 1;
        foreach ($variants as $variant) {
            if (!isset($styled[$variant])) {
                $problem($lastLine, "has no styles for the Variant $variant of the Section type $type", 'add a rule for ' . self::variantSelector($type, $variant));
            }
        }

        return $problems;
    }

    /**
     * The selectors of $rule that can match outside the Section: at the top level, each must start
     * with the Section type's class; nested, each may only refine the rule it sits in. Either way,
     * none may step from the Section itself to a sibling, unless that is a Section of the same type.
     *
     * @param Rule $rule
     * @return list<string>
     */
    private static function outsideSection(string $type, array $rule): array
    {
        if (preg_grep('~keyframes\z~', $rule['within']) !== []) {
            return [];
        }
        // Whether a rule around this one matches the Section itself, so that a nested `& + p` leaves it.
        $aroundIsSection = null;
        foreach ($rule['nesting'] as $around) {
            $aroundIsSection = in_array('section', self::reaches($type, $around, $aroundIsSection), true);
        }

        return array_keys(array_filter(
            self::reaches($type, $rule['selector'], $aroundIsSection),
            static fn (string $reach): bool => $reach === 'outside',
        ));
    }

    /**
     * What each selector of a comma-separated list matches: the `section` itself, something `inside`
     * it, or something `outside`.
     *
     * @param bool|null $aroundIsSection whether the rule around the list matches the Section itself, or null at the top level
     * @return array<string, 'section'|'inside'|'outside'>
     */
    private static function reaches(string $type, string $selectors, ?bool $aroundIsSection): array
    {
        $reaches = [];
        foreach (self::selectorList($selectors) as $selector) {
            // What brackets hold only narrows what a selector matches.
            $bare = self::withoutArguments($selector);
            $own = '{\A\.' . preg_quote($type) . '(?=\z|[\s>+~\[:.#])}';
            if ($aroundIsSection === null ? preg_match($own, $bare) !== 1 : str_contains($selector, '&') && !str_starts_with($selector, '&')) {
                $reaches[$selector] = 'outside';
                continue;
            }
            $reach = $aroundIsSection === false ? 'inside' : 'section';
            // Without an &, a nested selector starts below the rule around it, or with a combinator of its own.
            $relative = $aroundIsSection !== null && !str_starts_with($bare, '&') && preg_match('~\A[>+\~]~', $bare) !== 1;
            preg_match_all('~\s*([>+\~]|\s)\s*([^\s>+\~]*)~', ($relative ? ' ' : '') . $bare, $steps, PREG_SET_ORDER);
            foreach ($steps as [, $combinator, $compound]) {
                if ($reach === 'section') {
                    $toSibling = $combinator === '+' || $combinator === '~';
                    $reach = match (true) {
                        !$toSibling => 'inside',
                        preg_match($own, $compound) === 1 => 'section',
                        default => 'outside',
                    };
                }
            }
            $reaches[$selector] = $reach;
        }

        return $reaches;
    }

    /** $selector with each string and escape blanked, and nothing left in its brackets and parentheses. */
    private static function withoutArguments(string $selector): string
    {
        return (string) preg_replace(
            ['~\\\\.|"(?:\\\\.|[^"\\\\])*"|\'(?:\\\\.|[^\'\\\\])*\'~s', '~\[[^\]]*\]~', '~\((?:[^()]|(?R))*\)~'],
            ['_', '[]', '()'],
            $selector,
        );
    }

    /** @return list<string> the selectors of a comma-separated list, split only outside brackets and parentheses */
    private static function selectorList(string $selectors): array
    {
        $list = [];
        $depth = 0;
        $current = '';
        foreach (str_split($selectors) as $char) {
            $depth += match ($char) {
                '(', '[' => 1,
                ')', ']' => -1,
                default => 0,
            };
            if ($char === ',' && $depth === 0) {
                $list[] = trim($current);
                $current = '';
            } else {
                $current .= $char;
            }
        }

        return [...$list, trim($current)];
    }

    /** @return list<string> each colour written as a literal in a declaration's value */
    private static function colourLiterals(string $property, string $value): array
    {
        $value = (string) preg_replace('~"(?:\\\\.|[^"\\\\])*"|\'(?:\\\\.|[^\'\\\\])*\'|\burl\([^)]*\)~i', '""', $value);
        preg_match_all('~(?<![\w-])(?:#(?:[0-9a-f]{8}|[0-9a-f]{6}|[0-9a-f]{3,4})(?![\w-])|(?:rgba?|hsla?|hwb|lab|lch|oklab|oklch|color)\([^)]*\)?)~i', $value, $found);
        $literals = $found[0];
        if (!in_array($property, ['font', 'font-family'], true)) {
            preg_match_all('~(?<![\w-])[a-z]+(?![\w(-])~i', $value, $words);
            $literals = [...$literals, ...array_filter($words[0], static fn (string $word): bool => in_array(strtolower($word), self::NAMED_COLOURS, true))];
        }

        return $literals;
    }

    /**
     * Which role to use instead of a colour literal: for a hex colour, the role whose colour in some
     * Tone looks closest to it.
     *
     * @param array<string, array<string, string>> $tones
     */
    private static function colourFix(string $literal, array $tones): string
    {
        $all = 'use one of the Tone roles instead: var(' . implode('), var(', self::ROLES) . ')';
        if (!str_starts_with($literal, '#')) {
            return $all;
        }
        // Without its alpha: #rgba and #rrggbbaa.
        $lab = Contrast::oklab(substr($literal, 0, strlen($literal) <= 5 ? 4 : 7));
        $nearest = null;
        foreach ($tones as $tokens) {
            foreach ($tokens as $role => $colour) {
                $distance = array_sum(array_map(static fn (float $a, float $b): float => ($a - $b) ** 2, $lab, Contrast::oklab($colour)));
                if (isset(self::ROLES[$role]) && ($nearest === null || $distance < $nearest[1])) {
                    $nearest = [self::ROLES[$role], $distance];
                }
            }
        }

        return $nearest === null ? $all : "use var($nearest[0]), the Tone role closest to $literal, so each Tone sets its own colour";
    }

    /**
     * The files each `url()` in $css names, copied under hashed names, and $css pointing at them.
     * A stylesheet loads nothing from another host, so the Site makes no request to a font service.
     *
     * @return array{list<DesignProblem>, string, array<string, string>} problems, the rewritten CSS and each asset by name
     */
    private static function assets(string $code, string $file, Stylesheet $css): array
    {
        $problems = [];
        $assets = [];
        $root = realpath($code);
        $names = [];
        $imports = array_filter($css->atRules, static fn (array $atRule): bool => $atRule['name'] === '@import');
        foreach ($css->urls as $use) {
            $url = $use['url'];
            $imported = array_filter($imports, static fn (array $import): bool => str_contains($import['prelude'], $url));
            // fileProblems() reports an @import, whatever it loads.
            if ($url === '' || $imported !== [] || str_starts_with($url, '#') || preg_match('~\Adata:~i', $url) === 1) {
                continue;
            }
            $fix = null;
            $message = "url($url) ";
            if (preg_match('~\A(?:[a-z][a-z0-9+.-]*:|//)~i', $url) === 1) {
                $message .= 'loads from another host';
                $fix = self::isGoogleFonts($url) ? self::SELF_HOST : "copy the file into assets/ and name it relative to $file";
            } elseif (str_starts_with($url, '/')) {
                $message .= 'is not relative to the stylesheet';
                $fix = "name the file relative to $file, as in ../assets/…";
            } else {
                $path = realpath(dirname("$code/$file") . '/' . (string) preg_replace('~[?#].*\z~s', '', $url));
                $extension = $path === false ? '' : strtolower(pathinfo($path, PATHINFO_EXTENSION));
                $bytes = $path === false || $root === false || !str_starts_with($path, "$root/") || !is_file($path) ? false : file_get_contents($path);
                if ($bytes === false) {
                    $message .= 'names no file in the Site';
                    $fix = "put the file into assets/ and name it relative to $file";
                } elseif ($extension === 'css' || !isset(SiteAssets::TYPES[$extension])) {
                    $message .= "is a .$extension file, which the Site does not serve";
                    $fix = 'use one of ' . implode(', ', array_diff(array_keys(SiteAssets::TYPES), ['css']));
                } else {
                    $stem = (string) preg_replace('~[^A-Za-z0-9_-]+~', '-', pathinfo($path, PATHINFO_FILENAME));
                    $name = "$stem." . self::hash($bytes) . ".$extension";
                    $assets[$name] = $bytes;
                    $names[$url] = $name;
                }
            }
            if ($fix !== null) {
                $problems[] = ['file' => $file, 'line' => $use['line'], 'message' => $message, 'fix' => $fix];
            }
        }

        return [$problems, $css->withUrls(static fn (string $url): ?string => $names[$url] ?? null), $assets];
    }

    private static function isGoogleFonts(string $text): bool
    {
        return preg_match('~fonts\.(?:googleapis|gstatic)\.com~i', $text) === 1;
    }

    private static function variantSelector(string $type, string $variant): string
    {
        return ".$type" . '[data-variant="' . $variant . '"]';
    }

    /** The first 16 hex digits of the SHA-256 of $bytes: a name that changes exactly when the bytes do. */
    private static function hash(string $bytes): string
    {
        return substr(hash('sha256', $bytes), 0, 16);
    }

    private static function relative(string $code, string $file): string
    {
        $root = realpath($code);
        $real = realpath($file);

        return $root !== false && $real !== false && str_starts_with($real, "$root/") ? substr($real, strlen($root) + 1) : $file;
    }
}
