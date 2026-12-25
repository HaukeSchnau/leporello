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
 * everything in it, so its files never change and the same Content builds the same version, whether it is
 * built from nothing or with what the version before it knew.
 *
 * @phpstan-type IndexedPage array{url: string, title: string, text: string}
 * @phpstan-type Stats array{n: int, avgdl: float, dl: list<int>, bucket: int, shards: list<string>}
 * @phpstan-type Manifest array{version: string, previous: ?string, seq: int, schema: string, n: int, avgdl: float, dl: list<int>, bucket: int, shards: list<string>}
 */
final readonly class LanguageIndex
{
    /** Pages per metadata bucket. More cost bytes per query, fewer cost files (search spike, meta-bucket sweep). */
    public const int BUCKET = 10;

    /**
     * @param array<string, string> $files bytes by path inside the version
     * @param Stats $stats
     */
    private function __construct(
        public string $version,
        public array $files,
        private array $stats,
    ) {}

    /**
     * @param list<IndexedPage> $pages in a fixed order, which numbers them in the index
     * @param ?string $before the language folder whose current version this one replaces, built by the same
     *     format and Schema. Stemming and compressing take most of a build, so what is still the same comes from there.
     */
    public static function build(array $pages, string $lang, ?string $before = null): self
    {
        $old = $before === null ? [] : self::read($before);
        $known = self::weights($old);
        $postings = [];
        $lengths = [];
        foreach ($pages as $doc => ['title' => $title, 'text' => $text]) {
            $weights = $known["$title\0$text"] ?? null;
            if ($weights === null) {
                $weights = [];
                foreach (Tokens::of($text, $lang) as $term) {
                    $weights[$term] = ($weights[$term] ?? 0) + 2;
                }
                // A title word counts once whatever its frequency, and only the text counts towards the length.
                foreach (array_unique(Tokens::of($title, $lang)) as $term) {
                    $weights[$term] = ($weights[$term] ?? 0) | 1;
                }
            }
            foreach ($weights as $term => $weight) {
                $postings[$term][$doc] = $weight;
            }
            $lengths[] = array_sum(array_map(static fn (int $weight): int => $weight >> 1, $weights));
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
            $path = 't/' . bin2hex((string) $key) . '.gz';
            $files[$path] = self::gzip(self::json((object) $terms), $old[$path] ?? null);
        }
        foreach (array_chunk($pages, self::BUCKET) as $n => $bucket) {
            $files["m/$n.gz"] = self::gzip(self::json(array_map(static fn (array $doc) => [$doc['url'], $doc['title']], $bucket)), $old["m/$n.gz"] ?? null);
        }
        foreach ($pages as $doc => ['text' => $text]) {
            $files["f/$doc.gz"] = self::gzip($text, $old["f/$doc.gz"] ?? null);
        }
        $stats = [
            'n' => count($pages),
            'avgdl' => $pages === [] ? 0.0 : round(array_sum($lengths) / count($pages), 2),
            'dl' => $lengths,
            'bucket' => self::BUCKET,
            'shards' => array_map('strval', array_keys($shards)),
        ];

        return new self(self::version($stats, $files), $files, $stats);
    }

    /**
     * @param array<mixed> $stats
     * @param array<string, string> $files in the order build() makes them
     */
    private static function version(array $stats, array $files): string
    {
        $hash = hash_init('sha256');
        hash_update($hash, self::json($stats));
        foreach ($files as $path => $bytes) {
            hash_update($hash, "$path\0" . strlen($bytes) . "\0$bytes");
        }

        return substr(hash_final($hash), 0, 16);
    }

    /**
     * The files of the current version in the language folder $dir, each as its bytes and what they hold. None
     * when one is missing or damaged, which the version's name tells.
     *
     * @return array<string, array{string, string}>
     */
    private static function read(string $dir): array
    {
        $manifest = json_decode((string) @file_get_contents("$dir/manifest.json"), true);
        if (!is_array($manifest) || !is_string($manifest['version'] ?? null) || !is_int($manifest['n'] ?? null) || !is_array($manifest['shards'] ?? null)) {
            return [];
        }
        $paths = array_map(static fn (string $key): string => 't/' . bin2hex($key) . '.gz', array_filter($manifest['shards'], is_string(...)));
        for ($n = 0; $n * self::BUCKET < $manifest['n']; $n++) {
            $paths[] = "m/$n.gz";
        }
        for ($doc = 0; $doc < $manifest['n']; $doc++) {
            $paths[] = "f/$doc.gz";
        }
        $files = [];
        foreach ($paths as $path) {
            $files[$path] = (string) @file_get_contents("$dir/{$manifest['version']}/$path");
        }
        if (self::version(array_diff_key($manifest, array_flip(['version', 'previous', 'seq', 'schema'])), $files) !== $manifest['version']) {
            return [];
        }

        return array_map(static fn (string $bytes): array => [$bytes, (string) gzdecode($bytes)], $files);
    }

    /**
     * How much each term weighs on each Page of a version: twice how often it is in the text, and 1 for the title.
     *
     * @param array<string, array{string, string}> $files read()'s
     * @return array<string, array<int>> by the Page's title and text, then by term
     */
    private static function weights(array $files): array
    {
        $titles = [];
        $weights = [];
        foreach ($files as $path => [, $json]) {
            $held = str_starts_with($path, 'f/') ? null : json_decode($json, true);
            foreach (is_array($held) ? $held : [] as $term => $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                if (str_starts_with($path, 'm/')) {
                    $titles[] = is_string($entry[1] ?? null) ? $entry[1] : '';
                    continue;
                }
                $doc = 0;
                foreach (array_chunk(array_filter($entry, is_int(...)), 2) as [$gap, $weight]) {
                    $doc += $gap;
                    $weights[$doc][$term] = $weight;
                }
            }
        }
        $byText = [];
        foreach ($titles as $doc => $title) {
            $byText["$title\0" . ($files["f/$doc.gz"][1] ?? '')] = $weights[$doc] ?? [];
        }

        return $byText;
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

    /** @param array{string, string}|null $old the file's bytes in the version before, and what they hold */
    private static function gzip(string $held, ?array $old): string
    {
        // The level and the missing timestamp keep the bytes the same on every build.
        return $old !== null && $old[1] === $held ? $old[0] : (gzencode($held, 9) ?: throw new \RuntimeException('Could not gzip a file of the search index.'));
    }

    /** @param array<mixed>|\stdClass $value */
    private static function json(array|\stdClass $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }
}
