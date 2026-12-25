<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\AtomicFiles;
use Leporello\Content\Ids;
use Leporello\Content\Page;
use Leporello\Content\Pages;
use Leporello\TestHooks;

/**
 * The order an editor gives the Pages of one folder: each gets its place as its `sort`, from 1. It goes
 * live at once, as one Change set, because an order has no draft to review. The home Page is always first
 * (Pages::inOrder()), so it takes no place.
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
            $sorts = [];
            foreach ((new Pages($this->content, $files))->all() as $path => $page) {
                if ($path !== 'home' && dirname((string) $path) === ($under ?? '.')) {
                    $sorts[$page->id] = $page->sort;
                }
            }
            [$sent, $there] = [$ids, array_keys($sorts)];
            sort($sent);
            sort($there);
            if ($sent !== $there) {
                return ['result' => 'otherPages', 'pages' => array_keys($sorts)];
            }
            $changes = [];
            foreach ($ids as $i => $id) {
                if ($sorts[$id] !== $i + 1) {
                    $changes[] = new FieldChange($id, Page::SORT, null, $sorts[$id], $i + 1);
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
