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
 * for the Areas may change the Pages of the Site's Areas and the files that are known to belong to them. What visitors
 * see, everyone may read and use; what isn't online, only who may change it.
 *
 * A file belongs to the Areas while one of their Pages has it, online or in a pending Change set, and no other Page does.
 * One that no Page has belongs where it was last (History::lastPlaces()), whether it lies in the library or in the
 * trash, and to everybody when it was nowhere yet. One that waits for the rest of its upload belongs to who sent it.
 * Whatever nothing is known of is somebody else's.
 *
 * It is asked twice. PanelApi asks before a route runs, by the Right the route carries (Routes). And whatever writes
 * asks again, under the Site lock: SiteFiles::actingAs() hands the Access to every Publish of that request, which
 * refuses to put anything online, and any draft, that covers() doesn't cover. What goes online at a planned time is asked
 * for whoever approved it (behind()), with what they may change by then.
 *
 * @phpstan-type Places array{areas: array<string, true>, elsewhere: array<string, bool>, sentBy: array<string, string>}
 */
final class Access
{
    private readonly Site $schema;
    private readonly AtomicFiles $files;

    private ?Pages $pages = null;
    private ?History $history = null;

    /** @var array<string, ?string> by Page */
    private array $templates = [];

    /** @var Places|null */
    private ?array $places = null;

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
            return $this->isOfTheAreas($record);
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

    /**
     * Whether the account may read the file as it is now and put it on its Pages: one that visitors see somewhere, that
     * a Page of the Areas has already, or that the account may change. One that nobody knows is for Publish to refuse.
     */
    public function mayUse(string $file): bool
    {
        return $this->isWhole() || ($this->places()['elsewhere'][$file] ?? false) || isset($this->places()['areas'][$file]) || $this->isOfTheAreas($file) !== false;
    }

    /**
     * Whether the account may make every one of $changes: change what each is on, and use every file it names. What a
     * change says was there before proves nothing, since whoever sends it wrote that too.
     *
     * @param list<FieldChange> $changes
     */
    public function covers(array $changes): bool
    {
        foreach ($this->isWhole() ? [] : $changes as $change) {
            if (Ids::isMedia($change->page) ? $this->isOfTheAreas($change->page) === false : !$this->isTheirs($change->page, $changes)) {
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
        $this->places = $this->pages = $this->history = null;
        $this->templates = [];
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
        if (!array_key_exists($page, $this->templates)) {
            $this->templates[$page] = $this->lookUpTemplateOf($page);
        }

        return $this->templates[$page];
    }

    private function lookUpTemplateOf(string $page): ?string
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
        $seq = $this->history()->deleted()[$page] ?? null;

        return $seq === null ? null : $this->history()->page($page, $seq - 1)[0]->template ?? null;
    }

    /** @return ?bool whether $file is known to belong to the Areas alone, null when nobody knows such a file */
    private function isOfTheAreas(string $file): ?bool
    {
        ['areas' => $areas, 'elsewhere' => $elsewhere, 'sentBy' => $sentBy] = $this->places();
        if (isset($elsewhere[$file]) || isset($areas[$file])) {
            return !isset($elsewhere[$file]);
        }
        if (isset($sentBy[$file])) {
            return People::of($this->site)->who($sentBy[$file])['id'] === $this->account->id;
        }
        $last = $this->history()->lastPlaces($file);
        if ($last === null) {
            return Library::of($this->site)->holds($file) || $this->history()->of($file) !== [] ? false : null;
        }

        return array_filter($last, fn (string $page): bool => !$this->isArea($this->templateOf($page) ?? '')) === [];
    }

    /**
     * Where the files are that a Page has, live or by what someone's pending Change set or the end of a planned change
     * does: on Pages of the Areas, and elsewhere, with whether visitors see them there. And who sent those that wait for
     * the rest of their upload.
     *
     * @return Places by media ID
     */
    private function places(): array
    {
        if ($this->places !== null) {
            return $this->places;
        }
        $areas = $elsewhere = $sentBy = $sets = [];
        $pages = $this->pages();
        foreach (array_keys($pages->paths()) as $id) {
            $page = $pages->get($id);
            $uses = Uses::inPage($page);
            if ($this->isArea($page->template)) {
                $areas += array_fill_keys(array_keys($uses), true);
                continue;
            }
            $elsewhere += array_fill_keys(array_keys($uses), false);
            foreach ($page->status === 'draft' ? [] : Uses::seen($uses, $page, $this->schema) as $file) {
                $elsewhere[$file] = true;
            }
        }
        foreach ($this->sets()->needs(discarded: true) as [$file, $change, $set]) {
            if (!Ids::isMedia($change->page)) {
                array_push($sets, ...($set->status === 'rejected' ? [] : [[$file, $set]]));
                if (!$this->isTheirs($change->page, $set->changes)) {
                    $elsewhere[$file] ??= false;
                }
            } elseif ($file === $change->page && $change->field === '$media' && $change->before === null && $set->reverts() === null) {
                // Only the file itself: its title may be another one's ID.
                $sentBy[$file] = $set->author;
            }
        }
        // A set that also changes what isn't theirs is not for them to see, and gives them nothing.
        $isTheirs = fn (ChangeSet $set): bool => array_filter($set->changes, fn (FieldChange $change): bool => Ids::isMedia($change->page) ? isset($elsewhere[$change->page]) : !$this->isTheirs($change->page, $set->changes)) === [];
        foreach ($sets as [$file, $set]) {
            if (!isset($areas[$file]) && $isTheirs($set)) {
                $areas[$file] = true;
            }
        }

        return $this->places = ['areas' => $areas, 'elsewhere' => $elsewhere, 'sentBy' => $sentBy];
    }

    private function history(): History
    {
        return $this->history ??= new History($this->site, Publish::reading($this->site, $this->schema));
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
