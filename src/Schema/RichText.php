<?php

declare(strict_types=1);

namespace Leporello\Schema;

/**
 * A ProseMirror document limited to the nodes, marks and heading levels the Field allows. Only the
 * fixed node and mark types below exist, and a link mark carries nothing but `href`.
 */
final class RichText extends Field
{
    use Translatable;

    /** Block nodes a Field may allow. `doc`, `listItem` and `text` are structure and always allowed. */
    private const array NODES = ['paragraph', 'heading', 'bulletList', 'orderedList'];
    private const array MARKS = ['bold', 'italic', 'link'];

    /** @var list<string> */
    private array $marks = [];
    /** @var list<string> */
    private array $nodes = ['paragraph'];
    /** @var list<int> */
    private array $headingLevels = [];
    private ?int $maxLength = null;

    public function marks(string ...$marks): static
    {
        $this->marks = $this->known('mark', self::MARKS, $marks);

        return $this;
    }

    public function nodes(string ...$nodes): static
    {
        $this->nodes = $this->known('node', self::NODES, $nodes);

        return $this;
    }

    public function headingLevels(int ...$levels): static
    {
        foreach ($levels as $level) {
            if ($level < 1 || $level > 6) {
                throw new SchemaError("RichText $this->name: heading levels run from 1 to 6, got $level.");
            }
        }
        $this->headingLevels = array_values($levels);

        return $this;
    }

    /** In characters of text, not counting markup. */
    public function maxLength(int $characters): static
    {
        $this->maxLength = $characters;

        return $this;
    }

    protected function type(): string
    {
        return 'richtext';
    }

    protected function rules(): array
    {
        $headings = in_array('heading', $this->nodes, true);
        if ($headings && $this->headingLevels === []) {
            throw new SchemaError("RichText $this->name allows headings: say which levels with headingLevels().");
        }

        return ($this->marks === [] ? [] : ['marks' => $this->marks])
            + ['nodes' => $this->nodes]
            + ($headings ? ['headingLevels' => $this->headingLevels] : [])
            + ($this->maxLength === null ? [] : ['maxLength' => $this->maxLength]);
    }

    protected function valueProblems(mixed $value): array
    {
        if (!$value instanceof \stdClass || ($value->type ?? null) !== 'doc' || !is_array($value->content ?? null) || !self::only($value, ['type', 'content'])) {
            return ['must be a rich text document: {"type": "doc", "content": [...]}'];
        }
        $problems = [];
        $length = 0;
        $this->blocks($value->content, 'content', $this->nodes, $problems, $length);
        if ($this->maxLength !== null && $length > $this->maxLength) {
            $problems[] = "at most {$this->maxLength} characters, got $length";
        }

        return $problems;
    }

    /**
     * @param array<mixed> $blocks
     * @param list<string> $allowed
     * @param list<string> $problems
     */
    private function blocks(array $blocks, string $at, array $allowed, array &$problems, int &$length): void
    {
        foreach (array_values($blocks) as $i => $node) {
            $here = "{$at}[$i]";
            $type = $node instanceof \stdClass ? $node->type ?? null : null;
            if (!$node instanceof \stdClass || !is_string($type)) {
                $problems[] = "$here: must be a node with a type";
            } elseif (!in_array($type, $allowed, true)) {
                $problems[] = "$here: $type is not allowed here; allowed: " . implode(', ', $allowed);
            } elseif ($type === 'paragraph') {
                if ($this->shaped($node, ['type', 'content'], $here, $problems)) {
                    $this->inline($node->content ?? [], "$here.content", $problems, $length);
                }
            } elseif ($type === 'heading') {
                if ($this->shaped($node, ['type', 'attrs', 'content'], $here, $problems)) {
                    $level = $node->attrs ?? null;
                    $level = $level instanceof \stdClass && self::only($level, ['level']) ? $level->level ?? null : null;
                    if (!in_array($level, $this->headingLevels, true)) {
                        $problems[] = "$here: heading level " . self::show($level) . ' is not allowed; allowed: ' . implode(', ', $this->headingLevels);
                    }
                    $this->inline($node->content ?? [], "$here.content", $problems, $length);
                }
            } else {
                $this->list($node, $type, $here, $problems, $length);
            }
        }
    }

