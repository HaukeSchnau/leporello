<?php

declare(strict_types=1);

namespace Leporello\Http;

use Leporello\AtomicFiles;
use Leporello\Changes\ChangeLog;
use Leporello\Changes\EditingChangeSets;
use Leporello\Changes\History;
use Leporello\Changes\Publish;
use Leporello\Content\Ids;
use Leporello\Content\Page;
use Leporello\Content\Pages;
use Leporello\Search\Leftovers;
use Leporello\Search\TeamSearch;
use Leporello\SiteFiles;

/**
 * What the panel looks for in the text of Pages. PanelApi has checked the session.
 *
 *     GET search?q=…                       the Pages whose text holds the words, as the person has them: with their own
 *                                          drafts, and whether visitors find the Page or not. The panel searches titles,
 *                                          dates, files and the Site Fields itself.
 *     GET pages/<id>/leftovers?set=<ID>    where a value that this Publish replaced on the Page still stands (Leftovers)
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

    /** @return array{int, string, array<string, string>} `{left: [{said, places: [{page, field, lang?, text}]}]}`, without what the person's own drafts already put right */
    public function leftovers(Request $request, string $author, string $record): array
    {
        parse_str($request->query, $query);
        $set = $query['set'] ?? null;
        if (!is_string($set) || !Ids::isChangeSet($set)) {
            return PanelApi::json(400, ['error' => 'Dafür braucht es set, die ID der Veröffentlichung.']);
        }
        $schema = $this->site->schema();
        $files = new AtomicFiles("{$this->site->content}/.changes/tmp");
        $seq = (new ChangeLog("{$this->site->content}/.changes/log", $files))->seqOf($set);
        $history = new History($this->site, Publish::of($this->site, $schema));
        [$before, $after] = $seq === null ? [null, null] : [$history->page($record, $seq - 1), $history->page($record, $seq)];
        if ($before === null || $after === null) {
            // A Page this Publish created replaced nothing, and one that is gone has nothing to compare.
            return PanelApi::json(200, ['left' => []]);
        }
        $pages = function () use ($author, $files, $schema): array {
            $site = $schema->siteFields() === null || $this->site->access?->isWhole() === false ? [] : [(new Pages($this->site->content, $files))->get(Page::SITE)];

            return [...array_filter($this->pages($author, created: false), static fn (Page $page): bool => $page->status !== 'draft'), ...$site];
        };

        return PanelApi::json(200, ['left' => (new Leftovers($schema))($before[0], $after[0], $pages, $this->site->now()->format('Y-m-d'))]);
    }

    /** @return list<Page> what the menu holds before what a Template lists by a date, as wherever the panel searches */
    private function pages(string $author, bool $created = true): array
    {
        $schema = $this->site->schema();
        $publish = Publish::of($this->site, $schema);
        $sets = new EditingChangeSets($this->site->content, $schema, $publish);
        $drafts = $sets->drafts($author);
        $live = (new Pages($this->site->content, new AtomicFiles("{$this->site->content}/.changes/tmp")))->all($schema);
        $pages = array_values(array_map(static fn (Page $page): Page => isset($drafts[$page->id]) ? $publish->preview($page, $drafts[$page->id]->changes) : $page, $live));
        array_push($pages, ...($created ? array_column($sets->created($author), 1) : []));
        // What it finds is there to be opened.
        $pages = array_values(array_filter($pages, fn (Page $page): bool => $this->site->access?->mayCreate($page->template) !== false));
        usort($pages, static fn (Page $a, Page $b): int => ($schema->template($a->template)?->dateField() !== null) <=> ($schema->template($b->template)?->dateField() !== null));

        return $pages;
    }
}
