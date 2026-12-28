<?php

declare(strict_types=1);

namespace Leporello\Changes;

/**
 * A rich text as a person sees it: its blocks with their words, each under the heading above it, and its
 * Embeds. It says where in the text something changed, which "Text geändert" does not: under which heading, or
 * whether it is a heading itself.
 *
 * @phpstan-type Word array{text: string, bold: bool, italic: bool, href: ?string}
 * @phpstan-type Block array{kind: 'heading'|'item'|'paragraph', words: list<Word>}
 * @phpstan-type Said array{heading: ?string, isHeading: bool, words: string}
 */
final readonly class RichTextWords
{
    private const array KINDS = ['heading' => 'eine Überschrift', 'item' => 'ein Punkt in einer Liste', 'paragraph' => 'ein Absatz'];

    /**
     * @param list<Block> $blocks
     * @param array<string, array{\stdClass, int}> $embeds by ID: what each holds, and how many blocks stand above it
     */
    private function __construct(private array $blocks, public array $embeds) {}

    public static function of(mixed $doc): self
    {
        [$blocks, $embeds] = [[], []];
        self::read($doc instanceof \stdClass && is_array($doc->content ?? null) ? $doc->content : [], 'paragraph', $blocks, $embeds);

        return new self($blocks, $embeds);
    }

    /** The first heading, or else the first words. */
    public function opening(): ?string
    {
        foreach (['heading', null] as $kind) {
            foreach ($this->blocks as $block) {
                if ($block['words'] !== [] && ($kind === null || $block['kind'] === $kind)) {
                    return self::text($block);
                }
            }
        }

        return null;
    }

    /** The heading an Embed stands under. */
    public function headingOf(string $embed): ?string
    {
        return $this->headingAbove($this->embeds[$embed][1] ?? 0);
    }

    /**
     * What changed in the words on the way to $after, and how they look and where they lead. Embeds are not among it.
     *
     * @param \Closure(string): string $target what a link leads to
     * @return list<Said>
     */
    public function changedTo(self $after, \Closure $target): array
    {
        [$was, $wasIn] = $this->row();
        [$is, $isIn] = $after->row();
        [$old, $new] = [array_column($was, 'text'), array_column($is, 'text')];
        $said = [];
        [$i, $j] = [0, 0];
        $hunks = TextWords::hunks($old, $new);
        foreach ([...$hunks, [count($old), count($old), count($new), count($new)]] as $hunk) {
            array_push($said, ...$this->looks($after, array_slice($was, $i, $hunk[0] - $i), array_slice($is, $j, $hunk[2] - $j), array_slice($wasIn, $i, $hunk[0] - $i), array_slice($isIn, $j, $hunk[2] - $j), $target));
            if ($hunk[0] < $hunk[1] || $hunk[2] < $hunk[3]) {
                $said[] = $this->replaced($after, $old, $new, $wasIn, $isIn, $hunk);
            }
            [$i, $j] = [$hunk[1], $hunk[3]];
        }
        if ($said === [] && count($this->blocks) !== count($after->blocks)) {
            $said[] = ['heading' => null, 'isHeading' => false, 'words' => 'Absätze anders aufgeteilt'];
        }

        return $said;
    }

    /**
     * @param list<string> $old
     * @param list<string> $new
     * @param list<int> $wasIn the block of each word
     * @param list<int> $isIn
     * @param array{int, int, int, int} $hunk
     * @return Said
     */
    private function replaced(self $after, array $old, array $new, array $wasIn, array $isIn, array $hunk): array
    {
        [$from, $to, $start, $end] = $hunk;
        $came = $end > $start;
        // Where it stands in the text now, or stood when nothing of it is left.
        [$text, $in, $first, $last] = $came ? [$after, $isIn, $start, $end - 1] : [$this, $wasIn, $from, $to - 1];
        [$top, $bottom] = [$in[$first], $in[$last]];
        $isWhole = ($in[$first - 1] ?? null) !== $top && ($in[$last + 1] ?? null) !== $bottom;
        if ($text->blocks[$top]['kind'] === 'heading' && $isWhole && ($from === $to || !$came)) {
            $name = TextWords::quoted(self::text($text->blocks[$top]));
            $verb = $came ? 'ergänzt' : 'gestrichen';

            return ['heading' => null, 'isHeading' => false, 'words' => $top === $bottom ? "Überschrift $name $verb" : "$name mit dem Text darunter $verb"];
        }
        if ($text->blocks[$top]['kind'] === 'heading' && $top === $bottom) {
            // The other text has the same heading around the words before or after the change.
            $isBefore = ($in[$first - 1] ?? null) === $top;
            $old = $from < $to ? $wasIn[$from] : $wasIn[$isBefore ? $from - 1 : $from];
            $new = $came ? $top : $isIn[$isBefore ? $start - 1 : $start];

            return ['heading' => null, 'isHeading' => true, 'words' => TextWords::quoted(self::text($after->blocks[$new])) . ' statt ' . TextWords::quoted(self::text($this->blocks[$old]))];
        }
        $of = array_keys($isIn, $isIn[$came ? $start : max(0, $start - 1)] ?? null, true);

        return ['heading' => $text->headingAbove($top), 'isHeading' => false, 'words' => TextWords::phrase($old, $new, $hunk, $of === [] ? null : [$of[0], max($end, $of[count($of) - 1] + 1)])];
    }

    /**
     * What is other about words that stayed: bold, italic, a link, or what kind of block they stand in.
     *
     * @param list<Word> $was
     * @param list<Word> $is the same words
     * @param list<int> $wasIn
     * @param list<int> $isIn
     * @param \Closure(string): string $target
     * @return list<Said>
     */
    private function looks(self $after, array $was, array $is, array $wasIn, array $isIn, \Closure $target): array
    {
        /** @var list<array{string, list<string>, int}> $runs a sentence with a gap, the words for the gap, and their block */
        $runs = [];
        foreach ($is as $i => $word) {
            $before = $was[$i];
            [$old, $new] = [$this->blocks[$wasIn[$i]]['kind'], $after->blocks[$isIn[$i]]['kind']];
            $how = match (true) {
                $old !== $new => '%s ist jetzt ' . self::KINDS[$new],
                $word['href'] !== $before['href'] => match (true) {
                    $word['href'] === null => 'Link bei %s entfernt',
                    $before['href'] === null => '%s führt jetzt zu ' . strtr($target($word['href']), ['%' => '%%']),
                    default => 'Link bei %s führt jetzt zu ' . strtr($target($word['href']) . ' statt zu ' . $target($before['href']), ['%' => '%%']),
                },
                $word['bold'] !== $before['bold'] => $word['bold'] ? '%s ist jetzt fett' : '%s ist nicht mehr fett',
                $word['italic'] !== $before['italic'] => $word['italic'] ? '%s ist jetzt kursiv' : '%s ist nicht mehr kursiv',
                default => null,
            };
            $last = array_key_last($runs);
            if ($how !== null && $last !== null && $runs[$last][0] === $how && ($runs[$last][2] === $isIn[$i])) {
                $runs[$last][1][] = $word['text'];
            } elseif ($how !== null) {
                $runs[] = [$how, [$word['text']], $isIn[$i]];
            }
        }

        return array_map(static fn (array $run): array => ['heading' => $after->headingAbove($run[2]), 'isHeading' => false, 'words' => sprintf($run[0], TextWords::quoted(implode(' ', $run[1])))], $runs);
    }

    /** The nearest heading among the first $before blocks. */
    private function headingAbove(int $before): ?string
    {
        for ($i = $before - 1; $i >= 0; $i--) {
            if ($this->blocks[$i]['kind'] === 'heading' && $this->blocks[$i]['words'] !== []) {
                return self::text($this->blocks[$i]);
            }
        }

        return null;
    }

    /** @return array{list<Word>, list<int>} every word in one row, and the block of each */
    private function row(): array
    {
        [$row, $in] = [[], []];
        foreach ($this->blocks as $i => $block) {
            array_push($row, ...$block['words']);
            array_push($in, ...array_fill(0, count($block['words']), $i));
        }

        return [$row, $in];
    }

    /** @param Block $block */
    private static function text(array $block): string
    {
        return implode(' ', array_column($block['words'], 'text'));
    }

    /**
     * @param array<mixed> $nodes
     * @param 'item'|'paragraph' $kind what a paragraph here is to a person
     * @param list<Block> $blocks
     * @param array<string, array{\stdClass, int}> $embeds
     */
    private static function read(array $nodes, string $kind, array &$blocks, array &$embeds): void
    {
        foreach ($nodes as $node) {
            if (!$node instanceof \stdClass) {
                continue;
            }
            $type = $node->type ?? null;
            $content = is_array($node->content ?? null) ? $node->content : [];
            if ($type === 'embed') {
                $attrs = $node->attrs ?? null;
                if ($attrs instanceof \stdClass && is_string($attrs->id ?? null)) {
                    $embeds[$attrs->id] = [$attrs, count($blocks)];
                }
            } elseif ($type === 'heading' || $type === 'paragraph') {
                $blocks[] = ['kind' => $type === 'heading' ? 'heading' : $kind, 'words' => self::inline($content)];
            } else {
                self::read($content, $type === 'listItem' ? 'item' : $kind, $blocks, $embeds);
            }
        }
    }

    /**
     * @param array<mixed> $nodes
     * @return list<Word> a word that changes its look halfway looks as it starts
     */
    private static function inline(array $nodes): array
    {
        $words = [];
        $goesOn = false;
        foreach ($nodes as $node) {
            $text = $node instanceof \stdClass && is_string($node->text ?? null) ? $node->text : '';
            $look = ['bold' => false, 'italic' => false, 'href' => null];
            foreach ($node instanceof \stdClass && is_array($node->marks ?? null) ? $node->marks : [] as $mark) {
                $type = $mark instanceof \stdClass ? $mark->type ?? null : null;
                if ($type === 'bold' || $type === 'italic') {
                    $look[$type] = true;
                } elseif ($type === 'link' && ($mark->attrs ?? null) instanceof \stdClass && is_string($mark->attrs->href ?? null)) {
                    $look['href'] = $mark->attrs->href;
                }
            }
            foreach (TextWords::words($text) as $i => $word) {
                $last = array_key_last($words);
                if ($i === 0 && $goesOn && $last !== null && preg_match('/\A\s/u', $text) !== 1) {
                    $words[$last]['text'] .= $word;
                } else {
                    $words[] = ['text' => $word] + $look;
                }
            }
            $goesOn = $text === '' ? $goesOn : preg_match('/\s\z/u', $text) !== 1;
        }

        return $words;
    }
}
