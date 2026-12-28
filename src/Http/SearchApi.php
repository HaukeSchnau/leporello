<?php

declare(strict_types=1);

namespace Leporello\Http;

use Leporello\AtomicFiles;
use Leporello\Changes\EditingChangeSets;
use Leporello\Changes\Publish;
use Leporello\Content\Page;
use Leporello\Content\Pages;
use Leporello\Search\TeamSearch;
use Leporello\SiteFiles;

/**
 * `GET search?q=…`: the Pages whose text holds the words, as the person has them: with their own drafts, and
 * whether visitors find the Page or not. PanelApi has checked the session. The panel searches titles, dates, files and
 * the Site Fields itself.
 */
final readonly class SearchApi
{
    /** More than anyone types; a pasted page would only cost time. */
    private const int LONGEST = 200;

    public function __construct(private SiteFiles $site) {}

    /** @return array{int, string, array<string, string>} */
    public function find(Request $request, string $author): array
    {
        parse_str($request->query, $query);
        $words = $query['q'] ?? null;
        if (!is_string($words) || !mb_check_encoding($words, 'UTF-8') || mb_strlen($words, 'UTF-8') > self::LONGEST) {
            return PanelApi::json(400, ['error' => 'Die Suche braucht q, die Wörter, mit höchstens ' . self::LONGEST . ' Zeichen.']);
        }

        return PanelApi::json(200, (new TeamSearch($this->site->schema()))($words, $this->pages($author)));
    }

    /** @return list<Page> what the menu holds before what a Template lists by a date, as wherever the panel searches */
    private function pages(string $author): array
    {
        $schema = $this->site->schema();
        $publish = Publish::of($this->site, $schema);
        $sets = new EditingChangeSets($this->site->content, $schema, $publish);
        $drafts = $sets->drafts($author);
        $live = (new Pages($this->site->content, new AtomicFiles("{$this->site->content}/.changes/tmp")))->all($schema);
        $pages = array_values(array_map(static fn (Page $page): Page => isset($drafts[$page->id]) ? $publish->preview($page, $drafts[$page->id]->changes) : $page, $live));
        array_push($pages, ...array_column($sets->created($author), 1));
        usort($pages, static fn (Page $a, Page $b): int => ($schema->template($a->template)?->dateField() !== null) <=> ($schema->template($b->template)?->dateField() !== null));

        return $pages;
    }
}
