<?php

declare(strict_types=1);

namespace Leporello\Design;

/**
 * WCAG 2.2 contrast between a Tone's colour roles or two named colours, and the nearest colours that would pass. A fix
 * keeps a colour's hue and chroma in OKLab and moves only its lightness, so the crust stays crust.
 */
final class Contrast
{
    /**
     * What each Tone must pass: [foreground role, background role, minimum ratio, what it is, the
     * role a fix moves]. An accent is a button's face, so it needs 3:1 as a user interface
     * component (1.4.11), and the text on it 4.5:1.
     */
    private const array PAIRS = [
        ['fg', 'bg', 4.5, 'text', 'fg'],
        ['muted', 'bg', 4.5, 'secondary text', 'muted'],
        ['accent', 'bg', 3.0, 'the accent against the background', 'accent'],
        ['onAccent', 'accent', 4.5, 'text on the accent', 'accent'],
    ];

    /** A fix aims this far above the minimum, so rounding to #rrggbb never lands below it. */
    private const float MARGIN = 0.02;

    /**
     * Each pair of $tokens that fails, with the colour that fixes it.
     *
     * @param array<string, string> $tokens role => `#rrggbb`
     * @return list<array{role: string, message: string, fix: string}>
     */
    public static function failures(array $tokens): array
    {
        $fixed = self::fix($tokens);
        $failures = [];
        foreach (self::PAIRS as [$fg, $bg, $need, $what, $move]) {
            $ratio = self::ratio($tokens[$fg], $tokens[$bg]);
            if ($ratio >= $need) {
                continue;
            }
            // WCAG compares the exact ratio, so 4.4955 fails 4.5. Shown cut off, never rounded up.
            $failures[] = [
                'role' => $move,
                'message' => sprintf(
                    '%s: %s %s on %s %s is %s:1, below the %s:1 WCAG AA needs',
                    $what,
                    $fg,
                    $tokens[$fg],
                    $bg,
                    $tokens[$bg],
                    number_format(floor($ratio * 100) / 100, 2),
                    number_format($need, 1),
                ),
                'fix' => "set $move to $fixed[$move], the nearest colour of the same hue that passes",
            ];
        }

        return $failures;
    }

    /** The one of black and white with the better contrast on $hex. */
    public static function readableOn(string $hex): string
    {
        return self::ratio('#000000', $hex) >= self::ratio('#ffffff', $hex) ? '#000000' : '#ffffff';
    }

    /**
     * Why text in the colour $text fails WCAG AA on a background, and what fixes it, or null when it passes. A gradient
     * passes when each of its stops and what lies between them does and the text is lighter than all of them or darker than all of them:
     * otherwise a place between two stops is as bright as the text.
     *
     * @param non-empty-list<string> $stops the background's colours, one unless it is a gradient
     * @return array{message: string, fix: string}|null
     */
    public static function textFailure(string $text, array $stops): ?array
    {
        $lightness = self::luminance($text);
        $lighter = array_filter($stops, static fn (string $stop): bool => self::luminance($stop) > $lightness);
        if ($lighter !== [] && count($lighter) < count($stops)) {
            return ['message' => "is as bright as $text somewhere between its stops, so text there cannot be read", 'fix' => 'use a text colour that is lighter than every stop, or darker than every stop'];
        }
        $worst = $stops[0];
        foreach ([...$stops, ...self::between($stops)] as $place) {
            $worst = self::ratio($text, $place) < self::ratio($text, $worst) ? $place : $worst;
        }
        $ratio = self::ratio($text, $worst);

        return $ratio >= 4.5 ? null : [
            'message' => sprintf('is %s%s, and %s on it is %s:1, below the 4.5:1 WCAG AA needs', $worst, in_array($worst, $stops, true) ? '' : ' between two stops', $text, number_format(floor($ratio * 100) / 100, 2)),
            'fix' => 'use a text colour such as ' . self::readableOn($worst) . ', or a background further from the text',
        ];
    }

    /**
     * The colours a gradient passes from each stop to the next, sixteen steps apart. A browser mixes red, green and
     * blue as numbers, so between red and green it gets darker than either.
     *
     * @param non-empty-list<string> $stops
     * @return list<string>
     */
    private static function between(array $stops): array
    {
        $between = [];
        foreach (array_slice($stops, 1) as $k => $to) {
            [$a, $b] = [self::rgb($stops[$k]), self::rgb($to)];
            for ($step = 1; $step < 16; $step++) {
                $between[] = '#' . implode('', array_map(static fn (float|int $from, float|int $until): string => sprintf('%02x', (int) round(255 * ($from + ($until - $from) * $step / 16))), $a, $b));
            }
        }

        return $between;
    }

