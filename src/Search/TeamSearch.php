<?php

declare(strict_types=1);

namespace Leporello\Search;

use Leporello\Content\Page;
use Leporello\Schema\Site;

/**
 * The panel's search in the text of Pages. It reads the Content itself and not the Site's search index, which lies
 * in a public folder and so must never hold a draft, an unlisted Page or a Field that visitors don't find.
 *
 * Each word matches wherever a text holds it as typed, as the panel's search by name does, and also at the start of a
 * word by its stem, so "Lehrerinnen" finds "Lehrerin" and "Haus" finds "Häuser". A Page must hold every word. It is one
 * hit, at the Field that holds the most of them.
 *
 * @phpstan-type Hit array{page: string, field: string, lang?: string, text: list<string>}
 * @phpstan-type Word array{typed: string, start: string, stem: ?string}
 */
final readonly class TeamSearch
{
    /** The most hits an answer holds. `total` counts them all. */
    private const int MOST = 50;
    private const int EXCERPT = 130;
    /** A shorter stem would start half of all words. */
    private const int MIN_STEM = 3;

    /** How well a text holds a word, the best first. */
    private const int STARTS = 0;
    private const int STEM = 1;
    private const int INSIDE = 2;
    private const int NOT = 3;

    public function __construct(private Site $schema) {}

    /**
     * @param iterable<Page> $pages in the order that hits as good as each other keep
     * @return array{total: int, hits: list<Hit>} the best first. `text` is the words around the match, cut where a
     *     match starts and ends, so every second part is one.
     */
    public function __invoke(string $query, iterable $pages): array
    {
        $typed = preg_split('/\s+/u', self::plain($query), flags: PREG_SPLIT_NO_EMPTY) ?: [];
        $dump = json_decode(json_encode($this->schema->toDump(), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        $text = new PageText(is_array($dump) ? $dump : [], forTeam: true);
        $source = $this->schema->sourceLanguage();
        $languages = [];
        foreach ([$source, ...$this->schema->translationLanguages()] as $lang) {
            $languages[$lang] = array_map(static fn (string $word): array => self::word($word, $lang), $typed);
        }
        $found = [];
        foreach ($typed === [] ? [] : $pages as $page) {
            $inSource = $text->inputs($page, null);
            foreach ($languages as $lang => $words) {
                // What a Page shows untranslated is found in the source language.
                $inputs = $lang === $source ? $inSource : array_diff_assoc($text->inputs($page, $lang), $inSource);
                $hit = self::in($inputs, $words);
                if ($hit !== null) {
                    $found[] = [$hit[0], ['page' => $page->id, 'field' => $hit[1]] + ($lang === $source ? [] : ['lang' => $lang]), $hit[2], $words];
                    break;
                }
            }
        }
        usort($found, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return ['total' => count($found), 'hits' => array_map(
            static fn (array $hit): array => $hit[1] + ['text' => self::excerpt($hit[2], $hit[3])],
            array_slice($found, 0, self::MOST),
        )];
    }

    /**
     * @param array<string, string> $inputs a Page's text by Field path
     * @param list<Word> $words
     * @return array{array{bool, int}, string, string}|null what ranks the hit, the lower the better, and the Field that holds the most
     *     words with its text; null when the Page lacks one
     */
    private static function in(array $inputs, array $words): ?array
    {
        // Most Pages hold none of it, which one look at their whole text tells.
        $whole = self::plain(implode("\n", $inputs));
        $worst = self::STARTS;
        foreach ($words as $word) {
            $worst = max($worst, self::holds($whole, $word));
            if ($worst === self::NOT) {
                return null;
            }
        }
        $best = null;
        foreach ($inputs as $path => $text) {
            $plain = self::plain($text);
            $lacks = $grade = 0;
            foreach ($words as $word) {
                $held = self::holds($plain, $word);
                $lacks += $held === self::NOT ? 1 : 0;
                $grade += $held;
            }
            if ($best === null || [$lacks, $grade] < $best[0]) {
                $best = [[$lacks, $grade], $path, $text];
            }
        }

        return $best === null ? null : [[$best[0][0] > 0, $worst], $best[1], $best[2]];
    }

    /** @param Word $word */
    private static function holds(string $plain, array $word): int
    {
        $isIn = str_contains($plain, $word['typed']);

        return match (true) {
            $isIn && preg_match($word['start'], $plain) === 1 => self::STARTS,
            $word['stem'] !== null && preg_match($word['stem'], $plain) === 1 => self::STEM,
            $isIn => self::INSIDE,
            default => self::NOT,
        };
    }

    /**
     * @param list<Word> $words
     * @return list<string>
     */
    private static function excerpt(string $text, array $words): array
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        $isHit = static fn (string $token): bool => array_filter($words, static fn (array $word): bool => self::holds(self::plain($token), $word) !== self::NOT) !== [];
        $offset = $length = 0;
        foreach (explode(' ', $text) as $token) {
            $length = mb_strlen($token, 'UTF-8');
            if ($isHit($token)) {
                break;
            }
            $offset += $length + 1;
        }
        $parts = [''];
        foreach (preg_split('/( )/', Excerpt::around($text, $offset, $length, self::EXCERPT), flags: PREG_SPLIT_DELIM_CAPTURE) ?: [] as $token) {
            // The quotation marks and the full stop around a word are not part of it.
            if (preg_match('/\A([^\p{L}\p{N}]*)(.*[\p{L}\p{N}])(.*)\z/us', $token, $match) === 1 && $isHit($match[2])) {
                $parts[count($parts) - 1] .= $match[1];
                array_push($parts, $match[2], $match[3]);
            } else {
                $parts[count($parts) - 1] .= $token;
            }
        }

        return $parts;
    }

    /** @return Word */
    private static function word(string $typed, string $lang): array
    {
        $terms = Tokens::query($typed, $lang);
        $stem = count($terms) === 1 && mb_strlen($terms[0][1], 'UTF-8') >= self::MIN_STEM ? $terms[0][1] : null;
        $start = static fn (string $text): string => '/(?<![\p{L}\p{N}])' . preg_quote($text, '/') . '/u';

        return ['typed' => $typed, 'start' => $start($typed), 'stem' => $stem === null ? null : $start($stem)];
    }

    /** A text as words are compared: without case, accents, the two spellings of an umlaut and the places a word may break at. */
    private static function plain(string $text): string
    {
        return Tokens::fold(mb_strtolower(str_replace("\u{AD}", '', $text), 'UTF-8'));
    }
}
