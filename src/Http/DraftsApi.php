<?php

declare(strict_types=1);

namespace Leporello\Http;

use Leporello\AtomicFiles;
use Leporello\Changes\ChangeSet;
use Leporello\Changes\ChangeWords;
use Leporello\Changes\EditingChangeSets;
use Leporello\Changes\FieldChange;
use Leporello\Changes\History;
use Leporello\Changes\Publish;
use Leporello\Changes\Takeover;
use Leporello\Content\Ids;
use Leporello\Content\Page;
use Leporello\Content\Pages;
use Leporello\Media\Library;
use Leporello\Media\MediaFile;
use Leporello\Media\Uses;
use Leporello\Render\Renderer;
use Leporello\Render\UrlState;
use Leporello\Render\UrlTree;
use Leporello\Schema\Site;
use Leporello\SiteFiles;
use Leporello\TestHooks;
use Leporello\Users\Account;
use Leporello\Users\People;

/**
 * The drafts of the team: whose they are, what each would change, and how someone takes a colleague's over. Everyone
 * sees, and may take, each draft of what they may change. PanelApi has checked the session and the Right.
 *
 *     GET  writing                 who else is at work now, and on what
 *     GET  drafts/<cs_>            whose it is, and what it would change
 *     GET  drafts/<cs_>/preview    the Page with it applied
 *     GET  drafts/<cs_>/online     the Page as visitors see it, to compare
 *     POST drafts/<cs_>/take       makes it the person's own (Takeover)
 *
 * Nobody says when they open a Page. A draft that was saved a moment ago is someone at work, and that is all that
 * `writing` means.
 *
 * @phpstan-type Draft array{id: string, record: string, title: ?string, by: string, mine: bool, changes: int, what: non-empty-list<string>, days: ?int, since: ?string, at: ?string, writing: bool, created?: string, file?: array{url: string, type: string}}
 */
