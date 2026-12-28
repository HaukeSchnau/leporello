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
        $this->tags?->note($this->field, self::lines($this->document->content ?? null));

        return $this->tags?->mark($this->field, $html, blocks: true) ?? $html;
    }

    /** Whether it shows nothing: no text and no Embed. */
    public function isEmpty(): bool
    {
        return !self::shows($this->document->content ?? null);
    }

    /**
     * Its headings in order, for a table of contents, each with the `id` it prints.
     *
     * @return list<Heading>
     */
    public function headings(): array
    {
        $this->tags?->note($this->field, self::lines($this->document->content ?? null));
        $headings = [];
        $nodes = $this->document->content ?? null;
        foreach (is_array($nodes) ? $nodes : [] as $node) {
            $level = $node instanceof \stdClass ? self::level($node) : null;
            if ($node instanceof \stdClass && $level !== null && self::shows($node->content ?? null)) {
                $text = self::text($node);
                $headings[] = new Heading($this->values->headings->of($node, $text), new Text($this->page, $this->field, $text), $level);
            }
        }

        return $headings;
    }

    private static function shows(mixed $nodes): bool
    {
        foreach (is_array($nodes) ? $nodes : [] as $node) {
            if ($node instanceof \stdClass && (($node->type ?? null) === 'embed' || trim(self::text($node)) !== '' || self::shows($node->content ?? null))) {
                return true;
            }
        }

        return false;
    }

    /** Its words, a paragraph, a heading and a list item each on a line of its own. */
    private static function lines(mixed $nodes): string
    {
        $lines = '';
        foreach (is_array($nodes) ? $nodes : [] as $node) {
            if ($node instanceof \stdClass) {
                $text = self::text($node);
                $lines .= $text === '' ? self::lines($node->content ?? null) : "$text\n";
            }
        }

        return $lines;
    }

    /** The words of a text node, or of the text nodes in a heading. */
    private static function text(\stdClass $node): string
    {
        $text = is_string($node->text ?? null) ? $node->text : '';
        foreach (is_array($node->content ?? null) ? $node->content : [] as $inner) {
            $text .= $inner instanceof \stdClass && is_string($inner->text ?? null) ? $inner->text : '';
        }

        return $text;
    }

    /** The level of a heading node, or null for any other node. */
    private static function level(\stdClass $node): ?int
    {
        $attrs = $node->attrs ?? null;
        $level = $attrs instanceof \stdClass ? $attrs->level ?? null : null;

        return ($node->type ?? null) === 'heading' && is_int($level) && $level >= 1 && $level <= 6 ? $level : null;
    }

    private function heading(\stdClass $node): string
    {
        $level = self::level($node);
        $content = $node->content ?? null;
        if ($level === null) {
            return '<p>' . $this->inline($content) . '</p>';
        }
        $id = self::shows($content) ? ' id="' . $this->values->headings->of($node, self::text($node)) . '"' : '';

        return "<h$level$id>" . $this->inline($content) . "</h$level>";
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
        $start = $attrs instanceof \stdClass ? $attrs->start ?? null : null;

        return match ($node->type ?? null) {
            'paragraph' => '<p>' . $this->inline($content) . '</p>',
            'heading' => $this->heading($node),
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
