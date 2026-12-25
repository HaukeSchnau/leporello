<?php

declare(strict_types=1);

namespace Leporello\Mcp;

use Leporello\Content\Ids;
use Leporello\ContentError;
use Leporello\Media\Library;
use Leporello\Render\UrlTree;
use Leporello\Search\PageText;
use Leporello\Search\Query;
use Leporello\Search\SearchIndex;
use Leporello\Search\Tokens;
use Leporello\SiteFiles;
use Leporello\Users\AssistantToken;

/**
 * `search_content`: the Site's search, in every language at once. Each language's index finds the
 * Pages as a visitor's search does, best first; then the Page's text, read Field by Field, says
 * which Fields hold the words the query matched. A hit is one Field of one Page in one language,
 * with the text around the first match.
 *
 * A PDF, a sound file or a film the index holds comes back the same way, as the media file a Field
 * change addresses: its `md_` ID as `page`, and `title` or `caption` as `field`, or `$text` for the text
 * read from a PDF, which is no Field. Its `url` is the file's.
 *
 * The index holds what a visitor's search finds, so drafts are not found, and unlisted Pages only where their Template says so.
 */
final readonly class SearchContent implements Tool
{
    /** The most hits one call returns. `total` counts them all. */
    private const int MAX_HITS = 20;
    /** The most characters of a snippet, without its ellipses. */
    private const int SNIPPET = 160;
    /** How many characters before the match a snippet starts at most. */
    private const int BEFORE = 60;

    public function __construct(private SiteFiles $site) {}

    public function definition(): array
    {
        $string = ['type' => 'string'];

        return [
            'name' => 'search_content',
            'title' => 'Search the content',
            'description' => 'Searches the published pages in every language, as the site\'s own search does: German and English word forms, ß and ae, oe, ue spellings, '
                . 'every word must match, and a word that is nowhere finds nothing. Each hit is one field of a page in one language, best pages first, '
                . 'with the field\'s path for get_page and propose_change and the text around the match. Drafts are not searched, and unlisted pages only where their template says so. '
                . 'A PDF, a sound file or a film a page holds or links is a hit too: its page is the file\'s md_ ID and its field is title, caption or $text, the text read from a PDF.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => ['query' => ['type' => 'string', 'description' => 'The words to search for, such as Brotbackkurs Sauerteig']],
                'required' => ['query'],
                'additionalProperties' => false,
            ],
            'outputSchema' => JsonSchema::object([
                'query' => $string,
                'total' => ['type' => 'integer'],
                'hits' => ['type' => 'array', 'items' => JsonSchema::object([
                    'page' => $string,
                    'title' => $string,
                    'url' => $string,
                    'lang' => $string,
                    'field' => $string,
                    'snippet' => $string,
                ])],
            ]),
            'annotations' => ['readOnlyHint' => true, 'openWorldHint' => false],
        ];
    }

    public function call(\stdClass $arguments, AssistantToken $caller): array
    {
        $unknown = array_diff(array_keys(get_object_vars($arguments)), ['query']);
        if ($unknown !== []) {
            throw new ToolError('search_content takes only query, not ' . implode(', ', $unknown) . '. It searches every language.');
        }
        $query = $arguments->query ?? null;
        if (!is_string($query) || trim($query) === '') {
            throw new ToolError('query is the words to search for.');
        }

        $schema = $this->site->schema();
        $source = $schema->sourceLanguage();
        $languages = [$source, ...$schema->translationLanguages()];
        $folder = dirname($this->site->content) . '/' . SearchIndex::FOLDER;
        $found = [];
        foreach ($languages as $order => $lang) {
            try {
                $result = (new Query("$folder/$lang", $lang))($query);
            } catch (ContentError $e) {
                throw new ToolError("Nothing can be searched: {$e->getMessage()}");
            }
            foreach ($result['hits'] as $hit) {
                $found[] = [$hit, $lang, $order, $result['terms']];
            }
        }
        // The best Pages first, whatever their language; of equal ones, the source language first.
        usort($found, static fn (array $a, array $b) => [$b[0]['score'], $a[2]] <=> [$a[0]['score'], $b[2]]);

        $tree = UrlTree::of($this->site);
        $library = Library::of($this->site);
        $dump = json_decode(json_encode($schema->toDump(), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        $text = new PageText(is_array($dump) ? $dump : []);
        $hits = [];
        foreach ($found as [$hit, $lang, , $terms]) {
            $translation = $lang === $source ? null : $lang;
            $page = $tree->page($hit['url'])[0] ?? null;
            $file = $page === null && preg_match('~\A/media/([^/]+)/~', $hit['url'], $media) === 1 && Ids::isMedia($media[1]) ? $library->get($media[1]) : null;
            [$id, $fields] = match (true) {
                $page !== null => [$page->id, $text->fields($page, $translation)],
                $file !== null => [$file->id, PageText::file($file, $translation, $library->text($file->id))],
                default => ['', []],
            };
            foreach ($fields as $field => $value) {
                $value = trim((string) preg_replace('/\s+/u', ' ', $value));
                $match = Tokens::find($value, $lang, $terms);
                if ($match !== null) {
                    $hits[] = [
                        'page' => $id,
                        'title' => $hit['title'],
                        'url' => $tree->origin . $hit['url'],
                        'lang' => $lang,
                        'field' => $field,
                        'snippet' => self::snippet($value, ...$match),
                    ];
                }
            }
        }

        return ['query' => $query, 'total' => count($hits), 'hits' => array_slice($hits, 0, self::MAX_HITS)];
    }

    /** The text around the match at $offset, cut at spaces, with an ellipsis where text is left out. */
    private static function snippet(string $text, int $offset, int $length): string
    {
        $all = mb_strlen($text, 'UTF-8');
        if ($all <= self::SNIPPET) {
            return $text;
        }
        $start = max(0, $offset - self::BEFORE);
        $space = $start === 0 ? false : mb_strpos($text, ' ', $start, 'UTF-8');
        if ($space !== false && $space < $offset) {
            $start = $space + 1;
        }
        $end = min($all, $start + self::SNIPPET);
        $space = $end === $all ? false : mb_strrpos(mb_substr($text, 0, $end + 1, 'UTF-8'), ' ', 0, 'UTF-8');
        if ($space !== false && $space >= $offset + $length) {
            $end = $space;
        }

        return ($start > 0 ? '…' : '') . trim(mb_substr($text, $start, $end - $start, 'UTF-8')) . ($end < $all ? '…' : '');
    }
}
