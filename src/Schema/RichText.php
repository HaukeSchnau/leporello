<?php

declare(strict_types=1);

namespace Leporello\Schema;

use Leporello\Content\Ids;

/**
 * A ProseMirror document limited to the nodes, marks and heading levels the Field allows. Only the
 * fixed node and mark types below exist, and a link mark carries nothing but `href`. The Embeds it
 * allows sit between the document's blocks as `embed` nodes (see Embed).
 *
 * @phpstan-import-type Problem from Field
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
    /** @var list<string> */
    private array $embeds = [];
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
                $this->mistake("heading levels run from 1 to 6, got $level");
            }
        }
        $this->headingLevels = array_values($levels);

        return $this;
    }

    /** The names of the Site's Embeds this Field may hold. */
    public function embeds(string ...$embeds): static
    {
        $this->embeds = array_values($embeds);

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

    protected function ruleProblems(string $path, Site $site): array
    {
        $problems = [];
        if (in_array('heading', $this->nodes, true) && $this->headingLevels === []) {
            $problems[] = ['path' => $path, 'message' => 'allows headings: say which levels with headingLevels()'];
        }
        foreach ($this->embeds as $embed) {
            if (!$site->hasEmbed($embed)) {
                $problems[] = ['path' => $path, 'message' => "allows the Embed $embed, which the Schema does not declare"];
            }
        }

        return $problems;
    }

    protected function rules(): array
    {
        $headings = in_array('heading', $this->nodes, true);

        return ($this->marks === [] ? [] : ['marks' => $this->marks])
            + ['nodes' => $this->nodes]
            + ($headings ? ['headingLevels' => $this->headingLevels] : [])
            + ($this->embeds === [] ? [] : ['embeds' => $this->embeds])
            + ($this->maxLength === null ? [] : ['maxLength' => $this->maxLength]);
    }

    protected function problemsAt(string $path, mixed $value, Site $site): array
    {
        if (!$value instanceof \stdClass || ($value->type ?? null) !== 'doc' || !is_array($value->content ?? null) || !self::only($value, ['type', 'content'])) {
            return self::at($path, ['must be a rich text document: {"type": "doc", "content": [...]}']);
        }
        $problems = [];
        $length = 0;
        $embeds = [];
        $this->blocks($value->content, 'content', [...$this->nodes, ...($this->embeds === [] ? [] : ['embed'])], $problems, $length, $embeds);
        if ($this->maxLength !== null && $length > $this->maxLength) {
            $problems[] = "at most {$this->maxLength} characters, got $length";
        }

        return [...self::at($path, $problems), ...$this->embedProblems($embeds, $path, $site)];
    }

    /**
     * @param list<array{string, \stdClass}> $embeds each `embed` node and where it sits
     * @return list<Problem>
     */
    private function embedProblems(array $embeds, string $path, Site $site): array
    {
        $problems = [];
        $seen = [];
        foreach ($embeds as [$here, $node]) {
            $attrs = $node->attrs ?? null;
            $id = $attrs instanceof \stdClass ? $attrs->id ?? null : null;
            $type = $attrs instanceof \stdClass ? $attrs->type ?? null : null;
            if (!$attrs instanceof \stdClass || !self::only($node, ['type', 'attrs'])) {
                $problems[] = ['field' => $path, 'message' => "$here: an embed node has only attrs: {\"id\", \"type\", \"fields\"}"];
            } elseif (!Ids::is('em', $id)) {
                $problems[] = ['field' => $path, 'message' => "$here: an Embed needs an id, em_ and a ULID, got " . self::show($id)];
            } elseif (isset($seen[$id])) {
                $problems[] = ['field' => "$path/$id", 'message' => 'is the ID of two Embeds; each needs its own'];
            } elseif (!in_array($type, $this->embeds, true)) {
                $seen[$id] = true;
                $problems[] = ['field' => "$path/$id", 'message' => self::show($type) . self::NOT_ALLOWED . " $this->name; allowed: " . ($this->embeds === [] ? 'none' : implode(', ', $this->embeds))];
            } else {
                $seen[$id] = true;
                array_push($problems, ...$site->embed($type)->problems($attrs, "$path/$id", $site));
            }
        }

        return $problems;
    }

    /**
     * @param array<mixed> $blocks
     * @param list<string> $allowed
     * @param list<string> $problems
     * @param list<array{string, \stdClass}> $embeds the `embed` nodes found, for the caller to check
     */
    private function blocks(array $blocks, string $at, array $allowed, array &$problems, int &$length, array &$embeds): void
    {
        foreach (array_values($blocks) as $i => $node) {
            $here = "{$at}[$i]";
            $type = $node instanceof \stdClass ? $node->type ?? null : null;
            if (!$node instanceof \stdClass || !is_string($type)) {
                $problems[] = "$here: must be a node with a type";
            } elseif ($type === 'embed' && $at === 'content') {
                // In a Field that takes none too, so that the problem stands at the Embed's own path.
                $embeds[] = [$here, $node];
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
                $this->list($node, $type, $here, $problems, $length, $embeds);
            }
        }
    }

    /**
     * @param list<string> $problems
     * @param list<array{string, \stdClass}> $embeds
     */
    private function list(\stdClass $list, string $type, string $at, array &$problems, int &$length, array &$embeds): void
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
                $this->blocks($item->content, "$here.content", $nested, $problems, $length, $embeds);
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
            $this->mistake("unknown $kind " . implode(', ', $unknown) . '; known: ' . implode(', ', $known));
        }

        return array_values(array_intersect($names, $known));
    }
}
