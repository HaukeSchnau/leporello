<?php

declare(strict_types=1);

namespace Leporello\Mcp;

use Leporello\ContentError;
use Leporello\Json;

/**
 * Rich text as Assistants read and write it. On disk a rich text value is a ProseMirror document;
 * over MCP it is this Markdown subset:
 *
 * - Blocks sit apart by a blank line: paragraphs, `#` to `######` headings, `- ` lists and `1. `
 *   lists, and Embeds. A list item indents what follows its first line by the width of its marker.
 *   An Embed is a fenced block with the language `embed` and a JSON body `{"type", "id", "fields"}`.
 *   A line holding only `<br>` is an empty paragraph.
 * - Inline: `**bold**`, `*italic*` and `[text](href)`, nested.
 * - A backslash makes the next character literal, a line break included. Text always escapes
 *   `\ * [ ]` and line breaks, and the first character of a paragraph when it would start another block.
 *
 * The two forms convert into each other without loss for every canonical document, which is what
 * ProseMirror itself writes: adjacent text nodes differ in their marks; `marks` is left out when
 * empty and lists bold, italic, link in that order; an empty paragraph or heading has no `content`;
 * an ordered list has `attrs` only when it starts at a number other than 1. Parsing always yields
 * the canonical form.
 */
final class Markdown
{
    /** A mark's rank: when several open at one place, the lower rank opens first. */
    private const array RANK = ['link' => 0, 'bold' => 1, 'italic' => 2];

    private const string HEADING = '/\A(#{1,6})(?:[ \t](.*))?\z/s';
    private const string BULLET = '/\A([-+*])(?: |\z)/';
    private const string ORDERED = '/\A(\d{1,9})([.)])(?: |\z)/';
    private const string FENCE = '/\A```embed[ \t]*\z/';
    private const string FENCE_END = '/\A```[ \t]*\z/';
    private const string EMPTY = '~\A<br ?/?>\z~i';

    /** @throws ContentError when the value is not a rich text document this subset can write */
    public static function fromDocument(mixed $document): string
    {
        if (!$document instanceof \stdClass || ($document->type ?? null) !== 'doc' || !is_array($document->content ?? null)) {
            throw new ContentError('This is not a rich text document.');
        }

        return self::blocks($document->content, false);
    }

    /** @throws ContentError naming what is wrong with the Markdown */
    public static function toDocument(string $markdown): \stdClass
    {
        $lines = self::lines(str_replace("\r\n", "\n", $markdown));

        return (object) ['type' => 'doc', 'content' => self::parseBlocks($lines)];
    }

    // Writing

    /** @param array<mixed> $nodes */
    private static function blocks(array $nodes, bool $inItem): string
    {
        $markdown = '';
        $previous = null;
        $variant = false;
        foreach (array_values($nodes) as $i => $node) {
            $type = $node instanceof \stdClass ? $node->type ?? null : null;
            // Two lists of one kind in a row stay apart only by a different marker.
            $variant = $type === $previous && in_array($type, ['bulletList', 'orderedList'], true) && !$variant;
            if ($i > 0) {
                $tight = $inItem && $previous === 'paragraph' && in_array($type, ['bulletList', 'orderedList'], true);
                $markdown .= $tight ? "\n" : "\n\n";
            }
            $markdown .= match (true) {
                !$node instanceof \stdClass => throw self::cannot('a block that is not a node'),
                $type === 'paragraph' => self::paragraph($node),
                $type === 'heading' => self::heading($node),
                $type === 'bulletList', $type === 'orderedList' => self::list($node, $type, $variant),
                $type === 'embed' => self::embed($node),
                default => throw self::cannot('a ' . (is_string($type) ? $type : 'nameless') . ' node'),
            };
            $previous = $type;
        }

        return $markdown;
    }

    private static function paragraph(\stdClass $node): string
    {
        self::keys($node, ['type', 'content']);
        $content = $node->content ?? [];
        if ($content === []) {
            return '<br>';
        }
        $line = self::inline($content, true);

        // Escapes a first character that would start another block. Leading white space is escaped already.
        return self::startsBlock($line) ? "\\$line" : $line;
    }

    private static function heading(\stdClass $node): string
    {
        self::keys($node, ['type', 'attrs', 'content']);
        $attrs = $node->attrs ?? null;
        $level = $attrs instanceof \stdClass && array_keys(get_object_vars($attrs)) === ['level'] ? $attrs->level : null;
        if (!is_int($level) || $level < 1 || $level > 6) {
            throw self::cannot('a heading without a level from 1 to 6');
        }
        $text = self::inline($node->content ?? [], false);

        return str_repeat('#', $level) . ($text === '' ? '' : " $text");
    }

