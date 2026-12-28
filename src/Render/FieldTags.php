<?php

declare(strict_types=1);

namespace Leporello\Render;

/**
 * Tags each element of a rendered Page that shows a Field's value with that Field's path, in
 * `data-leporello-field`. Only the panel's preview renders with one, so visitors, the HTML cache,
 * an Export and a preview link never see a tag.
 *
 * A value can't write the tag itself: the template prints it into an element or an attribute, and the
 * value doesn't know which. So it prints markers around itself, and `apply()` reads them once the
 * whole Page is there. A marker is made of Unicode noncharacters, which survive what a template does
 * to a string. Every marker goes, and it leaves a tag only where an element shows the value as it is.
 *
 * It also notes each text a template reads, whatever becomes of it, with where it is stored. The Page
 * carries them as data, so the panel finds the Field behind a text the template altered, and the Page or
 * the file behind one from elsewhere (panel/src/Origin.ts). The values of other Pages get no markers:
 * a template sorts, groups and measures those, and a marker would count.
 */
final class FieldTags
{
    // U+FDE0, the value's index with U+FDD0 to U+FDD9 as its digits, U+FDE1; and U+FDE2 in place of U+FDE0 after the value.
    private const string MARKER = '\xEF\xB7([\xA0\xA2])((?:\xEF\xB7[\x90-\x99])++)\xEF\xB7\xA1';
    private const string NONCHARACTER = '/\xEF\xB7[\x90-\xAF]/';

    // A marker, or markup that is no text: a comment, an element whose content is text alone, or a tag.
    private const string TOKEN = '~' . self::MARKER
        . '|<!--.*?-->'
        . '|<(?:script|style|title|textarea|template)\b.*?</(?:script|style|title|textarea|template)\s*+>'
        . '|<(/?+)([a-zA-Z][^\s/>]*+)(?:[^"\'>]++|"[^"]*+"|\'[^\']*+\')*+>~is';

    /** @var list<array{string, string, bool}> each marked value's Field path, its HTML, and whether it is made of blocks */
    private array $values = [];

    /** @var array<string, array<array-key, true>> the texts read from each Field, by its path */
    private array $read = [];

    /**
     * @param string $prefix goes before each Field path
     * @param ?self $into the tags of the whole render, when these are for some of its values
     * @param bool $marks whether what shows a value gets a tag, or the values are only noted
     */
    public function __construct(private readonly string $prefix = '', private readonly ?self $into = null, public readonly bool $marks = true) {}

    /** These tags for the Site Fields on a Page: their paths start with `$site/`, which no Field of the Page does. */
    public function forSite(): self
    {
        return new self('$site/', $this);
    }

    /** What only notes the values of another Page or of a file: their paths start with its ID. Those of the record itself start with nothing. */
    public function noting(string $record = ''): self
    {
        return new self($record === '' ? '' : "$record/", $this, false);
    }

    /** Notes a text a template read from a Field, as plain text. */
    public function note(string $field, string $text): void
    {
        if ($this->into !== null) {
            $this->into->note($this->prefix . $field, $text);
        } elseif (trim($text) !== '') {
            $this->read[$field][$text] = true;
        }
    }

    /**
     * $html, what a Field's value prints, between its markers. An empty value stays '', so a
     * template that compares it still sees that.
     *
     * @param bool $blocks whether it holds elements such as paragraphs, as rich text does
     */
    public function mark(string $field, string $html, bool $blocks = false): string
    {
        if ($html === '' || !$this->marks) {
            return $html;
        }
        if ($this->into !== null) {
            return $this->into->mark($this->prefix . $field, $html, $blocks);
        }
        $this->values[] = [$field, $html, $blocks];
        $index = '';
        foreach (str_split((string) (count($this->values) - 1)) as $digit) {
            $index .= "\xEF\xB7" . chr(0x90 + (int) $digit);
        }

        return "\xEF\xB7\xA0$index\xEF\xB7\xA1$html\xEF\xB7\xA2$index\xEF\xB7\xA1";
    }

