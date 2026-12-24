<?php

declare(strict_types=1);

namespace Leporello\Render;

/**
 * A rich text Field's value in a template. Printing it renders the stored ProseMirror document to
 * HTML: the only raw output a template makes. Only the fixed node and mark types below become
 * markup, all text is escaped, and a link becomes an anchor only for an allowed target. Anything
 * else, such as an unknown node or a `javascript:` link, renders nothing or its text alone. A
 * document `check` would reject still renders safely.
 */
final readonly class RichText implements \Stringable
{
    /** Marks by how they nest, outermost first. */
    private const array MARKS = ['bold' => 'strong', 'italic' => 'em'];

    public function __construct(
        public string $page,
        public string $field,
        private ?\stdClass $document,
        private Values $values,
        private ?FieldTags $tags = null,
    ) {}

    public function __toString(): string
    {
        $html = $this->blocks($this->document->content ?? null);

        return $this->tags?->mark($this->field, $html, blocks: true) ?? $html;
    }

    private function blocks(mixed $nodes): string
    {
        $html = '';
        foreach (is_array($nodes) ? $nodes : [] as $node) {
            $html .= $node instanceof \stdClass ? $this->block($node) : '';
        }

        return $html;
    }

    private function block(\stdClass $node): string
    {
        $content = $node->content ?? null;
        $attrs = $node->attrs ?? null;
        $level = $attrs instanceof \stdClass ? $attrs->level ?? null : null;
        $start = $attrs instanceof \stdClass ? $attrs->start ?? null : null;

        return match ($node->type ?? null) {
            'paragraph' => '<p>' . $this->inline($content) . '</p>',
            'heading' => is_int($level) && $level >= 1 && $level <= 6
                ? "<h$level>" . $this->inline($content) . "</h$level>"
                : '<p>' . $this->inline($content) . '</p>',
            'bulletList' => '<ul>' . $this->items($content) . '</ul>',
            'orderedList' => (is_int($start) && $start !== 1 ? "<ol start=\"$start\">" : '<ol>') . $this->items($content) . '</ol>',
            'embed' => $this->values->embed($attrs, $this->field),
            default => '',
        };
    }

    private function items(mixed $items): string
    {
        $html = '';
        foreach (is_array($items) ? $items : [] as $item) {
            if ($item instanceof \stdClass && ($item->type ?? null) === 'listItem') {
                $html .= '<li>' . $this->blocks($item->content ?? null) . '</li>';
            }
        }

        return $html;
    }

    private function inline(mixed $nodes): string
    {
        $html = '';
        foreach (is_array($nodes) ? $nodes : [] as $node) {
            if (!$node instanceof \stdClass || ($node->type ?? null) !== 'text' || !is_string($node->text ?? null)) {
                continue;
            }
            $types = [];
            $href = null;
            foreach (is_array($node->marks ?? null) ? $node->marks : [] as $mark) {
                $type = $mark instanceof \stdClass ? $mark->type ?? null : null;
                if ($type === 'link') {
                    $attrs = $mark->attrs ?? null;
                    $href = $this->values->href($attrs instanceof \stdClass ? $attrs->href ?? null : null);
                } elseif (is_string($type)) {
                    $types[$type] = true;
                }
            }
            $text = str_replace("\n", '<br>', self::escape($node->text));
            foreach (array_reverse(self::MARKS) as $type => $tag) {
                $text = isset($types[$type]) ? "<$tag>$text</$tag>" : $text;
            }
            $html .= $href === null ? $text : '<a href="' . self::escape($href) . "\">$text</a>";
        }

        return $html;
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