final readonly class DraftsApi
{
    /** Someone who saved within this many seconds is writing: a pause to think is shorter, and a meeting longer. */
    private const int WRITING = 180;

    private Site $schema;
    private Publish $publish;
    private EditingChangeSets $sets;
    private Pages $pages;
    private People $people;
    private Titles $titles;
    private ChangeWords $words;

    public function __construct(private SiteFiles $site)
    {
        $this->schema = $site->schema();
        $this->publish = Publish::of($site, $this->schema, AfterTheAnswer::index(...));
        $this->sets = new EditingChangeSets($site->content, $this->schema, $this->publish);
        $this->pages = new Pages($site->content, new AtomicFiles("$site->content/.changes/tmp"));
        $this->people = People::of($site);
        $this->titles = new Titles($this->schema, $this->pages, Library::of($site), new History($site, $this->publish), $site->access);
        $this->words = new ChangeWords($this->schema, $this->titles->of(...));
    }

    /** @return list<Draft> everyone's on what the person may change, the one saved last first */
    public function all(Account $account): array
    {
        return array_map(fn (ChangeSet $set): array => $this->entry($account, $set), $this->theirs($this->sets->allDrafts()));
    }

    /** @return list<array{by: string, record: string, title: ?string}> who else saved a moment ago what the person may change, the last one first */
    public function writing(Account $account): array
    {
        $now = array_filter($this->theirs($this->sets->allDrafts()), static fn (ChangeSet $set): bool => $set->author !== PanelApi::author($account) && self::isWritten($set));

        return array_values(array_map(fn (ChangeSet $set): array => ['by' => $this->people->who($set->author)['name'], 'record' => (string) $set->record(), 'title' => $this->title($set)], $now));
    }

    /** @return list<array{id: string, rev: ?int, record: string, title: ?string, what: non-empty-list<string>, at: ?string, created?: string}> the drafts the person discarded and can have back, the last one first */
    public function dropped(Account $account): array
    {
        return array_map(
            fn (ChangeSet $set): array => ['at' => $set->rejectedAt(), 'rev' => $set->rev] + array_intersect_key($this->entry($account, $set), array_flip(['id', 'record', 'title', 'what', 'created'])),
            // What such a draft says about a file that is closed to them by now takes nothing away from it.
            array_values(array_filter($this->sets->dropped(PanelApi::author($account)), fn (ChangeSet $set): bool => $this->theirs([$set->withChanges(array_values(array_filter($set->changes, static fn (FieldChange $change): bool => $change->page === $set->record())))]) !== [])),
        );
    }

    /**
     * @param list<ChangeSet> $sets
     * @return list<ChangeSet>
     */
    private function theirs(array $sets): array
    {
        return array_values(array_filter($sets, fn (ChangeSet $set): bool => $this->site->access?->covers($set->changes) !== false));
    }

    /** @return list<Draft> what colleagues have open that the person may change, on $record and, for a Page, on the files it shows online, the one saved last first */
    public function besides(Account $account, string $record): array
    {
        $there = [$record => true] + (Ids::isPage($record) && $this->pages->pathOf($record) !== null ? Uses::inPage($this->pages->get($record)) : []);

        return array_values(array_map(
            fn (ChangeSet $set): array => $this->entry($account, $set),
            array_filter($this->theirs($this->sets->allDrafts()), static fn (ChangeSet $set): bool => isset($there[(string) $set->record()]) && $set->author !== PanelApi::author($account)),
        ));
    }

    /**
     * @param list<string> $parts the route after `drafts`
     * @return array{int, string, array<string, string>}
     */
    public function read(Request $request, Account $account, array $parts): array
    {
        $set = $this->draft($parts[0] ?? '');
        if ($set === null) {
            return self::gone();
        }

        return match (array_slice($parts, 1)) {
            [] => PanelApi::json(200, ['draft' => $this->entry($account, $set)]),
            ['preview'] => $this->preview($request, $account, $set->author, (string) $set->record()),
            ['online'] => $this->online($request, $account, (string) $set->record()),
            default => PanelApi::json(404, ['error' => 'Diese Schnittstelle gibt es nicht.']),
        };
    }

    /**
     * @param \Closure(string, string): void $bring puts the files online that $author sent, which a text mentions
     * @return array{int, string, array<string, string>}
     */
    public function take(Account $account, string $id, \Closure $bring): array
    {
        $set = $this->draft($id);
        if ($set !== null) {
            // A photo that waits for the rest of its upload is of use to nobody else.
            $bring($set->author, $set->toJson());
        }
        $answer = (new Takeover($this->publish, $this->sets, $this->schema))(PanelApi::author($account), $id);
        if ($answer['result'] !== 'taken') {
            return match ($answer['result']) {
                'gone' => self::gone(),
                'same' => PanelApi::json(409, ['error' => 'Ihr habt beide dieselben Stellen geändert. Veröffentliche oder verwirf zuerst deine Änderungen, dann kannst du diese übernehmen.', 'code' => 'same']),
                'unfit' => PanelApi::json(409, ['error' => 'Eure Änderungen passen so nicht zusammen. Veröffentliche oder verwirf zuerst deine, dann kannst du diese übernehmen.', 'code' => 'unfit']),
            };
        }
        $left = $answer['left'];

        return PanelApi::json(200, [
            'record' => $answer['record'],
            'by' => $this->people->who($answer['from'])['name'],
            // What both changed, which stays with the colleague.
            'left' => $left === null ? [] : $this->said($left),
        ]);
    }

    /**
     * The Page as $author's draft of it would publish it, rendered by the Site's own Renderer, with
     * each Section tagged by its path. The panel shows it in a frame of its own and never runs its scripts.
     * `?lang=en` renders it in a language the Site translates into. A value without a Translation shows
     * the source language there, as on the live Site, even on a Page that has no Translation yet.
     *
     * @return array{int, string, array<string, string>}
     */
    public function preview(Request $request, Account $account, string $author, string $id): array
    {
        $lang = $this->language($request);
        if (is_array($lang)) {
            return $lang;
        }
        $page = $this->sets->preview($author, $id);
        if ($page === null) {
            return PanelApi::json(404, ['error' => 'Diese Seite gibt es nicht.']);
        }
        $changes = $this->sets->of($author, $id)->changes ?? [];

        return $this->rendered($account, function () use ($author, $id, $page, $changes, $lang): string {
            $library = $this->publish->media()->library([...$changes, ...$this->sets->arriving($author)])->forPanel();
            // A new Page has its place among the others, with a way to it, as it will once it is live.
            $isNew = $this->pages->pathOf($id) === null;
            $tree = $isNew ? UrlTree::of($this->site, $this->publish->previewAll(UrlState::pagesIn($this->site->content, $this->schema->translationLanguages()), $changes), [$id]) : null;

            return (new Renderer($this->site, $tree, $library))->preview($page, $lang);
        });
    }

    /** @return array{int, string, array<string, string>} */
    private function online(Request $request, Account $account, string $id): array
    {
        $lang = $this->language($request);
        if (is_array($lang)) {
            return $lang;
        }

        return $this->pages->pathOf($id) === null
            ? PanelApi::json(404, ['error' => 'Diese Seite ist noch nicht online.'])
            : $this->rendered($account, fn (): string => (new Renderer($this->site, library: Library::of($this->site)->forPanel()))->preview($this->pages->get($id), $lang));
    }

    /**
     * @param \Closure(): string $render
     * @return array{int, string, array<string, string>}
     */
    private function rendered(Account $account, \Closure $render): array
    {
        try {
            return [200, $render(), PanelApi::PREVIEW_HEADERS];
        } catch (\Throwable $e) {
            // A draft can hold what a template cannot render yet; the panel keeps showing the last preview.
            return PanelApi::noPreview($e, $account, $this->site, 'Die Seite ist gespeichert, es geht nichts verloren.', PanelApi::PREVIEW_HEADERS);
        }
    }

    /** @return string|array{int, string, array<string, string>}|null the language to render in, null for the source language, or the answer that refuses it */
    private function language(Request $request): string|array|null
    {
        parse_str($request->query, $query);
        $lang = $query['lang'] ?? null;

        return $lang === null || (is_string($lang) && in_array($lang, $this->schema->translationLanguages(), true))
            ? $lang
            : PanelApi::json(400, ['error' => 'In diese Sprache wird die Website nicht übersetzt.']);
    }

    private function draft(string $id): ?ChangeSet
    {
        return Ids::isChangeSet($id) ? $this->sets->draft($id) : null;
    }

    /** @return Draft */
    private function entry(Account $account, ChangeSet $set): array
    {
        $record = (string) $set->record();
        $new = EditingChangeSets::newPage($set, $record);

        return [
            'id' => $set->id,
            'record' => $record,
            'title' => $this->title($set),
            'by' => $this->people->who($set->author)['name'],
            'mine' => $set->author === PanelApi::author($account),
            'changes' => count($this->sets->shown($set)),
            'what' => $this->said($set),
            'days' => EditingChangeSets::days($set->updatedAt()),
            'since' => $set->createdAt(),
            'at' => $set->updatedAt(),
            'writing' => self::isWritten($set),
        ] + ($new === null ? [] : ['created' => $new[1]->template]) + $this->file($set, $record);
    }

    /** What the panel calls the record of $set: a new Page by the title it has so far. */
    private function title(ChangeSet $set): ?string
    {
        $record = (string) $set->record();
        $new = EditingChangeSets::newPage($set, $record);
        if ($new === null) {
            return Titles::purpose($this->pages, $record) ?? $this->titles->of($record);
        }

        return is_string($title = $new[1]->field('title')) ? $title : null;
    }

    private static function isWritten(ChangeSet $set): bool
    {
        $at = strtotime((string) $set->updatedAt());

        return $at !== false && TestHooks::time() - $at < self::WRITING;
    }

    /** @return array{file?: array{url: string, type: string}} where to look at the file that $set puts in place of the one online */
    private function file(ChangeSet $set, string $record): array
    {
        $file = $this->sets->exchanges($set);

        return $file === null ? [] : ['file' => ['url' => Library::of($this->site)->forPanel()->urls($record, $file)['url'], 'type' => $file['type']]];
    }

    /** @return non-empty-list<string> what $set would change, a line each */
    private function said(ChangeSet $set): array
    {
        $record = (string) $set->record();
        $live = Ids::isPage($record) && $this->pages->pathOf($record) !== null ? $this->pages->get($record) : null;

        return $this->words->of($set, $record, $live, fn (): ?Page => $live === null ? null : $this->publish->preview($live, $set->changes));
    }

    /** Names what is live of $record, so that a panel can say which state it shows. Any Publish on it gives another. */
    public function live(string $record): ?string
    {
        if (Ids::isMedia($record)) {
            $file = Library::of($this->site)->get($record);

            return $file instanceof MediaFile ? hash('sha256', $file->toJson()) : null;
        }

        return $this->pages->pathOf($record) === null ? null : $this->pages->get($record)->version();
    }

    /** @return array{int, string, array<string, string>} */
    private static function gone(): array
    {
        return PanelApi::json(404, ['error' => 'Diesen Entwurf gibt es nicht mehr. Vielleicht ist er gerade online gegangen.', 'code' => 'gone']);
    }
}