    /** An Embed's HTML between comments that name it, since its template may print any number of elements. */
    public function embed(string $id, string $html): string
    {
        return $this->marks ? "<!--leporello:$id-->$html<!--/leporello:$id-->" : $html;
    }

    /**
     * The Page's $html with its markers turned into tags. An element that shows one value and
     * nothing else gets the tag; a value beside other content gets an element of its own. An image is
     * an element already.
     */
    public function apply(string $html): string
    {
        preg_match_all(self::TOKEN, $html, $tokens, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);
        $opened = [];
        /** @var array<int, string> $inserts what to insert into $html, by offset */
        $inserts = [];
        foreach ($tokens as $at => $token) {
            if ($token[2][0] === null) {
                continue;
            }
            $index = (int) implode('', array_map(static fn (string $digit): string => (string) (ord($digit[2]) - 0x90), str_split($token[2][0], 3)));
            if ($token[1][0] === "\xA0") {
                $opened[$index] = $at;
                continue;
            }
            $open = $opened[$index] ?? null;
            if ($open === null || !isset($this->values[$index])) {
                continue;
            }
            unset($opened[$index]);
            [$field, $value, $blocks] = $this->values[$index];
            $from = $tokens[$open][0][1] + strlen((string) $tokens[$open][0][0]);
            if (!self::same($value, substr($html, $from, $token[0][1] - $from))) {
                continue;
            }
            $tag = sprintf(' data-leporello-field="%s"', htmlspecialchars($field, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8'));
            if (str_starts_with($value, '<picture ')) {
                // On the <img>, since the <picture> may make no box to outline or scroll to.
                $inserts[$from + (int) strpos($value, '<img') + strlen('<img')] = $tag;
                continue;
            }
            $holder = self::holder($html, $tokens, $open, $at);
            if ($holder !== null && !isset($inserts[$holder])) {
                $inserts[$holder] = $tag;
                continue;
            }
            [$name, $style] = $blocks ? ['div', ' style="display:contents"'] : ['span', ''];
            $inserts[$tokens[$open][0][1]] = "<$name$tag$style>";
            $inserts[$token[0][1]] = "</$name>";
        }
        krsort($inserts);
        foreach ($inserts as $offset => $insert) {
            $html = substr_replace($html, $insert, $offset, 0);
        }

        return $this->withTexts(preg_replace(self::NONCHARACTER, '', $html) ?? '');
    }

    /** The Page with every text its templates read, `[[<path>, <text>], …]`, as data in the head, where no rule of the Site's reaches it. */
    private function withTexts(string $html): string
    {
        $texts = [];
        foreach ($this->read as $field => $read) {
            foreach (array_keys($read) as $text) {
                $texts[] = [(string) $field, (string) $text];
            }
        }
        $data = '<script type="application/json" data-leporello-texts>' . json_encode($texts, JSON_HEX_TAG | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . '</script>';
        $head = stripos($html, '</head>');

        return $head === false ? $html . $data : substr($html, 0, $head) . $data . substr($html, $head);
    }

    /** Whether a template printed the value as it is, or only broke its lines with `nl2br`. */
    private static function same(string $value, string $shown): bool
    {
        return $shown === $value || preg_replace('~<br\s*/?>~', '', $shown) === $value;
    }

    /**
     * Where the start tag of the element that holds the tokens $open to $close and nothing else
     * takes one more attribute, or null when there is no such element.
     *
     * @param list<array<array{?string, int}>> $tokens
     */
    private static function holder(string $html, array $tokens, int $open, int $close): ?int
    {
        $start = $tokens[$open - 1] ?? null;
        $end = $tokens[$close + 1] ?? null;
        if ($start === null || $end === null || ($start[3][0] ?? null) !== '' || ($end[3][0] ?? null) !== '/' || strcasecmp((string) $start[4][0], (string) $end[4][0]) !== 0) {
            return null;
        }
        $after = $start[0][1] + strlen((string) $start[0][0]);
        $before = $tokens[$close][0][1] + strlen((string) $tokens[$close][0][0]);
        $beside = substr($html, $after, $tokens[$open][0][1] - $after) . substr($html, $before, $end[0][1] - $before);

        return trim($beside) === '' ? $after - 1 : null;
    }
}
