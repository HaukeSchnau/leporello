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
use Leporello\Render\Redirects;
use Leporello\Render\UrlState;
use Leporello\Render\UrlTree;
use Leporello\Schema\Site;
use Leporello\SiteFiles;

/**
 * What an account may change, decided here and nowhere else. An admin and an editor may change everything. An account
 * for the Areas may change the Pages of the Site's Areas, and every file in the library that no other Page has, online
 * or in someone's pending Change set. What visitors see, everyone may read; what isn't online, only who may change it.
 *
 * The library is everybody's to look at and to choose from: the web server gives each file in it to whoever has its
 * address, whichever Page shows it. A file that isn't there is known by who took it away or who sends it: a deleted one
 * is for whoever deleted it, and for the Areas when it went with a Page of theirs. One that waits for the rest of its
 * upload is for whoever sent it.
 *
 * It is asked twice. PanelApi asks before a route runs, by the Right the route carries (Routes). And whatever writes
 * asks again, under the Site lock: SiteFiles::actingAs() hands the Access to every Publish of that request, which
 * refuses to put anything online, and any draft, that covers() doesn't cover. What goes online at a planned time is asked
 * for whoever approved it (behind()), with what they may change by then.
 */
final class Access
{
    private readonly Site $schema;
    private readonly AtomicFiles $files;

    private ?Pages $pages = null;

    /** @var array<string, true>|null */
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

    /** What the person behind $author may change now, also when their account has ended, or null when no person did it, as for the CLI. */
    public static function behind(SiteFiles $site, string $author): ?self
    {
        $account = Accounts::of($site)->entryOf(People::of($site)->who($author)['id'] ?? '')?->account;

        return $account === null ? null : new self($site, $account);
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

    /** @return ?bool whether the account may change $record, a Page, the Site Fields or a media file; null for one that nobody knows */
    public function mayChange(string $record): ?bool
    {
        if ($this->isWhole()) {
            return true;
        }
        if (Ids::isMedia($record)) {
            return $this->mayChangeFile($record);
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

    /** Whether the account may look at the file and put it on its Pages: one in the library, or that it may change. One that nobody knows is for Publish to refuse. */
    public function mayUse(string $file): bool
    {
        return $this->isWhole() || $this->library()->holds($file) || $this->mayChangeFile($file) !== false;
    }

    /**
     * Whether the account may make every one of $changes: change what each is on, and use every file it names.
     *
     * @param list<FieldChange> $changes
     */
    public function covers(array $changes): bool
    {
        foreach ($this->isWhole() ? [] : $changes as $change) {
            // Nobody knows a new file yet.
            if (Ids::isMedia($change->page) ? $this->mayChangeFile($change->page) === false : !$this->isTheirs($change->page, $changes)) {
                return false;
            }
            foreach (array_filter(Mentions::in($change->after), Ids::isMedia(...)) as $file) {
                if (!$this->mayUse($file)) {
                    return false;
                }
            }
            if (in_array($change->field, ['$path', UrlTree::SLUG], true) && $this->holdsOthers($change->page)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The addresses that $changes give a Page and that another of no Area had before, here or before the Site ran on
     * Leporello. They count as taken for an account for the Areas: with a Page there, the old address no longer leads on.
     *
     * @param list<FieldChange> $changes
     * @return list<array{page: string, field: string, lang?: string, message: string}>
     */
    public function takenFrom(array $changes): array
    {
        // An entry's first Translation gives it an address in that language too.
        if ($this->isWhole() || array_filter($changes, static fn (FieldChange $change): bool => $change->lang !== null || in_array($change->field, ['$page', '$path'], true)) === []) {
            return [];
        }
        $now = UrlState::of($this->site->content, $this->schema);
        $after = $now->through($changes, true);
        $had = array_merge([], ...array_map(array_values(...), array_values($now->urls())));
        [$redirects, $before] = [Redirects::of($this->site), $this->site->oldAddresses()[0]];
        $taken = [];
        foreach ($after->urls() as $path => $byLang) {
            $page = (string) $after->id((string) $path);
            foreach (array_diff($byLang, $had) as $lang => $url) {
                $other = $redirects->pageOnceAt($url) ?? $before->at($url)['to'] ?? null;
                if ($other !== null && $other !== $page && !$this->isArea($this->templateOf(substr($other, 0, strlen($page))) ?? '')) {
                    $taken[] = [...$after->clash($page, $lang, $url, [$page]), 'message' => "its URL $url is one that $other had, and still leads on from there"];
                }
            }
        }

        return $taken;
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
        foreach ($this->sets()->pending() as $set) {
            $new = EditingChangeSets::newPage($set, $page);
            if ($new !== null) {
                return $new[1]->template;
            }
        }
        $history = new History($this->site, Publish::reading($this->site, $this->schema));
        $seq = $history->deleted()[$page] ?? null;

        return $seq === null ? null : $history->page($page, $seq - 1)[0]->template ?? null;
    }

    /** @return ?bool whether the account, one for the Areas, may change $file, null when nobody knows such a file */
    private function mayChangeFile(string $file): ?bool
    {
        if ($this->library()->holds($file)) {
            return !isset($this->elsewhere()[$file]);
        }
        $history = new History($this->site, Publish::reading($this->site, $this->schema));
        $deleted = $history->deleted()[$file] ?? null;
        $set = $deleted === null ? $this->sentWith($file) : $history->set($deleted);
        if ($set === null) {
            return $deleted === null ? null : false;
        }
        // Those of the Pages it was on, since somebody may delete several files with one press.
        $pages = array_filter($set->changes, static fn (FieldChange $change): bool => !Ids::isMedia($change->page) && in_array($file, Mentions::in($change->before), true));

        // Who wrote it and who put it online, which is somebody else for a Proposal.
        $people = array_map(fn (string $author): ?string => People::of($this->site)->who($author)['id'], [$set->author, $set->answersFor()]);

        return in_array($this->account->id, $people, true)
            || ($pages !== [] && array_filter($pages, fn (FieldChange $change): bool => !$this->isTheirs($change->page, $set->changes)) === []);
    }

    /** The Change set in which $file waits for the rest of its upload. */
    private function sentWith(string $file): ?ChangeSet
    {
        foreach ($this->sets()->pending() as $set) {
            foreach ($set->reverts() === null ? $set->changes : [] as $change) {
                if ($change->page === $file && $change->field === '$media' && $change->before === null) {
                    return $set;
                }
            }
        }

        return null;
    }

    /**
     * The files that a Page of no Area has, or that someone's pending Change set, or the end of a planned change, puts on one.
     *
     * @return array<string, true> by ID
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
            $elsewhere += $this->isArea($page->template) ? [] : array_fill_keys(array_keys(Uses::inPage($page)), true);
        }
        foreach ($this->sets()->needs() as [$file, $change, $set]) {
            if (!Ids::isMedia($change->page) && !$this->isTheirs($change->page, $set->changes)) {
                $elsewhere[$file] = true;
            }
        }

        return $this->elsewhere = $elsewhere;
    }

    private function library(): Library
    {
        return Library::of($this->site);
    }

    private function sets(): EditingChangeSets
    {
        return new EditingChangeSets($this->site->content, $this->schema, Publish::reading($this->site, $this->schema));
    }

    private function pages(): Pages
    {
        return $this->pages ??= new Pages($this->site->content, $this->files);
    }
}