    private static function list(\stdClass $node, string $type, bool $variant): string
    {
        self::keys($node, ['type', 'attrs', 'content']);
        $attrs = $node->attrs ?? null;
        $start = 1;
        if ($type === 'orderedList' && $attrs instanceof \stdClass && array_keys(get_object_vars($attrs)) === ['start'] && is_int($attrs->start) && $attrs->start >= 0) {
            $start = $attrs->start;
        } elseif ($attrs !== null) {
            throw self::cannot("a $type with these attrs");
        }
        if (!is_array($node->content ?? null) || $node->content === []) {
            throw self::cannot("a $type without items");
        }
        $items = [];
        foreach (array_values($node->content) as $i => $item) {
            $content = $item instanceof \stdClass ? $item->content ?? null : null;
            if (!$item instanceof \stdClass || ($item->type ?? null) !== 'listItem' || !is_array($content)) {
                throw self::cannot("a $type item that is not a listItem with content");
            }
            self::keys($item, ['type', 'content']);
            $marker = $type === 'bulletList' ? ($variant ? '+' : '-') : ($start + $i) . ($variant ? ')' : '.');
            $indent = str_repeat(' ', strlen($marker) + 1);
            $lines = self::lines(self::blocks($content, true));
            $first = array_shift($lines);
            $items[] = ($first === null || $first === '' ? $marker : "$marker $first")
                . implode('', array_map(static fn (string $line): string => "\n" . ($line === '' ? '' : $indent . $line), $lines));
        }

        return implode("\n", $items);
    }

    private static function embed(\stdClass $node): string
    {
        self::keys($node, ['type', 'attrs']);
        $attrs = $node->attrs ?? null;
        $keys = $attrs instanceof \stdClass ? array_keys(get_object_vars($attrs)) : [];
        if (!$attrs instanceof \stdClass || array_diff(['id', 'type', 'fields'], $keys) !== [] || array_diff($keys, ['id', 'type', 'fields']) !== []) {
            throw self::cannot('an embed without exactly id, type and fields');
        }
        $json = json_encode(['type' => $attrs->type, 'id' => $attrs->id, 'fields' => $attrs->fields], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);

        return "```embed\n$json\n```";
    }

    /**
     * Text nodes with their marks. Marks that run on stay open; a mark that ends closes every mark
     * opened inside it, and those that run on open again.
     *
     * @param array<mixed>|mixed $content
     * @param bool $lineStart whether the text starts a line, where leading white space must be escaped
     */
    private static function inline(mixed $content, bool $lineStart): string
    {
        if (!is_array($content)) {
            throw self::cannot('inline content that is not a list');
        }
        $markdown = '';
        /** @var list<string> $open mark keys, outermost first */
        $open = [];
        foreach (array_values($content) as $i => $node) {
            if (
                !$node instanceof \stdClass || ($node->type ?? null) !== 'text' || !is_string($node->text ?? null) || $node->text === ''
                || !is_array($node->marks ?? []) || array_diff(array_keys(get_object_vars($node)), ['type', 'marks', 'text']) !== []
            ) {
                throw self::cannot('inline content other than text nodes with text');
            }
            $marks = self::marks($node->marks ?? []);
            $kept = 0;
            while ($kept < count($open) && in_array($open[$kept], $marks, true)) {
                $kept++;
            }
            while (count($open) > $kept) {
                $markdown .= self::closer((string) array_pop($open));
            }
            foreach ($marks as $key) {
                if (!in_array($key, $open, true)) {
                    $markdown .= self::opener($key);
                    $open[] = $key;
                }
            }
            $text = preg_replace('/[\\\\*\[\]\n\r]/', '\\\\$0', $node->text) ?? '';
            if ($lineStart && $i === 0 && ($text[0] === ' ' || $text[0] === "\t")) {
                $text = "\\$text";
            }
            $markdown .= $text;
        }
        while ($open !== []) {
            $markdown .= self::closer((string) array_pop($open));
        }

        return $markdown;
    }