    /** @param list<string> $problems */
    private function list(\stdClass $list, string $type, string $at, array &$problems, int &$length): void
    {
        $attrs = $list->attrs ?? null;
        if (
            !self::only($list, ['type', 'attrs', 'content'])
            || !is_array($list->content ?? null) || $list->content === []
            || !($attrs === null || ($type === 'orderedList' && $attrs instanceof \stdClass && self::only($attrs, ['start']) && is_int($attrs->start ?? null)))
        ) {
            $problems[] = "$at: a $type holds list items" . ($type === 'orderedList' ? ' and may start at a number' : '') . ', nothing else';

            return;
        }
        $nested = ['paragraph', ...array_values(array_intersect($this->nodes, ['bulletList', 'orderedList']))];
        foreach (array_values($list->content) as $i => $item) {
            $here = "$at.content[$i]";
            if (!$item instanceof \stdClass || ($item->type ?? null) !== 'listItem' || !self::only($item, ['type', 'content']) || !is_array($item->content ?? null)) {
                $problems[] = "$here: must be a listItem with content";
            } else {
                $this->blocks($item->content, "$here.content", $nested, $problems, $length);
            }
        }
    }

    /**
     * @param array<mixed>|mixed $content
     * @param list<string> $problems
     */
    private function inline(mixed $content, string $at, array &$problems, int &$length): void
    {
        if (!is_array($content)) {
            $problems[] = "$at: must be a list of text nodes";

            return;
        }
        foreach (array_values($content) as $i => $text) {
            $here = "{$at}[$i]";
            if (
                !$text instanceof \stdClass || ($text->type ?? null) !== 'text' || !self::only($text, ['type', 'marks', 'text'])
                || !is_string($text->text ?? null) || $text->text === '' || !is_array($text->marks ?? [])
            ) {
                $problems[] = "$here: must be a text node with non-empty text";

                continue;
            }
            $length += mb_strlen($text->text);
            foreach (array_values($text->marks ?? []) as $j => $mark) {
                foreach ($this->markProblems($mark) as $problem) {
                    $problems[] = "$here.marks[$j]: $problem";
                }
            }
        }
    }

    /** @return list<string> */
    private function markProblems(mixed $mark): array
    {
        $type = $mark instanceof \stdClass ? $mark->type ?? null : null;
        if (!$mark instanceof \stdClass || !is_string($type)) {
            return ['must be a mark with a type'];
        }
        if (!in_array($type, $this->marks, true)) {
            return ["$type is not allowed here; allowed: " . ($this->marks === [] ? 'none' : implode(', ', $this->marks))];
        }
        if ($type !== 'link') {
            return self::only($mark, ['type']) ? [] : ["a $type mark has no attributes"];
        }
        $attrs = $mark->attrs ?? null;
        if (!self::only($mark, ['type', 'attrs']) || !$attrs instanceof \stdClass || !self::only($attrs, ['href'])) {
            return ['a link mark carries only attrs.href'];
        }

        return Link::hrefProblems($attrs->href ?? null);
    }

    /**
     * Whether $node has no keys besides $keys, else a problem.
     *
     * @param list<string> $keys
     * @param list<string> $problems
     */
    private function shaped(\stdClass $node, array $keys, string $at, array &$problems): bool
    {
        if (self::only($node, $keys)) {
            return true;
        }
        $problems[] = "$at: this node has only " . implode(', ', $keys);

        return false;
    }

    /** @param list<string> $keys */
    private static function only(\stdClass $object, array $keys): bool
    {
        return array_diff(array_keys(get_object_vars($object)), $keys) === [];
    }

    /**
     * @param list<string> $known
     * @param array<string> $names
     * @return list<string>
     */
    private function known(string $kind, array $known, array $names): array
    {
        $unknown = array_diff($names, $known);
        if ($unknown !== []) {
            throw new SchemaError("RichText $this->name: unknown $kind " . implode(', ', $unknown) . '; known: ' . implode(', ', $known) . '.');
        }

        return array_values($names);
    }
}
