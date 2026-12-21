<?php

declare(strict_types=1);

namespace Leporello\Search;

/**
 * One language's search index, built in memory. A version is a folder of gzip files that the
 * browser inflates itself, so a host's compression settings never change what it receives:
 *
 * - `t/<key>.gz`: the terms that start with the two letters `<key>`, as hex of their UTF-8, each
 *   with its postings `[doc gap, tf × 2 + in title, …]`
 * - `m/<n>.gz`: the URL and title of Pages 10n to 10n + 9
 * - `f/<doc>.gz`: one Page's text, for the excerpt around a hit
 *
 * The manifest beside the versions names the current one and holds what scoring needs before any
 * shard: the number of Pages, their lengths and the shard keys. A version's name is a hash of
 * everything in it, so its files never change and the same Content builds the same version.
 *
 * @phpstan-type IndexedPage array{url: string, title: string, text: string}
 * @phpstan-type Manifest array{version: string, previous: ?string, seq: int, schema: string, n: int, avgdl: float, dl: list<int>, bucket: int, shards: list<string>}
 */
final readonly class LanguageIndex
{
    /** Pages per metadata bucket. More cost bytes per query, fewer cost files (search spike, meta-bucket sweep). */
    public const int BUCKET = 10;

    /**
     * @param array<string, string> $files bytes by path inside the version
     * @param array{n: int, avgdl: float, dl: list<int>, bucket: int, shards: list<string>} $stats
     */
    private function __construct(
        public string $version,
        public array $files,
        private array $stats,
    ) {}

    /** @param list<IndexedPage> $pages in a fixed order, which numbers them in the index */
    public static function build(array $pages, string $lang): self
    {
        $postings = [];
        $lengths = [];
        foreach ($pages as $doc => ['title' => $title, 'text' => $text]) {
            $terms = Tokens::of($text, $lang);
            foreach ($terms as $term) {
                $postings[$term][$doc] = ($postings[$term][$doc] ?? 0) + 2;
            }
            // A title word counts once whatever its frequency, and only the text counts towards the length.
            foreach (array_unique(Tokens::of($title, $lang)) as $term) {
                $postings[$term][$doc] = ($postings[$term][$doc] ?? 0) | 1;
            }
            $lengths[] = count($terms);
        }

        $shards = [];
        foreach ($postings as $term => $byDoc) {
            $term = (string) $term;
            $flat = [];
            $previous = 0;
            foreach ($byDoc as $doc => $weight) {
                array_push($flat, $doc - $previous, $weight);
                $previous = $doc;
            }
            $shards[mb_substr($term, 0, 2, 'UTF-8')][$term] = $flat;
        }
        ksort($shards, SORT_STRING);

        $files = [];
        foreach ($shards as $key => $terms) {
            ksort($terms, SORT_STRING);
            // An object even when every term is a number, which PHP keys as a list.
            $files['t/' . bin2hex((string) $key) . '.gz'] = self::gzip((object) $terms);
        }
        foreach (array_chunk($pages, self::BUCKET) as $n => $bucket) {
            $files["m/$n.gz"] = self::gzip(array_map(static fn (array $doc) => [$doc['url'], $doc['title']], $bucket));
        }
        foreach ($pages as $doc => ['text' => $text]) {
            $files["f/$doc.gz"] = gzencode($text, 9) ?: throw new \RuntimeException('Could not gzip a fragment.');
        }
        $stats = [
            'n' => count($pages),
            'avgdl' => $pages === [] ? 0.0 : round(array_sum($lengths) / count($pages), 2),
            'dl' => $lengths,
            'bucket' => self::BUCKET,
            'shards' => array_map('strval', array_keys($shards)),
        ];
        $hash = hash_init('sha256');
        hash_update($hash, self::json($stats));
        foreach ($files as $path => $bytes) {
            hash_update($hash, "$path\0" . strlen($bytes) . "\0$bytes");
        }

        return new self(substr(hash_final($hash), 0, 16), $files, $stats);
    }

    /**
     * The manifest that makes this version current.
     *
     * @param int $seq the Change log's head it was built at
     * @param string $schema the hash of the Schema it was built with
     * @param ?string $previous the version it replaces, kept for visitors who loaded the manifest before
     */
    public function manifest(int $seq, string $schema, ?string $previous): string
    {
        return self::json(['version' => $this->version, 'previous' => $previous, 'seq' => $seq, 'schema' => $schema] + $this->stats) . "\n";
    }

    /** @param array<mixed>|\stdClass $value */
    private static function gzip(array|\stdClass $value): string
    {
        // The level and the missing timestamp keep the bytes the same on every build.
        return gzencode(self::json($value), 9) ?: throw new \RuntimeException('Could not gzip a shard.');
    }

    /** @param array<mixed>|\stdClass $value */
    private static function json(array|\stdClass $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }
}
