<?php

declare(strict_types=1);

namespace Leporello\Render;

/**
 * A Page's `<link rel="alternate" hreflang>` tags, one per language it exists in. A Page in one language
 * only has none, so search engines pair only Pages that exist in both.
 */
final readonly class Hreflang implements \Stringable
{
    /** @param array<string, string> $urls language => absolute URL */
    public function __construct(private array $urls) {}

    public function __toString(): string
    {
        if (count($this->urls) < 2) {
            return '';
        }
        $links = [];
        foreach ($this->urls as $lang => $url) {
            $links[] = sprintf('<link rel="alternate" hreflang="%s" href="%s">', self::escape($lang), self::escape($url));
        }

        return implode("\n", $links);
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
