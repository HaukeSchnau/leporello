<?php

declare(strict_types=1);

namespace Leporello\Http;

use Leporello\AtomicFiles;
use Leporello\Changes\ChangeSet;
use Leporello\Changes\EditingChangeSets;
use Leporello\Changes\FieldChange;
use Leporello\Changes\PreviewLink;
use Leporello\Changes\PreviewLinks;
use Leporello\Changes\Proposals;
use Leporello\Changes\Publish;
use Leporello\Content\Ids;
use Leporello\Content\Page;
use Leporello\Content\Pages;
use Leporello\Mcp\Proposal;
use Leporello\Render\Renderer;
use Leporello\Render\UrlState;
use Leporello\Render\UrlTree;
use Leporello\Schema\Site;
use Leporello\SiteFiles;
use Leporello\Users\Account;
use Leporello\Users\AssistantTokens;

/**
 * The panel's API under `proposals/`, where a person reviews what an Assistant proposed on
 * what they may change. PanelApi has checked the session, the Right, and the CSRF token on a write.
 *
 *     GET    proposals                             the open ones
 *     GET    proposals/<cs_>                       one, open or decided, with its `hash`
 *     GET    proposals/<cs_>/preview/<pg_>         a Page it touches, with the whole Proposal applied
 *     POST   proposals/<cs_>/accept {hash}         409 `revised` when it is no longer what `hash` names
 *     POST   proposals/<cs_>/reject {reason?}
 *     POST   proposals/<cs_>/resolve {hash, resolutions}
 *     GET, POST and DELETE proposals/<cs_>/preview-links[/<pv_>]
 *
 * @phpstan-type Answer array{int, string, array<string, string>}
 */