    /**
     * @param array<mixed> $marks
     * @return list<string> each mark's key (`bold`, `italic`, `link:<href>`), in the order they open
     */
    private static function marks(array $marks): array
    {
        $keys = [];
        foreach ($marks as $mark) {
            $type = $mark instanceof \stdClass ? $mark->type ?? null : null;
            $fields = $mark instanceof \stdClass ? array_keys(get_object_vars($mark)) : [];
            $attrs = $mark instanceof \stdClass ? $mark->attrs ?? null : null;
            $href = $attrs instanceof \stdClass && array_keys(get_object_vars($attrs)) === ['href'] ? $attrs->href : null;
            $keys[] = match (true) {
                ($type === 'bold' || $type === 'italic') && $fields === ['type'] => $type,
                $type === 'link' && $fields === ['type', 'attrs'] && is_string($href) => "link:$href",
                default => throw self::cannot('a mark other than bold, italic or a link with only an href'),
            };
        }
        $keys = array_values(array_unique($keys));
        if (count(preg_grep('/\Alink:/', $keys) ?: []) > 1) {
            throw self::cannot('text with two links');
        }
        usort($keys, static fn (string $a, string $b): int => self::RANK[explode(':', $a)[0]] <=> self::RANK[explode(':', $b)[0]]);

        return $keys;
    }

    private static function opener(string $key): string
    {
        return match ($key) {
            'bold' => '**',
            'italic' => '*',
            default => '[',
        };
    }

    private static function closer(string $key): string
    {
        return match ($key) {
            'bold' => '**',
            'italic' => '*',
            default => '](' . (preg_replace('/[\\\\()\s]/', '\\\\$0', substr($key, strlen('link:'))) ?? '') . ')',
        };
    }

    /** @param list<string> $keys */
    private static function keys(\stdClass $node, array $keys): void
    {
        if (array_diff(array_keys(get_object_vars($node)), $keys) !== []) {
            throw self::cannot('a ' . (is_string($node->type ?? null) ? $node->type : '') . ' node with more than ' . implode(', ', $keys));
        }
    }

    private static function cannot(string $what): ContentError
    {
        return new ContentError("Markdown cannot hold $what.");
    }

    // Reading

    /**
     * @param list<string> $lines
     * @return list<\stdClass>
     */
    private static function parseBlocks(array $lines): array
    {
        $blocks = [];
        $count = count($lines);
        $i = 0;
        while ($i < $count) {
            $line = $lines[$i];
            if (self::isBlank($line)) {
                $i++;
            } elseif (preg_match(self::EMPTY, $line) === 1) {
                $blocks[] = (object) ['type' => 'paragraph'];
                $i++;
            } elseif (preg_match(self::HEADING, $line, $match) === 1) {
                $content = self::parseInline($match[2] ?? '');
                $blocks[] = (object) ['type' => 'heading', 'attrs' => (object) ['level' => strlen($match[1])], ...($content === [] ? [] : ['content' => $content])];
                $i++;
            } elseif (preg_match(self::BULLET, $line) === 1 || preg_match(self::ORDERED, $line) === 1) {
                $blocks[] = self::parseList($lines, $i);
            } elseif (preg_match(self::FENCE, $line) === 1) {
                $blocks[] = self::parseEmbed($lines, $i);
            } elseif (str_starts_with($line, '```')) {
                throw new ContentError('Only ```embed blocks are allowed, not ' . $line . '. Write \\` for a literal backtick at the start of a paragraph.');
            } else {
                $paragraph = [$line];
                for ($i++; $i < $count && !self::isBlank($lines[$i]) && !self::startsBlock($lines[$i]); $i++) {
                    $paragraph[] = ltrim($lines[$i], " \t");
                }
                $blocks[] = (object) ['type' => 'paragraph', 'content' => self::parseInline(implode(' ', $paragraph))];
            }
        }

        return $blocks;
    }

    /** @param list<string> $lines */
    private static function parseList(array $lines, int &$i): \stdClass
    {
        $count = count($lines);
        [$kind, $start] = self::marker($lines[$i]) ?? throw new \LogicException('parseList starts at a list marker.');
        $items = [];
        while ($i < $count) {
            $marker = self::marker($lines[$i]);
            if ($marker === null || $marker[0] !== $kind) {
                break;
            }
            $width = strlen($marker[2]) + 1;
            $item = [(string) substr($lines[$i], $width)];
            for ($i++; $i < $count; $i++) {
                $line = $lines[$i];
                if (self::isBlank($line)) {
                    $next = $i;
                    while ($next < $count && self::isBlank($lines[$next])) {
                        $next++;
                    }
                    if ($next === $count || strspn($lines[$next], ' ') < $width) {
                        break;
                    }
                    array_push($item, ...array_fill(0, $next - $i, ''));
                    $i = $next;
                    $line = $lines[$i];
                }
                if (strspn($line, ' ') >= $width) {
                    $item[] = substr($line, $width);
                } elseif (!self::isBlank($line) && !self::startsBlock($line)) {
                    // A lazy line: it carries on the item's paragraph without its indent.
                    $item[] = $line;
                } else {
                    break;
                }
            }
            $items[] = (object) ['type' => 'listItem', 'content' => self::parseBlocks($item)];
            // A blank line between two items of the list keeps it going.
            $next = $i;
            while ($next < $count && self::isBlank($lines[$next])) {
                $next++;
            }
            $marker = $next < $count ? self::marker($lines[$next]) : null;
            if ($marker !== null && $marker[0] === $kind) {
                $i = $next;
            }
        }

        return $kind === '-' || $kind === '+' || $kind === '*'
            ? (object) ['type' => 'bulletList', 'content' => $items]
            : (object) ['type' => 'orderedList', ...($start === 1 ? [] : ['attrs' => (object) ['start' => $start]]), 'content' => $items];
    }

