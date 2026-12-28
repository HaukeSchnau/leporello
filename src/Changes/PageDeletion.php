<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\AtomicFiles;
use Leporello\Content\Ids;
use Leporello\Content\Page;
use Leporello\Content\Pages;
use Leporello\Render\UrlTree;
use Leporello\TestHooks;

/**
 * Deletes a Page at once, with the files the person ticked, as one Change set. Like taking it off the Website it is no
 * draft: the person was asked, and means now. The Page then lies in the trash (Trash), and what they had begun to
 * write on it beside the drafts they discarded, so that both come back. Their draft goes in one step with the Page:
 * when the Page stays, for whatever reason, so does the draft.
 *
 * @phpstan-import-type Answer from Publish
 */
final readonly class PageDeletion
{
    private AtomicFiles $files;

    /** @param string $content the Site's `content/` folder */
    public function __construct(private string $content, private Publish $publish, private EditingChangeSets $sets)
    {
        $this->files = new AtomicFiles("$content/.changes/tmp");
    }

    /**
     * @param list<string> $files media IDs
     * @return array{Answer|array{result: 'unknown'|'hasChildren'|'stays'}, ?string} what became of it, and the ID of the person's draft that went with the Page
     */
    public function __invoke(string $author, string $id, array $files): array
    {
        $draft = null;
        $answer = $this->publish->write(function () use ($author, $id, $files, &$draft): Together|array {
            $pages = new Pages($this->content, $this->files);
            $path = $pages->pathOf($id);
            if ($path === null) {
                return ['result' => 'unknown'];
            }
            if ($path === 'home' || $path === UrlTree::MISSING || $id === Page::SITE) {
                return ['result' => 'stays'];
            }
            if (array_filter($pages->paths(), static fn (string $other): bool => str_starts_with($other, "$path/")) !== []) {
                return ['result' => 'hasChildren'];
            }
            $library = $this->publish->media()->library([]);
            $changes = [new FieldChange($id, '$page', null, $pages->decoded($id), null), new FieldChange($id, '$path', null, $path, null)];
            foreach (array_filter(array_unique($files), $library->holds(...)) as $file) {
                $changes[] = new FieldChange($file, '$media', null, $library->decoded($file), null);
            }
            $set = ChangeSet::editing(Ids::newChangeSet(), ChangeSet::siteFormat("$this->content/.changes"), $author, TestHooks::now(), $this->sets->head(), $changes);
            $draft = $this->sets->own($author, $id);

            return new Together($set, put: $draft === null ? [] : [$draft->droppedByAuthor(TestHooks::now())], mayWait: false);
        });

        return [$answer, $answer['result'] === 'live' ? $draft?->id : null];
    }
}
