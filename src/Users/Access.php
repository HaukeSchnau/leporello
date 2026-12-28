<?php

declare(strict_types=1);

namespace Leporello\Users;

use Leporello\AtomicFiles;
use Leporello\Changes\ChangeLog;
use Leporello\Changes\ChangeSet;
use Leporello\Changes\EditingChangeSets;
use Leporello\Changes\FieldChange;
use Leporello\Changes\History;
use Leporello\Changes\Mentions;
use Leporello\Changes\Publish;
use Leporello\Content\Ids;
use Leporello\Content\Page;
use Leporello\Content\Pages;
use Leporello\ContentError;
use Leporello\Media\Library;
use Leporello\Media\Uses;
use Leporello\Render\UrlTree;
use Leporello\Schema\Site;
use Leporello\SiteFiles;

/**
 * What an account may change, decided here and nowhere else. An admin and an editor may change everything. An account
 * for the Areas may change the Pages of the Site's Areas, and every media file that no other Page uses, online or in
 * someone's pending Change set. What visitors see, everyone may read; what isn't online, only who may change it.
 *
 * It is asked twice. PanelApi asks before a route runs, by the Right the route carries (Routes). And whatever writes
 * asks again, under the Site lock: SiteFiles::actingAs() hands the Access to every Publish of that request, which
 * refuses to put anything online, and any draft, that covers() doesn't cover.
 */
final class Access
{
    private readonly Site $schema;
    private readonly AtomicFiles $files;

    private ?Pages $pages = null;

    /** @var array<string, bool>|null */
    private ?array $elsewhere = null;

    private function __construct(private readonly SiteFiles $site, private readonly Account $account)
    {
        $this->schema = $site->schema();
        $this->files = new AtomicFiles("$site->content/.changes/tmp");
    }

    public static function of(SiteFiles $site, Account $account): self
    {
        return new self($site, $account);
    }

    /** Whether the account may change the whole Site. */
    public function isWhole(): bool
    {
        return $this->account->role !== 'areas';
    }

    public function isAdmin(): bool
    {
        return $this->account->role === 'admin';
    }

    public function isOwn(string $account): bool
    {
        return $this->account->id === $account;
    }

    /** @return ?bool whether the account may change $record, a Page, the Site Fields or a media file; null for a Page nobody knows */
    public function mayChange(string $record): ?bool
    {
        if ($this->isWhole()) {
            return true;
        }
        if (Ids::isMedia($record)) {
            return !isset($this->elsewhere()[$record]);
        }
        $template = $this->templateOf($record);

        return $template === null ? null : $this->isArea($template);
    }

    /** @return ?bool whether the account may change everything the Change set $id changes; null when there is none */
    public function mayChangeSet(string $id): ?bool
    {
        if ($this->isWhole()) {
            return true;
        }
        $json = Ids::isChangeSet($id) ? @file_get_contents("{$this->site->content}/.changes/pending/$id.json") : false;
        $log = new ChangeLog("{$this->site->content}/.changes/log", $this->files);
        try {
            $seq = $json === false && Ids::isChangeSet($id) ? $log->seqOf($id) : null;
            $set = $json === false ? ($seq === null ? null : $log->changeSet($seq)) : ChangeSet::fromJson($json, "pending/$id.json", $this->schema->sourceLanguage());
        } catch (ContentError) {
            return null;
        }

        return $set === null ? null : $this->covers($set->changes);
    }

    public function mayCreate(string $template): bool
    {
        return $this->isWhole() || $this->isArea($template);
    }

    /** Whether the account may read $page: one that is online, or that it may change. */
    public function mayRead(Page $page): bool
    {
        return $this->isWhole() || $page->status !== 'draft' || $this->isArea($page->template);
    }

    /** Whether the account may choose the file from the library: one it may change, or that visitors see somewhere. */
    public function mayUse(string $file): bool
    {
        return $this->isWhole() || ($this->elsewhere()[$file] ?? true);
    }

