<?php

declare(strict_types=1);

namespace Leporello\Search;

use Leporello\ContentError;

/**
 * A search in one language's index, read the way the browser client reads it: the manifest, then
 * only the shards the query's words fall in, then the metadata of the hits.
 *
 * Each word matches its own term and every indexed term that starts with it, so "Schulbuch" finds
 * "Schulbuchausleihe". While typing, the last word as typed is a prefix too. Pages score by BM25
 * with one IDF per query word, plus a bonus for a word in the title, and a Page must match every
 * word. A word the index lacks finds nothing: there is no fallback to a shorter word, which turned
 * "Schuelerzeitung" into every Page about a "Schule" in the search spike.
 *
 * @phpstan-type Hit array{url: string, title: string, score: float}
 * @phpstan-type Manifest array{version: string, n: int, avgdl: float, dl: list<int>, bucket: int, shards: list<string>}
 */
final readonly class Query
{
    private const float K1 = 1.2;
    private const float B = 0.75;
    private const float TITLE_BONUS = 2.0;
    /** What a longer term that starts with the word scores against the word itself. */
    private const float PREFIX_WEIGHT = 0.5;
    /** The most longer terms a word expands to, those on the most Pages first. */
    private const int MAX_EXPANSIONS = 50;
    /** A shorter prefix would expand to half the shard. */
    private const int MIN_PREFIX = 3;

    /** @param string $folder the language's folder in the index: `search/<lang>` */
    public function __construct(private string $folder, private string $lang) {}

    /**
     * @param bool $typing whether the last word may still be half typed
     * @return array{total: int, hits: list<Hit>, terms: list<string>} every hit, the best first, and
     *     the indexed terms the words matched, which an excerpt marks
     */
    public function __invoke(string $query, bool $typing = false): array
    {
        $manifest = $this->manifest();
        try {
            return $this->in($manifest, $query, $typing);
        } catch (ContentError $e) {
            // A Publish may have switched since, and deleted the version this one named.
            $now = $this->manifest();

            return $now['version'] === $manifest['version'] ? throw $e : $this->in($now, $query, $typing);
        }
    }

    /**
     * @param Manifest $manifest
     * @return array{total: int, hits: list<Hit>, terms: list<string>}
     */
    private function in(array $manifest, string $query, bool $typing): array
    {
        $version = "$this->folder/{$manifest['version']}";
        $shards = array_flip($manifest['shards']);
        $words = Tokens::query($query, $this->lang);
        $scores = null;
        $matched = [];
        foreach ($words as $i => [$typed, $stem]) {
            $key = mb_substr($stem, 0, 2, 'UTF-8');
            $terms = isset($shards[$key]) ? self::shard("$version/t/" . bin2hex($key) . '.gz') : [];
            $prefixes = [$stem];
            if ($typing && $i === count($words) - 1) {
                $prefixes[] = $this->lang === 'de' ? Tokens::fold($typed) : $typed;
            }
            $longer = array_filter(array_map(strval(...), array_keys($terms)), static fn (string $term) => $term !== $stem
                && array_filter($prefixes, static fn (string $prefix) => mb_strlen($prefix) >= self::MIN_PREFIX && str_starts_with($term, $prefix)) !== []);
            usort($longer, static fn (string $a, string $b) => count($terms[$b]) <=> count($terms[$a]));
            $matches = [...(isset($terms[$stem]) ? [[$stem, 1.0]] : []), ...array_map(static fn (string $term) => [$term, self::PREFIX_WEIGHT], array_slice($longer, 0, self::MAX_EXPANSIONS))];

            array_push($matched, ...array_column($matches, 0));
            $wordScores = self::scores($matches, $terms, $manifest);
            if ($scores === null) {
                $scores = $wordScores;
            } else {
                foreach ($scores as $doc => $score) {
                    if (isset($wordScores[$doc])) {
                        $scores[$doc] = $score + $wordScores[$doc];
                    } else {
                        unset($scores[$doc]);
                    }
                }
            }
        }
        $scores ??= [];
        uksort($scores, static fn (int $a, int $b) => [$scores[$b], $a] <=> [$scores[$a], $b]);

        $buckets = [];
        $hits = [];
        foreach ($scores as $doc => $score) {
            $bucket = intdiv($doc, $manifest['bucket']);
            $buckets[$bucket] ??= self::bucket("$version/m/$bucket.gz");
            [$url, $title] = $buckets[$bucket][$doc % $manifest['bucket']] ?? throw new ContentError("The search index has no metadata for Page $doc.");
            $hits[] = ['url' => $url, 'title' => $title, 'score' => round($score, 3)];
        }

        return ['total' => count($hits), 'hits' => $hits, 'terms' => array_values(array_unique($matched))];
    }

    /**
     * The best score of each Page among one word's matching terms. One IDF for the word, from every
     * Page any of its terms is on, so a rare longer term does not outscore the word itself.
     *
     * @param list<array{string, float}> $matches each term and its weight
     * @param array<string, list<int>> $terms the shard
     * @param array{n: int, avgdl: float, dl: list<int>} $manifest
     * @return array<int, float> by Page number
     */
    private static function scores(array $matches, array $terms, array $manifest): array
    {
        $postings = [];
        $pages = [];
        foreach ($matches as [$term, $weight]) {
            $doc = 0;
            $list = $terms[$term] ?? [];
            for ($j = 0; $j + 1 < count($list); $j += 2) {
                $doc += $list[$j];
                $postings[] = [$doc, $list[$j + 1], $weight];
                $pages[$doc] = true;
            }
        }
        $n = count($pages);
        $idf = log(1 + ($manifest['n'] - $n + 0.5) / ($n + 0.5));
        $scores = [];
        foreach ($postings as [$doc, $packed, $weight]) {
            $tf = $packed >> 1;
            $length = $manifest['avgdl'] > 0 ? ($manifest['dl'][$doc] ?? 0) / $manifest['avgdl'] : 0;
            $score = $weight * $idf * (($tf * (self::K1 + 1)) / ($tf + self::K1 * (1 - self::B + self::B * $length)) + ($packed & 1) * self::TITLE_BONUS);
            $scores[$doc] = max($scores[$doc] ?? 0.0, $score);
        }

        return $scores;
    }

    /** @return Manifest */
    private function manifest(): array
    {
        $json = @file_get_contents("$this->folder/manifest.json");
        if ($json === false) {
            throw new ContentError(basename(dirname($this->folder)) . "/$this->lang/manifest.json is missing: Publish writes the search index, or leporello due on a Site with nothing due.");
        }
        $manifest = json_decode($json, true);
        if (!is_array($manifest) || !is_string($manifest['version'] ?? null) || !is_int($manifest['n'] ?? null) || !is_int($manifest['bucket'] ?? null)
            || !is_array($manifest['dl'] ?? null) || !is_array($manifest['shards'] ?? null) || !is_numeric($manifest['avgdl'] ?? null)) {
            throw new ContentError("The search index's manifest for $this->lang is broken.");
        }

        return [
            'version' => $manifest['version'],
            'n' => $manifest['n'],
            'avgdl' => (float) $manifest['avgdl'],
            'dl' => array_values(array_filter($manifest['dl'], is_int(...))),
            'bucket' => max(1, $manifest['bucket']),
            'shards' => array_values(array_filter($manifest['shards'], is_string(...))),
        ];
    }

    /** @return array<string, list<int>> each term's postings */
    private static function shard(string $file): array
    {
        $terms = [];
        foreach (self::read($file) as $term => $postings) {
            if (is_array($postings)) {
                $terms[(string) $term] = array_values(array_filter($postings, is_int(...)));
            }
        }

        return $terms;
    }

    /** @return list<array{string, string}> the URL and title of each Page */
    private static function bucket(string $file): array
    {
        return array_map(static fn (mixed $row) => is_array($row) && is_string($row[0] ?? null) && is_string($row[1] ?? null)
            ? [$row[0], $row[1]]
            : throw new ContentError("The search index's " . basename($file) . ' is broken.'), array_values(self::read($file)));
    }

    /** @return array<mixed> */
    private static function read(string $file): array
    {
        $bytes = @file_get_contents($file);
        $json = $bytes === false ? false : gzdecode($bytes);
        $decoded = $json === false ? null : json_decode($json, true);

        return is_array($decoded) ? $decoded : throw new ContentError("The search index's " . basename($file) . ' is missing or broken.');
    }
}