    /**
     * The list a line's marker starts, the number it starts at, and the marker itself.
     *
     * @return array{string, int, string}|null `-`, `+` or `*` for a bullet list, `.` or `)` for an ordered one
     */
    private static function marker(string $line): ?array
    {
        if (preg_match(self::BULLET, $line, $match) === 1) {
            return [$match[1], 1, $match[1]];
        }
        if (preg_match(self::ORDERED, $line, $match) === 1) {
            return [$match[2], (int) $match[1], $match[1] . $match[2]];
        }

        return null;
    }

    /** @param list<string> $lines */
    private static function parseEmbed(array $lines, int &$i): \stdClass
    {
        $body = [];
        for ($i++; $i < count($lines) && preg_match(self::FENCE_END, $lines[$i]) !== 1; $i++) {
            $body[] = $lines[$i];
        }
        if ($i === count($lines)) {
            throw new ContentError('An ```embed block is not closed with ```.');
        }
        $i++;
        try {
            $embed = Json::decode(implode("\n", $body));
        } catch (\JsonException $e) {
            throw new ContentError("An ```embed block must hold JSON: {$e->getMessage()}.");
        }
        $keys = $embed instanceof \stdClass ? array_keys(get_object_vars($embed)) : [];
        if (!$embed instanceof \stdClass || array_diff(['type', 'fields'], $keys) !== [] || array_diff($keys, ['type', 'id', 'fields']) !== []) {
            throw new ContentError('An ```embed block holds {"type": …, "id": …, "fields": {…}}, and a new Embed leaves out id.');
        }

        return (object) ['type' => 'embed', 'attrs' => (object) [...(property_exists($embed, 'id') ? ['id' => $embed->id] : []), 'type' => $embed->type, 'fields' => $embed->fields]];
    }

    /**
     * Text with `**`, `*` and `[text](href)` as text nodes. A run of stars first closes the
     * innermost bold or italic when it can, then opens bold before italic. Two stars right
     * inside italic open bold, since ending italic and starting it again would mark nothing.
     *
     * @return list<\stdClass>
     */
    private static function parseInline(string $source): array
    {
        /** @var list<array{string, list<string>, ?string}> $runs text, the bold and italic over it, and its link's href */
        $runs = [];
        /** @var list<string> $open `bold`, `italic` and `link`, outermost first */
        $open = [];
        $text = '';
        $linkRuns = 0;
        $quote = static fn (int $at): string => '"' . mb_strimwidth(substr($source, $at), 0, 30, '…') . '"';
        $length = strlen($source);
        $i = 0;
        while ($i < $length) {
            $char = $source[$i];
            if ($char === '\\') {
                $text .= $i + 1 < $length ? $source[$i + 1] : '\\';
                $i += 2;
                continue;
            }
            if ($char !== '*' && $char !== '[' && $char !== ']') {
                $text .= $char;
                $i++;
                continue;
            }
            if ($text !== '') {
                $runs[] = [$text, $open, null];
                $text = '';
            }
            $top = $open[count($open) - 1] ?? null;
            if ($char === '*') {
                $stars = strspn($source, '*', $i);
                for ($left = $stars; $left > 0; $top = $open[count($open) - 1] ?? null) {
                    if ($top === 'italic' && !($left === 2 && !in_array('bold', $open, true))) {
                        array_pop($open);
                        $left--;
                    } elseif ($top === 'bold' && $left >= 2) {
                        array_pop($open);
                        $left -= 2;
                    } elseif ($left >= 2 && !in_array('bold', $open, true)) {
                        $open[] = 'bold';
                        $left -= 2;
                    } elseif (!in_array('italic', $open, true)) {
                        $open[] = 'italic';
                        $left--;
                    } else {
                        throw new ContentError('The stars at ' . $quote($i) . ' do not close the bold and italic before them in order. Write \* for a literal star.');
                    }
                }
                $i += $stars;
            } elseif ($char === '[') {
                if (in_array('link', $open, true)) {
                    throw new ContentError('A link cannot hold another link: ' . $quote($i) . '. Write \[ for a literal bracket.');
                }
                $open[] = 'link';
                $linkRuns = count($runs);
                $i++;
            } else {
                if (!in_array('link', $open, true)) {
                    throw new ContentError('No [ opens the ] at ' . $quote($i) . '. Write \] for a literal bracket.');
                }
                if ($top !== 'link') {
                    throw new ContentError('Close ' . ($top === 'bold' ? '**' : '*') . ' before the ] at ' . $quote($i) . '.');
                }
                if (($source[$i + 1] ?? '') !== '(') {
                    throw new ContentError('A link is [text](url), with nothing between ] and (: ' . $quote($i) . '. Write \[ for a literal bracket.');
                }
                if ($linkRuns === count($runs)) {
                    throw new ContentError('A link needs text: [text](url), at ' . $quote($i) . '.');
                }
                [$href, $end] = self::href($source, $i + 2) ?? throw new ContentError('The link target at ' . $quote($i) . ' is not closed with ).');
                for ($run = $linkRuns; $run < count($runs); $run++) {
                    $runs[$run][2] = $href;
                }
                array_pop($open);
                $i = $end;
            }
        }
        if ($text !== '') {
            $runs[] = [$text, $open, null];
        }
        if ($open !== []) {
            throw new ContentError(match ($open[count($open) - 1]) {
                'bold' => '** is opened but not closed',
                'italic' => '* is opened but not closed',
                default => '[ is opened but not closed with ](url)',
            } . ' in ' . $quote(0) . '. Write \* or \[ for a literal star or bracket.');
        }

        return self::textNodes($runs);
    }

