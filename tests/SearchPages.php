<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Assert;

/** Pages written straight into a FixtureSite's Content, and `leporello search` run against its index. */
trait SearchPages
{
    private static int $pages = 0;

    /**
     * @param array<string, mixed> $fields
     * @param array<string, array<string, mixed>> $translations each language's values by Field path
     */
    private function writePage(string $tree, string $template, string $status, array $fields, array $translations = []): string
    {
        $id = sprintf('pg_01JFQ9SEARCH%014d', ++self::$pages);
        $page = ['format' => 2, 'id' => $id, 'template' => $template, 'status' => $status, 'fields' => $fields];
        foreach ($translations as $lang => $values) {
            foreach ($values as $path => $value) {
                $page['translations'][$lang][$path] = ['value' => $value, 'source' => '0000000000000000'];
            }
        }
        @mkdir("$this->site/content/$tree", 0777, true);
        file_put_contents("$this->site/content/$tree/page.json", json_encode($page, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");

        return $id;
    }

    /** A rich text document of one paragraph per string. */
    private static function doc(string ...$paragraphs): \stdClass
    {
        return (object) ['type' => 'doc', 'content' => array_map(
            static fn (string $text) => (object) ['type' => 'paragraph', 'content' => [(object) ['type' => 'text', 'text' => $text]]],
            $paragraphs,
        )];
    }

    /**
     * @param string $folder the Site's folder, or another one that holds a Site
     * @return array{query: string, lang: string, total: int, hits: list<array{url: string, title: string, score: float}>}
     */
    private function search(string $query, string $lang = 'de', bool $prefix = false, ?string $folder = null): array
    {
        $site = $this->site;
        $this->site = $folder ?? $site;
        try {
            [$exitCode, $stdout, $stderr] = $this->leporello(['search', '--lang', $lang, ...($prefix ? ['--prefix'] : []), $query]);
        } finally {
            $this->site = $site;
        }
        Assert::assertSame(0, $exitCode, $stdout . $stderr);
        /** @var array{query: string, lang: string, total: int, hits: list<array{url: string, title: string, score: float}>} */
        return self::decode($stdout);
    }
}