final readonly class ProposalApi
{
    private const int REASON_LENGTH = 1000;

    private const string NOT_FOUND = 'Diesen Vorschlag gibt es nicht oder nicht mehr.';

    private const string NO_PAGE = 'Die Seite, die der Vorschlag ändert, gibt es nicht mehr.';

    private Site $schema;
    private Proposals $proposals;
    private Publish $publish;
    private EditingChangeSets $sets;

    public function __construct(private SiteFiles $site)
    {
        $this->schema = $site->schema();
        $this->proposals = Proposals::of($site);
        $this->publish = Publish::of($site, $this->schema, AfterTheAnswer::index(...));
        $this->sets = new EditingChangeSets($site->content, $this->schema, $this->publish);
    }

    /**
     * @param list<string> $parts the route after `proposals`
     * @return Answer
     */
    public function read(Account $account, array $parts): array
    {
        if ($parts === []) {
            return PanelApi::json(200, ['proposals' => array_map(fn (ChangeSet $set): array => [
                'id' => $set->id,
                'status' => $set->status,
                'note' => $set->note(),
                'assistant' => $this->assistant($set),
            ], array_values(array_filter($this->proposals->open(), fn (ChangeSet $set): bool => $this->site->access?->covers($set->changes) !== false)))]);
        }
        $id = $parts[0];
        if (!Ids::isChangeSet($id)) {
            return PanelApi::json(400, ['error' => 'Das ist keine Vorschlags-ID.']);
        }
        // Before the look-up, so a record past its 30 days is gone here too.
        $this->sets->discardOld();
        $set = $this->proposals->find($id)[0] ?? null;
        if ($set === null) {
            return PanelApi::json(404, ['error' => self::NOT_FOUND]);
        }

        return match (true) {
            count($parts) === 1 => PanelApi::json(200, ['proposal' => $this->shown($set)]),
            count($parts) === 2 && $parts[1] === 'preview-links' => $this->links($set),
            count($parts) === 3 && $parts[1] === 'preview' => $this->preview($account, $set, $parts[2]),
            default => PanelApi::json(404, ['error' => 'Diese Schnittstelle gibt es nicht.']),
        };
    }

    /**
     * @param list<string> $parts the route after `proposals`
     * @param string $by the person, as a Change set names them
     * @return Answer
     */
    public function write(Request $request, array $parts, string $by): array
    {
        $id = $parts[0] ?? '';
        if (!Ids::isChangeSet($id)) {
            return PanelApi::json(400, ['error' => 'Das ist keine Vorschlags-ID.']);
        }
        $found = $this->proposals->find($id);
        if ($found === null) {
            return PanelApi::json(404, ['error' => self::NOT_FOUND]);
        }

        return match ([$request->method, ...array_slice($parts, 1, 1), count($parts)]) {
            ['POST', 'accept', 2] => $this->accept($request, $id, $by),
            ['POST', 'reject', 2] => $this->reject($request, $id, $by),
            ['POST', 'resolve', 2] => $this->resolve($request, $id),
            ['POST', 'preview-links', 2] => $this->createLink($found[0], $by),
            ['DELETE', 'preview-links', 3] => PreviewLinks::of($this->site)->revoke($id, $parts[2])
                ? $this->links($found[0])
                : PanelApi::json(404, ['error' => 'Diesen Vorschau-Link gibt es nicht.']),
            default => PanelApi::json(404, ['error' => 'Diese Schnittstelle gibt es nicht.']),
        };
    }

    /** @return Answer */
    private function accept(Request $request, string $id, string $by): array
    {
        $input = PanelApi::input($request);
        if (!$input instanceof \stdClass) {
            return $input;
        }
        $hash = $input->hash ?? null;
        if (!is_string($hash)) {
            return PanelApi::json(400, ['error' => 'Das Veröffentlichen braucht den hash des Vorschlags, den du gesehen hast.']);
        }
        $answer = $this->publish->accept($id, $by, $hash);

        return match ($answer['result']) {
            'live', 'already', 'approved' => $this->now($id, 200),
            'revised' => $this->revised($id),
            'conflicted' => $this->now($id, 409, ['code' => 'conflicted', 'error' => 'Jemand hat dieselben Felder inzwischen geändert.']),
            'not-proposed' => $this->closed($id),
            'invalid' => PanelApi::invalid($answer['problems']),
            'format-mismatch' => PanelApi::json(409, ['code' => 'formatMismatch', 'error' => 'Leporello wurde seit dem Vorschlag aktualisiert. Dein Assistent muss ihn neu machen.']),
            'missing', 'stale' => PanelApi::json(404, ['error' => self::NOT_FOUND]),
        };
    }

    /** @return Answer */
    private function reject(Request $request, string $id, string $by): array
    {
        $input = PanelApi::input($request);
        if (!$input instanceof \stdClass) {
            return $input;
        }
        $reason = $input->reason ?? '';
        if (!is_string($reason) || mb_strlen($reason) > self::REASON_LENGTH) {
            return PanelApi::json(400, ['error' => 'Ein Grund ist ein Text mit bis zu ' . self::REASON_LENGTH . ' Zeichen.']);
        }

        return $this->proposals->reject($id, $by, trim($reason) === '' ? null : trim($reason)) ? $this->now($id, 200) : $this->closed($id);
    }

    /** @return Answer */
    private function resolve(Request $request, string $id): array
    {
        $input = PanelApi::input($request);
        if (!$input instanceof \stdClass) {
            return $input;
        }
        $hash = $input->hash ?? null;
        $resolutions = PanelApi::resolutions($input->resolutions ?? null);
        if (!is_string($hash) || is_string($resolutions)) {
            return PanelApi::json(400, ['error' => is_string($resolutions) ? $resolutions : 'Das Entscheiden braucht hash und resolutions.']);
        }

        return match ($this->proposals->resolve($id, $hash, $resolutions)) {
            'resolved' => $this->now($id, 200),
            'revised' => $this->revised($id),
            'closed' => $this->closed($id),
            'movedAgain' => $this->now($id, 409, ['code' => 'conflicted', 'error' => PanelApi::MOVED_AGAIN]),
            'nothing' => $this->now($id, 409, ['code' => 'nothing', 'error' => 'So bliebe vom Vorschlag nichts übrig. Wenn alles so bleiben soll, wie es online ist, lehn ihn ab.']),
        };
    }

    /** @return Answer */
    private function revised(string $id): array
    {
        return $this->now($id, 409, ['code' => 'revised', 'error' => 'Der Vorschlag hat sich geändert, seit du ihn geöffnet hast. Online ist davon nichts. Schau ihn dir bitte noch einmal an.']);
    }

    /** @return Answer */
    private function closed(string $id): array
    {
        return $this->now($id, 409, ['code' => 'closed', 'error' => 'Über diesen Vorschlag wurde schon entschieden.']);
    }

    /**
     * The Proposal as it stands after a write, with why the write was refused if it was.
     *
     * @param array{code?: string, error?: string} $refusal
     * @return Answer
     */
    private function now(string $id, int $status, array $refusal = []): array
    {
        $found = $this->proposals->find($id);

        return $found === null ? PanelApi::json(404, ['error' => self::NOT_FOUND]) : PanelApi::json($status, $refusal + ['proposal' => $this->shown($found[0])]);
    }

    /** @return Answer */
    private function links(ChangeSet $set): array
    {
        return PanelApi::json(200, ['links' => array_map(fn (PreviewLink $link): array => Preview::linked($this->site, $link), PreviewLinks::of($this->site)->to($set->id))]);
    }

    /** @return Answer the token is in this answer and nowhere else */
    private function createLink(ChangeSet $set, string $by): array
    {
        if (!$set->isOpenProposal()) {
            return $this->closed($set->id);
        }

        return PanelApi::json(201, ['link' => Preview::linked($this->site, PreviewLinks::of($this->site)->create($set, $by))]);
    }

    /**
     * The Page $id with the whole Proposal applied, menus and moved Pages included, for a frame that
     * runs no script.
     *
     * @return Answer
     */
    private function preview(Account $account, ChangeSet $set, string $id): array
    {
        $touched = in_array($id, array_map(static fn (FieldChange $change): string => $change->page, $set->changes), true);
        $after = $set->isOpenProposal() && $touched ? $this->publish->previewAll($this->live(), $set->changes) : [];
        $page = $this->byId($after)[$id] ?? null;
        if ($page === null) {
            return PanelApi::json(404, ['error' => 'Diese Seite zeigt der Vorschlag nicht.']);
        }
        $headers = [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'no-store',
            'X-Robots-Tag' => 'noindex',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "script-src 'none'; frame-ancestors 'self'; form-action 'none'; base-uri 'none'",
        ];
        $library = $this->publish->media()->library($set->changes)->forPanel();
        try {
            return [200, (new Renderer($this->site, UrlTree::of($this->site, $after), $library))->preview($page), $headers];
        } catch (\Throwable $e) {
            // The Site may have changed since, so a template can meet a value it cannot render.
            return PanelApi::noPreview($e, $account, $this->site, 'Der Vorschlag ist gespeichert, es geht nichts verloren.', $headers);
        }
    }

    /**
     * What the panel shows of a Proposal. While it is open, each change's `before` is the live value
     * now, and `moved` marks one that is no longer what the Assistant started from. Values are as they
     * are stored; `sections` names the type of every Section they mention.
     *
     * @return array<string, mixed>
     */
    private function shown(ChangeSet $set): array
    {
        $open = $set->isOpenProposal();
        $live = $this->live();
        $after = $open ? $this->publish->previewAll($live, $set->changes) : $live;
        $labels = array_column(Proposal::ofChangeSet($this->schema, new Pages($this->site->content, new AtomicFiles("{$this->site->content}/.changes/tmp")), $set)->shown(), 'label');
        $moved = [];
        foreach ($open ? $this->sets->moved($set) : [] as $change) {
            $moved[self::at($change['page'] ?? (string) $set->record(), $change['field'], $change['lang'] ?? null)] = $change['now'];
        }
        $changes = [];
        foreach ($set->changes as $i => $change) {
            $at = self::at($change->page, $change->field, $change->lang);
            $isMoved = array_key_exists($at, $moved);
            $changes[] = array_merge(['page' => $change->page, 'field' => $change->field], $change->lang === null ? [] : ['lang' => $change->lang], [
                'label' => $labels[$i] ?? $change->field,
                'before' => $isMoved ? $moved[$at] : $change->before,
                'after' => $change->after,
            ], $isMoved ? ['moved' => true] : []);
        }

        return [
            'id' => $set->id,
            'status' => $set->status,
            'hash' => $set->hash(),
            'note' => $set->note(),
            'assistant' => $this->assistant($set),
            'createdAt' => $set->createdAt(),
            'publishAt' => $set->publishAt(),
            'revertAt' => $set->revertAt(),
            'zone' => $this->site->config()->zone->getName(),
            'rejectedAt' => $set->rejectedAt(),
            'reason' => $set->reason(),
            'pages' => $this->pages($set, $live, $after),
            'sections' => (object) $this->sectionTypes($set, [...array_values($live), ...array_values($after)]),
            'changes' => $changes,
            'obstacles' => $open ? $this->obstacles($set, $live) : [],
        ];
    }

    /**
     * The Pages the Proposal touches, in its order, as it leaves them.
     *
     * @param array<int|string, Page> $live
     * @param array<int|string, Page> $after
     * @return list<array{id: string, title: ?string, path: ?string, template: ?string, created: bool}>
     */
    private function pages(ChangeSet $set, array $live, array $after): array
    {
        $created = array_filter($set->changes, static fn (FieldChange $change): bool => $change->field === '$page' && $change->before === null);
        $created = array_flip(array_map(static fn (FieldChange $change): string => $change->page, $created));
        $list = [];
        foreach (array_unique(array_map(static fn (FieldChange $change): string => $change->page, $set->changes)) as $id) {
            $page = $this->byId($after)[$id] ?? $this->byId($live)[$id] ?? null;
            $path = array_search($page, $after, true);
            $title = $id === Page::SITE ? $this->schema->siteFields()?->label : $page?->field('title');
            $list[] = [
                'id' => $id,
                'title' => is_string($title) ? $title : null,
                'path' => $path === false ? null : (string) $path,
                'template' => $page?->template,
                'created' => isset($created[$id]),
            ];
        }

        return $list;
    }

    /**
     * Why the Proposal can't go live whatever a person chooses per Field: its Page is gone, its
     * place in the URL tree is taken since, or an update of the Site removed a Field it fills.
     *
     * @param array<int|string, Page> $live
     * @return list<string>
     */
    private function obstacles(ChangeSet $set, array $live): array
    {
        $obstacles = [];
        $byId = $this->byId($live);
        foreach ($set->changes as $change) {
            if ($change->field !== '$page' && $change->field !== '$path' && !isset($byId[$change->page])) {
                $obstacles[] = self::NO_PAGE;
            }
        }
        foreach ($obstacles === [] ? $this->publish->lost($set->changes) : [] as ['name' => $name]) {
            $obstacles[] = "„{$name}“ gibt es auf der Website nicht mehr. So kann der Vorschlag nicht online gehen: Lehn ihn ab und bitte deinen Assistenten um einen neuen.";
        }
        $conflicts = $set->conflicts();
        foreach (is_array($conflicts) ? $conflicts : [] as $conflict) {
            $reason = $conflict instanceof \stdClass ? $conflict->reason ?? null : null;
            if (is_string($reason) && isset(PanelApi::GERMAN[$reason])) {
                $obstacles[] = PanelApi::GERMAN[$reason];
            }
        }

        return array_values(array_unique($obstacles));
    }

    /**
     * The type of each Section on the Pages the Proposal touches, before and after it.
     *
     * @param list<Page> $pages
     * @return array<string, string>
     */
    private function sectionTypes(ChangeSet $set, array $pages): array
    {
        $touched = array_flip(array_map(static fn (FieldChange $change): string => $change->page, $set->changes));
        $values = array_merge(...array_map(static fn (FieldChange $change): array => [$change->before, $change->after], $set->changes));
        foreach ($pages as $page) {
            foreach (isset($touched[$page->id]) ? $page->fields() : [] as $value) {
                array_push($values, ...(is_array($value) ? array_values($value) : []));
            }
        }
        $types = [];
        foreach ($values as $value) {
            if ($value instanceof \stdClass && Ids::is('se', $value->id ?? null) && is_string($value->type ?? null)) {
                $types[$value->id] = $value->type;
            }
        }

        return $types;
    }

    /** The name of the Assistant token that made the Proposal, or null when the token's record is gone. */
    private function assistant(ChangeSet $set): ?string
    {
        return AssistantTokens::of($this->site)->nameOf($set->author);
    }

    /** @return array<int|string, Page> every live Page by path */
    private function live(): array
    {
        return UrlState::pagesIn($this->site->content, $this->schema->translationLanguages());
    }

    /**
     * @param array<int|string, Page> $pages
     * @return array<int|string, Page>
     */
    private function byId(array $pages): array
    {
        return array_combine(array_map(static fn (Page $page): string => $page->id, $pages), $pages);
    }

    private static function at(string $page, string $field, ?string $lang): string
    {
        return "$page $lang $field";
    }
}
