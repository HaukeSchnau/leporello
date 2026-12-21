<?php

declare(strict_types=1);

namespace Leporello\Http;

use Leporello\AtomicFiles;
use Leporello\Changes\ChangeSet;
use Leporello\Changes\EditingChangeSets;
use Leporello\Changes\FieldChange;
use Leporello\Changes\Publish;
use Leporello\Changes\Reverts;
use Leporello\Content\Ids;
use Leporello\Content\Pages;
use Leporello\Doctor;
use Leporello\Json;
use Leporello\Render\HtmlCache;
use Leporello\SiteFiles;
use Leporello\Users\Account;
use Leporello\Users\Accounts;
use Leporello\Users\AssistantToken;
use Leporello\Users\AssistantTokens;
use Leporello\Users\Session;
use Leporello\Users\Sessions;
use Leporello\Users\Throttle;
use Leporello\Users\TooManyFailures;

/**
 * The panel's JSON API under `/panel/api/`. A session cookie authenticates; every write also needs
 * the session's CSRF token in the `X-Leporello-Csrf` header. Answers are never cached.
 */
final readonly class PanelApi
{
    public const string PREFIX = '/panel/api/';

    private const string COOKIE = 'leporello_session';

    /** Every failed login gets this answer, whatever failed. */
    private const string LOGIN_FAILED = 'E-Mail-Adresse oder Passwort stimmt nicht.';

    private const string CONFLICTED = 'Jemand hat dieselben Felder inzwischen geändert.';

    public function __construct(private SiteFiles $site) {}

    /** @return array{int, string, array<string, string>} status, body and headers */
    public function answer(Request $request): array
    {
        [$status, $body, $headers] = $this->route($request, substr($request->path, strlen(self::PREFIX)));

        return [$status, $body, $headers + $this->cors($request)];
    }

    /** @return array{int, string, array<string, string>} */
    private function route(Request $request, string $route): array
    {
        // Before anything reads a file: an ID or slug outside this one pattern, such as `..` or an
        // encoded slash, never reaches a route. A trailing slash names no route, so it gets a 404.
        if (preg_match('~\A[A-Za-z0-9_-]+(?:/[A-Za-z0-9_-]+)*/?\z~', $route) !== 1) {
            return self::json(400, ['error' => 'Diese Adresse ist ungültig.']);
        }
        $parts = explode('/', $route);
        $page = $parts[0] === 'pages' ? $parts[1] ?? null : null;
        if ($page !== null && !Ids::isPage($page)) {
            return self::json(400, ['error' => 'Das ist keine Seiten-ID.']);
        }
        $account = $parts[0] === 'accounts' ? $parts[1] ?? null : null;
        if ($account !== null && !Ids::isAccount($account)) {
            return self::json(400, ['error' => 'Das ist keine Konto-ID.']);
        }
        $token = $account !== null && ($parts[2] ?? null) === 'tokens' ? $parts[3] ?? null : null;
        if ($token !== null && !Ids::isToken($token)) {
            return self::json(400, ['error' => 'Das ist keine Token-ID.']);
        }
        if ($request->method === 'OPTIONS') {
            // A preflight carries no cookie. The CORS headers it gets decide whether the browser goes on.
            return [204, '', ['Cache-Control' => 'no-store']];
        }
        $read = fn (\Closure $then): array => $this->withSession($request, write: false, then: $then);
        $write = fn (\Closure $then): array => $this->withSession($request, write: true, then: $then);
        $shape = $parts;
        if ($page !== null || $account !== null) {
            $shape[1] = $page === null ? '{account}' : '{page}';
        }
        if ($token !== null) {
            $shape[3] = '{token}';
        }
        $at = [$request->method, implode('/', $shape)];

        return match ($at) {
            ['POST', 'login'] => $this->logIn($request),
            ['GET', 'session'] => $read(static fn (Account $account, Session $session): array => self::json(200, self::describe($account, $session))),
            ['POST', 'logout'] => $write($this->logOut(...)),
            ['GET', 'schema'] => $read(fn (): array => self::json(200, $this->site->schema()->toDump())),
            ['GET', 'warnings'] => $read(fn (): array => self::json(200, ['warnings' => $this->warnings()])),
            ['GET', 'doctor'] => $read(fn (Account $account): array => self::asAdmin($account, $this->doctorReport(...))),
            ['POST', 'doctor'] => $write(fn (Account $account): array => self::asAdmin($account, fn (): array => self::json(200, Doctor::run($this->site, $request)))),
            ['GET', 'pages'] => $read(fn (Account $account): array => $this->pages($account)),
            ['GET', 'pages/{page}'] => $read(fn (Account $account): array => $this->page($account, (string) $page)),
            ['GET', 'pages/{page}/change-set'] => $read(fn (Account $account): array => $this->editingSet($account, (string) $page)),
            ['PUT', 'pages/{page}/change-set'] => $write(fn (Account $account): array => $this->autosave($request, $account, (string) $page)),
            ['POST', 'pages/{page}/change-set/publish'] => $write(fn (Account $account): array => $this->publish($request, $account, (string) $page)),
            ['POST', 'pages/{page}/change-set/resolve'] => $write(fn (Account $account): array => $this->resolve($request, $account, (string) $page)),
            ['POST', 'pages/{page}/revert'] => $write(fn (Account $account): array => $this->revert($request, $account, (string) $page)),
            ['POST', 'pages/{page}/revert/cancel'] => $write(fn (Account $account): array => $this->cancelRevert($request, $account, (string) $page)),
            ['GET', 'accounts/{account}/tokens'] => $read(fn (Account $caller): array => $this->tokens($caller, (string) $account)),
            ['POST', 'accounts/{account}/tokens'] => $write(fn (Account $caller): array => $this->createToken($request, $caller, (string) $account)),
            ['DELETE', 'accounts/{account}/tokens/{token}'] => $write(fn (Account $caller): array => $this->revokeToken($caller, (string) $account, (string) $token)),
            default => self::json(404, ['error' => 'Diese Schnittstelle gibt es nicht.']),
        };
    }

    /**
     * What the panel warns about the host the Site runs on.
     *
     * @return list<array<string, string>>
     */
    private function warnings(): array
    {
        $schema = $this->site->schema();
        $warning = HtmlCache::of($this->site)?->apacheZone()->warning($schema->timeZone());
        $overdue = array_map(static fn (array $set): array => [
            'code' => 'overdue',
            'message' => "Eine geplante Änderung sollte seit {$set['publishAt']} online sein, lässt sich aber nicht veröffentlichen.",
            'id' => $set['id'],
            'publishAt' => $set['publishAt'],
            'reason' => $set['code'],
        ], Publish::of($this->site, $schema)->overdue());

        return [...($warning === null ? [] : [$warning]), ...$overdue];
    }

    /** @return array{int, string, array<string, string>} */
    private function doctorReport(): array
    {
        $report = Doctor::report($this->site);

        return $report === null ? self::json(404, ['error' => 'Der Doctor-Check ist noch nicht gelaufen.']) : self::json(200, $report);
    }

    /**
     * @param \Closure(): array{int, string, array<string, string>} $then
     * @return array{int, string, array<string, string>}
     */
    private static function asAdmin(Account $account, \Closure $then): array
    {
        return $account->role === 'admin' ? $then() : self::json(403, ['error' => 'Das dürfen nur Admins.']);
    }

    /** @return array{int, string, array<string, string>} */
    private function tokens(Account $caller, string $accountId): array
    {
        $owner = $this->tokenOwner($caller, $accountId);
        if (!$owner instanceof Account) {
            return $owner;
        }
        $tokens = AssistantTokens::of($this->site);

        return self::json(200, ['tokens' => array_map(static fn (AssistantToken $token): array => $token->toJson($tokens->lastUsedAt($token)), $tokens->ofAccount($owner->id))]);
    }

    /**
     * Creates an Assistant token from `{name, publish?}`. The answer is the only place the token ever appears.
     *
     * @return array{int, string, array<string, string>}
     */
    private function createToken(Request $request, Account $caller, string $accountId): array
    {
        $owner = $this->tokenOwner($caller, $accountId);
        if (!$owner instanceof Account) {
            return $owner;
        }
        $input = self::input($request);
        if (!$input instanceof \stdClass) {
            return $input;
        }
        $name = $input->name ?? null;
        $publish = $input->publish ?? false;
        if (!is_string($name) || trim($name) === '' || mb_strlen($name) > 80 || !is_bool($publish)) {
            return self::json(400, ['error' => 'Ein Token braucht einen Namen mit bis zu 80 Zeichen, und publish ist true oder false.']);
        }
        [$secret, $token] = AssistantTokens::of($this->site)->create($owner, trim($name), $publish);

        return self::json(201, ['token' => $token->toJson(null), 'secret' => $secret]);
    }

    /** @return array{int, string, array<string, string>} */
    private function revokeToken(Account $caller, string $accountId, string $id): array
    {
        $owner = $this->tokenOwner($caller, $accountId);
        if (!$owner instanceof Account) {
            return $owner;
        }
        $tokens = AssistantTokens::of($this->site);
        $token = $tokens->revoke($owner->id, $id);

        return $token === null
            ? self::json(404, ['error' => 'Dieses Token gibt es nicht.'])
            : self::json(200, ['token' => $token->toJson($tokens->lastUsedAt($token))]);
    }

    /**
     * The account whose tokens the caller manages: an admin manages everyone's, anyone else only their own.
     *
     * @return Account|array{int, string, array<string, string>} the account, or the answer that refuses
     */
    private function tokenOwner(Account $caller, string $accountId): Account|array
    {
        // Before the lookup, so an editor cannot tell which account IDs exist.
        if ($caller->role !== 'admin' && $caller->id !== $accountId) {
            return self::json(403, ['error' => 'Du verwaltest nur deine eigenen Tokens.']);
        }

        return Accounts::of($this->site)->find($accountId) ?? self::json(404, ['error' => 'Dieses Konto gibt es nicht.']);
    }

    /**
     * The Pages, each with the editor's draft of it if there is one, and the editor's drafts that were
     * discarded lately, which the panel tells them about.
     *
     * @return array{int, string, array<string, string>}
     */
    private function pages(Account $account): array
    {
        $sets = $this->editingSets();
        $sets->discardOld();
        $drafts = $sets->drafts(self::author($account));
        $pages = $this->livePages();
        $list = [];
        foreach ($pages->paths() as $id => $path) {
            $page = $pages->get($id);
            $title = $page->field('title');
            $draft = $drafts[$id] ?? null;
            $list[] = ['id' => $id, 'path' => $path, 'template' => $page->template, 'status' => $page->status, 'title' => is_string($title) ? $title : null]
                + ($draft === null ? [] : ['draft' => ['changes' => count($draft->changes), 'days' => EditingChangeSets::days($draft->updatedAt())]]);
        }
        $discarded = array_map(static fn (ChangeSet $set): array => [
            'id' => $set->id,
            'page' => $set->changes[0]->page ?? null,
            'changes' => count($set->changes),
            'updatedAt' => $set->updatedAt(),
            'discardedAt' => $set->rejectedAt(),
        ], $sets->discarded(self::author($account)));

        return self::json(200, ['pages' => $list, 'discarded' => $discarded]);
    }

    /** @return array{int, string, array<string, string>} */
    private function page(Account $account, string $id): array
    {
        $pages = $this->livePages();
        $path = $pages->pathOf($id);
        if ($path === null) {
            return self::json(404, ['error' => 'Diese Seite gibt es nicht.']);
        }
        $sets = $this->editingSets();
        $sets->discardOld();
        $revert = $this->reverts($sets)->on(self::author($account), $id)[0] ?? null;

        return self::json(200, [
            'path' => $path,
            'page' => Json::decode($pages->get($id)->toJson()),
            'changeSet' => $this->changeSet($sets, $sets->of(self::author($account), $id)),
            'revert' => $revert === null ? null : $this->revertView($sets, $revert),
        ]);
    }

    /**
     * The editor's editing Change set for the Page alone, so the panel re-checks which of its Fields
     * moved on the live Site without loading the Page again.
     *
     * @return array{int, string, array<string, string>}
     */
    private function editingSet(Account $account, string $page): array
    {
        $sets = $this->editingSets();

        return self::json(200, ['changeSet' => $this->changeSet($sets, $sets->of(self::author($account), $page))]);
    }

    /**
     * Saves the editor's editing Change set for the Page from `{rev, changes: [{field, lang?, after}]}`,
     * which lists every Field change the editor holds.
     *
     * @return array{int, string, array<string, string>}
     */
    private function autosave(Request $request, Account $account, string $page): array
    {
        $input = self::input($request);
        if (!$input instanceof \stdClass) {
            return $input;
        }
        $rev = $input->rev ?? null;
        if (!is_int($rev) || $rev < 0) {
            return self::json(400, ['error' => 'Das Speichern braucht rev und changes.']);
        }
        $edits = self::edits($input->changes ?? null, 'changes');
        $inFlight = property_exists($input, 'inFlight') ? self::edits($input->inFlight, 'inFlight') : null;
        if (is_string($edits) || is_string($inFlight)) {
            return self::json(400, ['error' => is_string($edits) ? $edits : $inFlight]);
        }
        if ($this->livePages()->pathOf($page) === null) {
            return self::json(404, ['error' => 'Diese Seite gibt es nicht.']);
        }

        $sets = $this->editingSets();
        $saved = $sets->save(self::author($account), $page, $rev, $edits, $inFlight);

        return match ($saved['result']) {
            'saved' => self::json(200, ['changeSet' => $this->changeSet($sets, $saved['changeSet'])]),
            // The tab reloads from what the other tab saved.
            'stale' => self::json(409, ['error' => 'Diese Änderungen wurden inzwischen woanders gespeichert.', 'code' => 'stale', 'changeSet' => $this->changeSet($sets, $saved['changeSet'])]),
            'invalid' => self::json(422, ['error' => 'Das passt nicht zum Schema der Seite.', 'code' => 'invalid', 'problems' => $saved['problems']]),
        };
    }

    /**
     * Field changes from a request: a list of `{field, lang?, after}`.
     *
     * @return list<array{field: string, lang: ?string, after: mixed}>|string the edits, or why they are refused
     */
    private static function edits(mixed $changes, string $key): array|string
    {
        if (!is_array($changes)) {
            return "Das Speichern braucht rev und $key.";
        }
        $edits = [];
        foreach (array_values($changes) as $i => $change) {
            $lang = $change instanceof \stdClass ? $change->lang ?? null : null;
            if (!$change instanceof \stdClass || !is_string($change->field ?? null) || !property_exists($change, 'after') || !($lang === null || is_string($lang))) {
                return "{$key}[$i] braucht field und after, und lang ist ein Text.";
            }
            $edits[] = ['field' => $change->field, 'lang' => $lang, 'after' => $change->after];
        }

        return $edits;
    }

    /**
     * Publishes the editor's editing Change set for the Page, through the same Publish as the CLI.
     * `{rev}` names the autosave the editor saw, so a newer one from another tab is not published unseen.
     *
     * @return array{int, string, array<string, string>}
     */
    private function publish(Request $request, Account $account, string $page): array
    {
        $input = self::input($request);
        if (!$input instanceof \stdClass) {
            return $input;
        }
        $rev = $input->rev ?? null;
        if (!is_int($rev)) {
            return self::json(400, ['error' => 'Das Veröffentlichen braucht rev.']);
        }
        $sets = $this->editingSets();
        $set = $sets->of(self::author($account), $page);
        if ($set === null) {
            return self::json(404, ['error' => 'Auf dieser Seite gibt es nichts zu veröffentlichen.']);
        }
        // A conflicted set never goes live. The editor's next autosave resolves it and makes it editing again.
        if ($set->status === 'conflicted') {
            return self::json(409, ['error' => self::CONFLICTED, 'code' => 'conflicted', 'result' => 'conflicted', 'changeSet' => $this->changeSet($sets, $set)]);
        }

        $answer = Publish::of($this->site, $this->site->schema())($set->id, $rev);

        return match ($answer['result']) {
            'stale' => self::json(409, ['error' => 'Diese Änderungen wurden inzwischen woanders gespeichert.', 'code' => 'stale', 'changeSet' => $this->changeSet($sets, $sets->of(self::author($account), $page))]),
            'conflicted' => self::json(409, ['error' => self::CONFLICTED, 'code' => 'conflicted'] + $answer + ['changeSet' => $this->changeSet($sets, $sets->of(self::author($account), $page))]),
            default => self::published($answer),
        };
    }

    /**
     * Resolves each Field of the editor's editing set that moved on the live Site, from
     * `{rev, resolutions: [{field, lang?, keep: "theirs"|"mine"}]}`.
     *
     * @return array{int, string, array<string, string>}
     */
    private function resolve(Request $request, Account $account, string $page): array
    {
        $input = self::input($request);
        if (!$input instanceof \stdClass) {
            return $input;
        }
        $rev = $input->rev ?? null;
        $resolutions = self::resolutions($input->resolutions ?? null);
        if (!is_int($rev) || is_string($resolutions)) {
            return self::json(400, ['error' => is_string($resolutions) ? $resolutions : 'Das Entscheiden braucht rev und resolutions.']);
        }
        $sets = $this->editingSets();
        $resolved = $sets->resolve(self::author($account), $page, $rev, $resolutions);

        return $resolved['result'] === 'saved'
            ? self::json(200, ['changeSet' => $this->changeSet($sets, $resolved['changeSet'])])
            : self::json(409, ['error' => 'Diese Änderungen wurden inzwischen woanders gespeichert.', 'code' => 'stale', 'changeSet' => $this->changeSet($sets, $resolved['changeSet'])]);
    }

    /**
     * "Rückgängig": reverts the Change set `{id}` from the log by a new one, published at once. When a
     * colleague changed one of its Fields since, nothing is overwritten: the answer is 409 with the
     * conflicts, and the editor sends `{id, resolutions}` to resolve each Field and publish it.
     *
     * @return array{int, string, array<string, string>}
     */
    private function revert(Request $request, Account $account, string $page): array
    {
        $input = self::input($request);
        if (!$input instanceof \stdClass) {
            return $input;
        }
        $id = $input->id ?? null;
        $resolutions = property_exists($input, 'resolutions') ? self::resolutions($input->resolutions) : null;
        if (!is_string($id) || !Ids::isChangeSet($id) || is_string($resolutions)) {
            return self::json(400, ['error' => is_string($resolutions) ? $resolutions : 'Rückgängig braucht die ID einer Änderung.']);
        }
        $sets = $this->editingSets();
        $reverts = $this->reverts($sets);
        $answer = $reverts->revert(self::author($account), $page, $id, $resolutions);

        return match ($answer['result']) {
            'conflicted' => self::json(409, [
                'error' => 'Jemand hat dieselben Felder inzwischen geändert. Entscheide bei jedem, welche Fassung gilt.',
                'code' => 'conflicted',
                'revert' => $this->revertView($sets, $reverts->pending(self::author($account), $id) ?? throw new \LogicException('A conflicted revert stays pending.')),
            ]),
            'unknown' => self::json(404, ['error' => 'Diese Änderung ist nicht veröffentlicht.', 'code' => 'unknown']),
            'cannot' => self::json(422, ['error' => 'Diese Änderung lässt sich hier nicht rückgängig machen.', 'code' => 'cannot']),
            'alreadyReverted' => self::json(409, ['error' => 'Diese Änderung wurde schon rückgängig gemacht.', 'code' => 'alreadyReverted'] + $answer),
            'nothing' => self::json(200, $answer),
            default => self::published($answer),
        };
    }

    /** @return array{int, string, array<string, string>} */
    private function cancelRevert(Request $request, Account $account, string $page): array
    {
        $input = self::input($request);
        if (!$input instanceof \stdClass) {
            return $input;
        }
        $id = $input->id ?? null;
        if (!is_string($id) || !Ids::isChangeSet($id)) {
            return self::json(400, ['error' => 'Abbrechen braucht die ID einer Änderung.']);
        }

        return $this->reverts($this->editingSets())->cancel(self::author($account), $id)
            ? self::json(200, ['result' => 'cancelled', 'id' => $id])
            : self::json(404, ['error' => 'Hier wartet nichts darauf, rückgängig gemacht zu werden.', 'code' => 'unknown']);
    }

    /**
     * What a Publish answered, as the API answers it. Each refusal names a `code` the panel knows.
     *
     * @param array{result: string} $answer
     * @return array{int, string, array<string, string>}
     */
    private static function published(array $answer): array
    {
        return match ($answer['result']) {
            'live', 'already' => self::json(200, $answer),
            'invalid' => self::json(422, ['error' => 'Das passt nicht zum Schema der Seite.', 'code' => 'invalid'] + $answer),
            'format-mismatch' => self::json(409, ['error' => 'Leporello wurde inzwischen aktualisiert. Bitte lade die Seite neu.', 'code' => 'formatMismatch'] + $answer),
            'missing' => self::json(404, ['error' => 'Auf dieser Seite gibt es nichts zu veröffentlichen.', 'code' => 'missing']),
            default => throw new \LogicException("Publish answered {$answer['result']}, which the caller handles."),
        };
    }

    /**
     * How the editor resolves each Field that conflicts: a list of `{field, lang?, keep}`.
     *
     * @return list<array{field: string, lang: ?string, keep: 'theirs'|'mine'}>|string the resolutions, or why they are refused
     */
    private static function resolutions(mixed $resolutions): array|string
    {
        if (!is_array($resolutions)) {
            return 'resolutions ist eine Liste.';
        }
        $list = [];
        foreach (array_values($resolutions) as $i => $resolution) {
            $lang = $resolution instanceof \stdClass ? $resolution->lang ?? null : null;
            $keep = $resolution instanceof \stdClass ? $resolution->keep ?? null : null;
            if (!$resolution instanceof \stdClass || !is_string($resolution->field ?? null) || !($lang === null || is_string($lang)) || ($keep !== 'theirs' && $keep !== 'mine')) {
                return "resolutions[$i] braucht field und keep (theirs oder mine), und lang ist ein Text.";
            }
            $list[] = ['field' => $resolution->field, 'lang' => $lang, 'keep' => $keep];
        }

        return $list;
    }

    /**
     * What the panel sees of a revert that conflicted: what it puts back, and the Fields a colleague
     * changed since, with their live value.
     *
     * @return array<string, mixed>
     */
    private function revertView(EditingChangeSets $sets, ChangeSet $revert): array
    {
        return [
            'id' => $revert->id,
            'reverts' => $revert->reverts(),
            'changes' => array_map(static fn (FieldChange $change): array => array_diff_key($change->toJson(), ['page' => true]), $revert->changes),
            'conflicts' => $sets->moved($revert),
        ];
    }

    /**
     * What the panel sees of an editing Change set: its changes, and which of their Fields moved on
     * the live Site since their `before`, with the head seq to compare with the set's `baseSeq`.
     *
     * @return ?array<string, mixed>
     */
    private function changeSet(EditingChangeSets $sets, ?ChangeSet $set): ?array
    {
        if ($set === null) {
            return null;
        }

        return [
            'id' => $set->id,
            'status' => $set->status,
            'rev' => $set->rev,
            'baseSeq' => $set->baseSeq,
            'head' => $sets->head(),
            'days' => EditingChangeSets::days($set->updatedAt()),
            'changes' => array_map(static fn (FieldChange $change): array => array_diff_key($change->toJson(), ['page' => true]), $set->changes),
            'moved' => $sets->moved($set),
        ];
    }

    private function reverts(EditingChangeSets $sets): Reverts
    {
        $schema = $this->site->schema();

        return new Reverts($this->site->content, $schema, Publish::of($this->site, $schema), $sets);
    }

    private function editingSets(): EditingChangeSets
    {
        $schema = $this->site->schema();

        return new EditingChangeSets($this->site->content, $schema, Publish::of($this->site, $schema));
    }

    private function livePages(): Pages
    {
        return new Pages($this->site->content, new AtomicFiles("{$this->site->content}/.changes/tmp"));
    }

    /**
     * The request's JSON body, with objects as stdClass like every value in Content, or the answer that refuses it.
     *
     * @return \stdClass|array{int, string, array<string, string>}
     */
    private static function input(Request $request): \stdClass|array
    {
        if ($request->body === null) {
            return self::json(413, ['error' => 'Die Anfrage ist zu groß.']);
        }
        try {
            $input = Json::decode($request->body);
        } catch (\JsonException) {
            return self::json(400, ['error' => 'Die Anfrage ist kein gültiges JSON.']);
        }

        return $input instanceof \stdClass ? $input : self::json(400, ['error' => 'Die Anfrage muss ein JSON-Objekt sein.']);
    }

    /** Who a Change set names as its author: the account by its ID, which never changes, unlike an address. */
    private static function author(Account $account): string
    {
        return "user:$account->id";
    }

    /**
     * CORS headers for the panel's own origin, an allowed host over HTTPS, and for no other.
     *
     * @return array<string, string>
     */
    private function cors(Request $request): array
    {
        $origin = $request->header('Origin');
        $own = array_map(static fn (string $host): string => "https://$host", $this->site->schema()->allowedHosts());
        if (!in_array($origin, $own, true)) {
            return [];
        }

        return [
            'Access-Control-Allow-Origin' => $origin,
            'Access-Control-Allow-Credentials' => 'true',
            'Access-Control-Allow-Methods' => 'GET, POST, PUT, DELETE',
            'Access-Control-Allow-Headers' => 'Content-Type, X-Leporello-Csrf',
            'Vary' => 'Origin',
        ];
    }

    /** @return array{int, string, array<string, string>} */
    private function logIn(Request $request): array
    {
        // A form or a no-CORS fetch from another site cannot send this type, so no one logs a visitor in unasked.
        if (preg_match('~\Aapplication/json\s*(?:;|\z)~i', $request->header('Content-Type')) !== 1) {
            return self::json(415, ['error' => 'Die Anmeldung erwartet JSON.']);
        }
        if ($request->body === null) {
            return self::json(413, ['error' => 'Die Anfrage ist zu groß.']);
        }
        $input = json_decode($request->body, true);
        if (!is_array($input) || !is_string($input['email'] ?? null) || !is_string($input['password'] ?? null)) {
            return self::json(400, ['error' => 'Die Anmeldung braucht email und password.']);
        }
        [$email, $password] = [$input['email'], $input['password']];

        $accounts = Accounts::of($this->site);
        try {
            $account = Throttle::of($this->site)->attempt(
                Accounts::normalize($email),
                $request->address,
                static fn (): ?Account => $accounts->logIn($email, $password),
            );
        } catch (TooManyFailures $e) {
            return self::json(429, ['error' => 'Zu viele Fehlversuche. Versuch es in ein paar Minuten noch einmal.'], ['Retry-After' => (string) $e->retryAfterSeconds]);
        }
        if ($account === null) {
            return self::json(401, ['error' => self::LOGIN_FAILED]);
        }

        $sessions = Sessions::of($this->site);
        // The ID changes on every login, so a session ID planted before it is worth nothing after.
        $sessions->end($request->cookie(self::COOKIE));
        [$id, $session] = $sessions->start($account);

        return self::json(200, self::describe($account, $session), ['Set-Cookie' => self::cookie($id, Sessions::LIFETIME_SECONDS)]);
    }

    /** @return array{int, string, array<string, string>} */
    private function logOut(Account $account, Session $session, string $id): array
    {
        Sessions::of($this->site)->end($id);

        return [204, '', ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store', 'Set-Cookie' => self::cookie('', 0)]];
    }

    /**
     * Runs $then for the request's session, after checking the CSRF token when $write.
     *
     * @param \Closure(Account, Session, string): array{int, string, array<string, string>} $then
     * @return array{int, string, array<string, string>}
     */
    private function withSession(Request $request, bool $write, \Closure $then): array
    {
        $id = $request->cookie(self::COOKIE);
        $session = Sessions::of($this->site)->find($id);
        $account = $session === null ? null : Accounts::of($this->site)->find($session->accountId);
        if ($session === null || $account === null) {
            return self::json(401, ['error' => 'Du bist nicht angemeldet.']);
        }
        if ($write && !$session->allowsWrite($request->header('X-Leporello-Csrf'))) {
            return self::json(403, ['error' => 'Das CSRF-Token fehlt oder stimmt nicht.']);
        }

        return $then($account, $session, $id);
    }

    /** @return array{account: array{id: string, email: string, role: string}, csrf: string} */
    private static function describe(Account $account, Session $session): array
    {
        return ['account' => $account->toJson(), 'csrf' => $session->csrf];
    }

    private static function cookie(string $id, int $maxAge): string
    {
        // Only the panel gets the cookie, so visitors' pages stay cookie-free and cacheable.
        return self::COOKIE . "=$id; Path=/panel/; Max-Age=$maxAge; Secure; HttpOnly; SameSite=Lax";
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, string> $headers
     * @return array{int, string, array<string, string>}
     */
    private static function json(int $status, array $body, array $headers = []): array
    {
        return [$status, json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR), [
            'Content-Type' => 'application/json; charset=utf-8',
            'Cache-Control' => 'no-store',
            ...$headers,
        ]];
    }
}