    /**
     * Moves each role that fails by the smallest lightness step, round by round, until every pair passes.
     *
     * @param array<string, string> $tokens
     * @return array<string, string>
     */
    private static function fix(array $tokens): array
    {
        for ($round = 0; $round < 6; $round++) {
            $failed = false;
            foreach (self::PAIRS as [$fg, $bg, $need, , $move]) {
                if (self::ratio($tokens[$fg], $tokens[$bg]) < $need) {
                    $failed = true;
                    $tokens[$move] = self::nearest($tokens[$move], $tokens[$move === $fg ? $bg : $fg], $need + self::MARGIN);
                }
            }
            if (!$failed) {
                break;
            }
        }

        return $tokens;
    }

    /** The colour nearest $hex, at the same OKLab hue and chroma, that reaches $need against $other. */
    private static function nearest(string $hex, string $other, float $need): string
    {
        [$l, $a, $b] = self::oklab($hex);
        $towards = self::luminance($hex) < self::luminance($other) ? 0.0 : 1.0;
        [$low, $high] = [0.0, 1.0];
        for ($i = 0; $i < 40; $i++) {
            $step = ($low + $high) / 2;
            if (self::ratio(self::hex($l + $step * ($towards - $l), $a, $b), $other) >= $need) {
                $high = $step;
            } else {
                $low = $step;
            }
        }

        return self::hex($l + $high * ($towards - $l), $a, $b);
    }

    private static function ratio(string $one, string $other): float
    {
        [$high, $low] = [max(self::luminance($one), self::luminance($other)), min(self::luminance($one), self::luminance($other))];

        return ($high + 0.05) / ($low + 0.05);
    }

    private static function luminance(string $hex): float
    {
        [$r, $g, $b] = array_map(self::linear(...), self::rgb($hex));

        return 0.2126 * $r + 0.7152 * $g + 0.0722 * $b;
    }

    /**
     * OKLab of a colour, for measuring how far apart two colours look.
     *
     * @return array{float, float, float}
     */
    public static function oklab(string $hex): array
    {
        [$r, $g, $b] = array_map(self::linear(...), self::rgb($hex));
        $l = (0.4122214708 * $r + 0.5363325363 * $g + 0.0514459929 * $b) ** (1 / 3);
        $m = (0.2119034982 * $r + 0.6806995451 * $g + 0.1073969566 * $b) ** (1 / 3);
        $s = (0.0883024619 * $r + 0.2817188376 * $g + 0.6299787005 * $b) ** (1 / 3);

        return [
            0.2104542553 * $l + 0.7936177850 * $m - 0.0040720468 * $s,
            1.9779984951 * $l - 2.4285922050 * $m + 0.4505937099 * $s,
            0.0259040371 * $l + 0.7827717662 * $m - 0.8086757660 * $s,
        ];
    }

    private static function hex(float $lightness, float $a, float $b): string
    {
        $l = ($lightness + 0.3963377774 * $a + 0.2158037573 * $b) ** 3;
        $m = ($lightness - 0.1055613458 * $a - 0.0638541728 * $b) ** 3;
        $s = ($lightness - 0.0894841775 * $a - 1.2914855480 * $b) ** 3;
        $rgb = [
            4.0767416621 * $l - 3.3077115913 * $m + 0.2309699292 * $s,
            -1.2684380046 * $l + 2.6097574011 * $m - 0.3413193965 * $s,
            -0.0041960863 * $l - 0.7034186147 * $m + 1.7076147010 * $s,
        ];

        return '#' . implode('', array_map(
            static fn (float $c): string => sprintf('%02x', (int) round(255 * self::gamma(max(0.0, min(1.0, $c))))),
            $rgb,
        ));
    }

    /**
     * A colour `#rgb` or `#rrggbb` as sRGB channels from 0 to 1.
     *
     * @return array{float, float, float}
     */
    private static function rgb(string $hex): array
    {
        $hex = ltrim($hex, '#');
        if (strlen($hex) === 3) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }

        return [hexdec(substr($hex, 0, 2)) / 255, hexdec(substr($hex, 2, 2)) / 255, hexdec(substr($hex, 4, 2)) / 255];
    }

    private static function linear(float $c): float
    {
        return $c <= 0.04045 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
    }

    private static function gamma(float $c): float
    {
        return $c <= 0.0031308 ? 12.92 * $c : 1.055 * $c ** (1 / 2.4) - 0.055;
    }
}
