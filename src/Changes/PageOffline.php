<?php

declare(strict_types=1);

namespace Leporello\Changes;

use Leporello\AtomicFiles;
use Leporello\Content\Ids;
use Leporello\Content\Page;
use Leporello\Content\Pages;
use Leporello\Schema\Site;
use Leporello\TestHooks;

/**
 * Takes a Page off the Website at once, as one Change set of its Status alone. It is no draft: the person means
 * now, and what they have begun to write on the Page goes on waiting.
 *
 * @phpstan-import-type Answer from Publish
 */
final readonly class PageOffline
{
    private AtomicFiles $files;

    /** @param string $content the Site's `content/` folder */
    public function __construct(private string $content, private Site $schema, private Publish $publish)
    {
        $this->files = new AtomicFiles("$content/.changes/tmp");
    }

    /** @return Answer|array{result: 'unchanged'|'unknown'} `unchanged` when the Page is offline already */
    public function __invoke(string $author, string $id): array
    {
        return $this->publish->write(function () use ($author, $id): ChangeSet|array {
            $pages = new Pages($this->content, $this->files);
            if ($pages->pathOf($id) === null) {
                return ['result' => 'unknown'];
            }
            $status = $pages->get($id)->status;
            if ($status === 'draft') {
                return ['result' => 'unchanged'];
            }
            $set = ChangeSet::editing(Ids::newChangeSet(), ChangeSet::siteFormat("$this->content/.changes"), $author, TestHooks::now(), $this->log()->head(), [new FieldChange($id, Page::STATUS, null, $status, 'draft')]);
            if ($this->publish->refusal($set) === null) {
                (new EditingChangeSets($this->content, $this->schema, $this->publish))->goesOffline($author, $id);
            }

            return $set;
        });
    }

    /** What the Page's Status was before it went offline, `listed` when the Change log doesn't know. */
    public function cameFrom(string $id): string
    {
        foreach ($this->log()->since(0) as [, , $changes]) {
            foreach ($changes as $change) {
                if ($change->page !== $id) {
                    continue;
                }
                if ($change->field === Page::STATUS && $change->after === 'draft' && is_string($change->before)) {
                    return $change->before;
                }
                if ($change->field === '$page' && $change->before === null) {
                    // It has been offline from its start.
                    return 'listed';
                }
            }
        }

        return 'listed';
    }

    private function log(): ChangeLog
    {
        return new ChangeLog("$this->content/.changes/log", $this->files);
    }
}