    /**
     * Whether the account may make every one of $changes.
     *
     * @param list<FieldChange> $changes
     */
    public function covers(array $changes): bool
    {
        foreach ($this->isWhole() ? [] : $changes as $change) {
            if ($change->field === '$media' && $change->before === null) {
                // A new file, or a deleted one that comes back, is on no Page yet.
                continue;
            }
            if (Ids::isMedia($change->page) ? isset($this->elsewhere()[$change->page]) : !$this->isTheirs($change->page, $changes)) {
                return false;
            }
            if (in_array($change->field, ['$path', UrlTree::SLUG], true) && $this->holdsOthers($change->page)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Stops whatever is about to write $changes unless the account may make them. Call it under the Site lock.
     *
     * @param list<FieldChange> $changes
     * @throws NotYours
     */
    public function demand(array $changes): void
    {
        // Someone may have published since this request began.
        $this->elsewhere = $this->pages = null;
        if (!$this->covers($changes)) {
            throw new NotYours("The account {$this->account->id} may not change everything this changes.");
        }
    }

    /** @return list<string> who may change the whole Site, by name, whoever looks after the content before whoever looks after the accounts */
    public static function whoMay(SiteFiles $site): array
    {
        $may = array_filter(Accounts::of($site)->list(), static fn (AccountEntry $entry): bool => $entry->status === 'active' && $entry->account->role !== 'areas');
        usort($may, static fn (AccountEntry $a, AccountEntry $b): int => $b->account->role <=> $a->account->role);

        return array_map(static fn (AccountEntry $entry): string => $entry->account->displayName(), $may);
    }

    private function isArea(string $template): bool
    {
        return $this->schema->template($template)?->isArea() === true;
    }

    /**
     * Whether $page is of an Area, live and as $changes create or delete it.
     *
     * @param list<FieldChange> $changes
     */
    private function isTheirs(string $page, array $changes): bool
    {
        $templates = [];
        foreach ($changes as $change) {
            foreach ($change->page === $page && $change->field === '$page' ? [$change->before, $change->after] : [] as $whole) {
                if ($whole !== null) {
                    $templates[] = Page::fromDecoded($whole, "$page \$page")->template;
                }
            }
        }
        $pages = $this->pages();
        if ($pages->pathOf($page) !== null) {
            $templates[] = $pages->get($page)->template;
        }

        return $templates !== [] && array_filter($templates, fn (string $template): bool => !$this->isArea($template)) === [];
    }

    /** Whether a Page of no Area lies below $page, whose address follows its own. */
    private function holdsOthers(string $page): bool
    {
        $pages = $this->pages();
        $path = $pages->pathOf($page);
        foreach ($path === null ? [] : $pages->paths() as $id => $below) {
            if (str_starts_with($below, "$path/") && !$this->isArea($pages->get($id)->template)) {
                return true;
            }
        }

        return false;
    }

    /** The Template of a Page that is live, that someone's draft creates, or that is deleted. */
    private function templateOf(string $page): ?string
    {
        $pages = $this->pages();
        if ($pages->pathOf($page) !== null) {
            return $pages->get($page)->template;
        }
        foreach ($this->pending() as $set) {
            $new = EditingChangeSets::newPage($set, $page);
            if ($new !== null) {
                return $new[1]->template;
            }
        }
        $history = new History($this->site, Publish::reading($this->site, $this->schema));
        $seq = $history->deleted()[$page] ?? null;

        return $seq === null ? null : $history->page($page, $seq - 1)[0]->template ?? null;
    }

    /**
     * The files that belong to more than the Areas: a Page of no Area uses them, or someone's pending Change set puts
     * them on one.
     *
     * @return array<string, bool> by ID, whether visitors see the file on such a Page
     */
    private function elsewhere(): array
    {
        if ($this->elsewhere !== null) {
            return $this->elsewhere;
        }
        $elsewhere = [];
        $pages = $this->pages();
        foreach (array_keys($pages->paths()) as $id) {
            $page = $pages->get($id);
            foreach ($this->isArea($page->template) ? [] : array_keys(Uses::inPage($page)) as $file) {
                $elsewhere[$file] = ($elsewhere[$file] ?? false) || $page->status !== 'draft';
            }
        }
        foreach ($this->pending() as $set) {
            foreach ($set->status === 'rejected' ? [] : $set->changes as $change) {
                if (!Ids::isMedia($change->page) && !$this->isTheirs($change->page, $set->changes)) {
                    foreach (array_filter(Mentions::in($change->after), Ids::isMedia(...)) as $file) {
                        $elsewhere[$file] ??= false;
                    }
                }
            }
        }

        return $this->elsewhere = $elsewhere;
    }

    /** @return \Generator<ChangeSet> */
    private function pending(): \Generator
    {
        return (new EditingChangeSets($this->site->content, $this->schema, Publish::reading($this->site, $this->schema)))->pending();
    }

    private function pages(): Pages
    {
        return $this->pages ??= new Pages($this->site->content, $this->files);
    }
}
