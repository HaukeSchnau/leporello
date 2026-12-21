<?php

declare(strict_types=1);

namespace Leporello\Search;

use Leporello\Search\Snowball\SnowballEnglishStemmer;
use Leporello\Search\Snowball\SnowballGermanStemmer;
use Leporello\Search\Snowball\SnowballStemmer;

/**
 * Text as the index's terms: lower case, split into words of letters and digits, each stemmed by the
 * Snowball stemmer of its language. A hyphenated word counts as its parts and as the parts joined,
 * so "RFID-Chip" finds "Chip" and "RFIDChip". The browser client (js/search/) must turn a query into
 * the same terms, or it misses what the index holds.
 */
final class Tokens
{
    private const string WORD = '/[\p{L}\p{N}]+(?:-[\p{L}\p{N}]+)*/u';

    /** @var array<string, string> stems by language and word, since a Site repeats its words */
    private static array $stems = [];

    /** @var array<string, ?SnowballStemmer> */
    private static array $stemmers = [];

    /** @return list<string> the terms of $text, in order and with repeats */
    public static function of(string $text, string $lang): array
    {
        $terms = [];
        foreach (self::words($text) as $word) {
            foreach (str_contains($word, '-') ? [...explode('-', $word), str_replace('-', '', $word)] : [$word] as $part) {
                $terms[] = self::stem($part, $lang);
            }
        }

        return $terms;
    }

    /**
     * Each word of a query, joined at its hyphens, as typed and as its term.
     *
     * @return list<array{string, string}>
     */
    public static function query(string $text, string $lang): array
    {
        return array_map(static function (string $word) use ($lang): array {
            $joined = str_replace('-', '', $word);

            return [$joined, self::stem($joined, $lang)];
        }, self::words($text));
    }

    /**
     * Where the first word with one of $terms is in $text, counted in characters.
     *
     * @param list<string> $terms
     * @return array{int, int}|null its offset and length
     */
    public static function find(string $text, string $lang, array $terms): ?array
    {
        $terms = array_flip($terms);
        preg_match_all(self::WORD, $text, $matches, PREG_OFFSET_CAPTURE);
        foreach ($matches[0] as [$word, $offset]) {
            foreach (self::of($word, $lang) as $term) {
                if (isset($terms[$term])) {
                    return [mb_strlen(substr($text, 0, $offset), 'UTF-8'), mb_strlen($word, 'UTF-8')];
                }
            }
        }

        return null;
    }

    /**
     * A half-typed German word as its stem would spell it: ß as ss, ae, oe and ue as their vowel, and
     * no accents. The German stemmer folds a whole word this way.
     */
    public static function fold(string $word): string
    {
        return self::withoutAccents((string) preg_replace(['/ß/u', '/(?<!q)ae/u', '/(?<!q)oe/u', '/(?<!q)ue/u'], ['ss', 'a', 'o', 'u'], $word));
    }

    /** @return list<string> */
    private static function words(string $text): array
    {
        preg_match_all(self::WORD, mb_strtolower($text, 'UTF-8'), $matches);

        return $matches[0];
    }

    private static function stem(string $word, string $lang): string
    {
        $key = "$lang:$word";
        if (!isset(self::$stems[$key])) {
            $stemmer = self::$stemmers[$lang] ??= match ($lang) {
                'de' => new SnowballGermanStemmer(),
                'en' => new SnowballEnglishStemmer(),
                default => null,
            };
            $stem = $stemmer?->stemWord($word) ?? $word;
            self::$stems[$key] = ctype_alnum($stem) ? $stem : self::withoutAccents($stem);
        }

        return self::$stems[$key];
    }

    /**
     * Without intl, an accent the German stemmer does not fold, as in "Café", stays in the term while
     * the client strips it, so on such a host the word is not found.
     */
    private static function withoutAccents(string $word): string
    {
        if (!class_exists(\Normalizer::class)) {
            return $word;
        }

        return (string) preg_replace('/\p{Mn}+/u', '', (string) \Normalizer::normalize($word, \Normalizer::FORM_D));
    }
}
