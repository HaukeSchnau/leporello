<?php

declare(strict_types=1);

namespace Leporello\Render;

/**
 * The `id` of each rich text heading in one render, made from its words: `Über uns` is `ueber-uns`,
 * and the next heading with the same words is `ueber-uns-2`. A heading keeps its ID however often the
 * template prints it or asks for it. It never holds an underscore, so it can't clash with a Section's.
 */
final class HeadingIds
{
    /** @var \WeakMap<\stdClass, string> by the heading's node */
    private \WeakMap $ids;

    /** @var array<string, true> */
    private array $taken = [];

    public function __construct()
    {
        $this->ids = new \WeakMap();
    }

    public function of(\stdClass $node, string $text): string
    {
        return $this->ids[$node] ??= $this->free($text);
    }

    private function free(string $text): string
    {
        $lower = strtr(mb_strtolower(self::normalized($text, \Normalizer::FORM_C)), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
        $plain = (string) preg_replace('/\p{Mn}+/u', '', self::normalized($lower, \Normalizer::FORM_D));
        $words = trim((string) preg_replace('/[^a-z0-9]+/', '-', $plain), '-');
        $words = $words === '' ? 'h' : $words;
        for ($id = $words, $n = 2; isset($this->taken[$id]); $n++) {
            $id = "$words-$n";
        }
        $this->taken[$id] = true;

        return $id;
    }

    private static function normalized(string $text, int $form): string
    {
        $normalized = \Normalizer::normalize($text, $form);

        return is_string($normalized) ? $normalized : $text;
    }
}
