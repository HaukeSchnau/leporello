<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\AtomicFiles;
use Leporello\Content\Ids;
use Leporello\Content\Page;
use Leporello\Content\Pages;
use Leporello\TestHooks;

/**
 * The order an editor gives the Pages of one folder. As many from the start as it takes get their place as
 * their `sort`, from 1; the rest follow by folder name without one, so moving a Page up a long folder writes
 * a few files. It goes live at once, as one Change set, because an order has no draft to review. The home
 * Page is always first (Pages::inOrder()), so it takes no place.
 *
 * @phpstan-import-type Answer from Publish
 */
final readonly class PageOrder
{
    /** @param string $content the Site's `content/` folder */
    public function __construct(private string $content, private Publish $publish) {}

    /**
     * @param ?string $under the folder in `content/`, null for the top
     * @param list<string> $ids every Page of the folder, in its new order
     * @return Answer|array{result: 'unchanged'}|array{result: 'otherPages', pages: list<string>} `otherPages` when the folder's Pages are not $ids, with those there are, in order
     */
    public function __invoke(string $author, ?string $under, array $ids): array
    {
        return $this->publish->write(function () use ($author, $under, $ids): ChangeSet|array {
            $files = new AtomicFiles("$this->content/.changes/tmp");
            $sorts = $paths = [];
            foreach ((new Pages($this->content, $files))->all() as $path => $page) {
                if ($path !== 'home' && dirname((string) $path) === ($under ?? '.')) {
                    $sorts[$page->id] = $page->sort;
                    $paths[$page->id] = (string) $path;
                }
            }
            [$sent, $there] = [$ids, array_keys($sorts)];
            sort($sent);
            sort($there);
            if ($sent !== $there) {
                return ['result' => 'otherPages', 'pages' => array_keys($sorts)];
            }
            // How many Pages need a place: behind them, the folder names already give the order.
            $placed = max(0, count($ids) - 1);
            while ($placed > 0 && strcmp($paths[$ids[$placed - 1]], $paths[$ids[$placed]]) < 0) {
                $placed--;
            }
            $changes = [];
            foreach ($ids as $i => $id) {
                $sort = $i < $placed ? $i + 1 : null;
                if ($sorts[$id] !== $sort) {
                    $changes[] = new FieldChange($id, Page::SORT, null, $sorts[$id], $sort);
                }
            }
            if ($changes === []) {
                return ['result' => 'unchanged'];
            }
            $head = (new ChangeLog("$this->content/.changes/log", $files))->head();

            return ChangeSet::editing(Ids::newChangeSet(), ChangeSet::siteFormat("$this->content/.changes"), $author, TestHooks::now(), $head, $changes);
        });
    }
}