    /**
     * The href of a link from $at, just past `(`, up to the `)` that closes it, and where the text goes on.
     *
     * @return array{string, int}|null
     */
    private static function href(string $source, int $at): ?array
    {
        $href = '';
        $depth = 0;
        for ($i = $at; $i < strlen($source); $i++) {
            $char = $source[$i];
            if ($char === '\\' && $i + 1 < strlen($source)) {
                $href .= $source[++$i];
            } elseif ($char === ')' && $depth === 0) {
                return [$href, $i + 1];
            } else {
                $depth += match ($char) {
                    '(' => 1,
                    ')' => -1,
                    default => 0,
                };
                $href .= $char;
            }
        }

        return null;
    }

    /**
     * Canonical text nodes: marks in rank order, and adjacent runs with the same marks as one node.
     *
     * @param list<array{string, list<string>, ?string}> $runs
     * @return list<\stdClass>
     */
    private static function textNodes(array $runs): array
    {
        /** @var list<array{string, list<\stdClass>}> $nodes */
        $nodes = [];
        foreach ($runs as [$text, $open, $href]) {
            $marks = [
                ...(in_array('bold', $open, true) ? [(object) ['type' => 'bold']] : []),
                ...(in_array('italic', $open, true) ? [(object) ['type' => 'italic']] : []),
                ...($href === null ? [] : [(object) ['type' => 'link', 'attrs' => (object) ['href' => $href]]]),
            ];
            $last = count($nodes) - 1;
            if ($last >= 0 && $nodes[$last][1] == $marks) {
                $nodes[$last][0] .= $text;
            } else {
                $nodes[] = [$text, $marks];
            }
        }

        return array_map(static fn (array $node): \stdClass => (object) ['type' => 'text', ...($node[1] === [] ? [] : ['marks' => $node[1]]), 'text' => $node[0]], $nodes);
    }

    // Lines

    /**
     * The lines of $markdown. A line break after a backslash is text, so it does not end the line.
     *
     * @return list<string>
     */
    private static function lines(string $markdown): array
    {
        $lines = [];
        $line = '';
        $length = strlen($markdown);
        for ($i = 0; $i < $length; $i++) {
            $char = $markdown[$i];
            if ($char === '\\' && $i + 1 < $length) {
                $line .= $char . $markdown[++$i];
            } elseif ($char === "\n") {
                $lines[] = $line;
                $line = '';
            } else {
                $line .= $char;
            }
        }
        $lines[] = $line;

        return $lines;
    }

    private static function isBlank(string $line): bool
    {
        return trim($line, " \t") === '';
    }

    /** Whether a line starts a block other than a paragraph, so it cannot carry on a paragraph. */
    private static function startsBlock(string $line): bool
    {
        return preg_match(self::EMPTY, $line) === 1
            || preg_match(self::HEADING, $line) === 1
            || preg_match(self::BULLET, $line) === 1
            || preg_match(self::ORDERED, $line) === 1
            || str_starts_with($line, '```');
    }
}
