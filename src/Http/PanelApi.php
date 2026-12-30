<?php

declare(strict_types=1);

namespace Leporello\Http;

use Leporello\AtomicFiles;
use Leporello\Backup\LastBackup;
use Leporello\Changes\ChangeLog;
use Leporello\Changes\ChangeSet;
use Leporello\Changes\EditingChangeSets;
use Leporello\Changes\FieldChange;
use Leporello\Changes\History;
use Leporello\Changes\PageDeletion;
use Leporello\Changes\PageOffline;
use Leporello\Changes\PageOrder;
use Leporello\Changes\PressAgain;
use Leporello\Changes\PreviewLink;
use Leporello\Changes\PreviewLinks;
use Leporello\Changes\Publish;
use Leporello\Changes\Reverts;
use Leporello\Changes\Scheduled;
use Leporello\Changes\Together;
use Leporello\Changes\WallClock;
use Leporello\Check;
use Leporello\Content\Ids;
use Leporello\Content\Page;
use Leporello\Content\Pages;
use Leporello\Content\Translations;
use Leporello\ContentError;
use Leporello\Doctor;
use Leporello\Json;
use Leporello\Mail\Mailer;
use Leporello\Mail\Message;
use Leporello\Media\ImageTooLarge;
use Leporello\Media\Import;
use Leporello\Media\Library;
use Leporello\Media\MediaFile;
use Leporello\Media\PdfText;
use Leporello\Media\Receipts;
use Leporello\Media\Refused;
use Leporello\Media\Shapes;
use Leporello\Media\Upload;
use Leporello\Media\Uses;
use Leporello\OAuth\Grants;
use Leporello\Render\HtmlCache;
use Leporello\Render\Kit;
use Leporello\Render\Renderer;
use Leporello\Render\Replacements;
use Leporello\Render\UrlState;
use Leporello\Render\UrlTree;
use Leporello\Schema\Field;
use Leporello\Schema\Template;
use Leporello\Search\PageText;
use Leporello\SiteFiles;
use Leporello\TestHooks;
use Leporello\Users\Access;
use Leporello\Users\Account;
use Leporello\Users\AccountEntry;
use Leporello\Users\AccountError;
use Leporello\Users\Accounts;
use Leporello\Users\AccountTaken;
use Leporello\Users\LinkInvalid;
use Leporello\Users\NotYours;
use Leporello\Users\PasswordLink;
use Leporello\Users\AssistantToken;
use Leporello\Users\AssistantTokens;
use Leporello\Users\Passkeys;
use Leporello\Users\People;
use Leporello\Users\SecondFactor;
use Leporello\Users\Session;
use Leporello\Users\Sessions;
use Leporello\Users\Stage;
use Leporello\Users\SnapshotTokens;
use Leporello\Users\Throttle;
use Leporello\Users\Totp;
use Leporello\Users\TooManyFailures;

/**
 * The panel's JSON API under `/panel/api/`. A session cookie authenticates; every write also needs
 * the session's CSRF token in the `X-Leporello-Csrf` header. Answers are never cached.
 *
 * @phpstan-import-type Answer from Publish
 */
final readonly class PanelApi
{
    public const string PREFIX = '/panel/api/';

    private const string COOKIE = 'leporello_session';

    /** Every failed login gets this answer, whatever failed. */
    private const string LOGIN_FAILED = 'E-Mail-Adresse oder Passwort stimmt nicht.';

    /** Every wrong second-factor code gets this answer: one that is wrong, used, too old or no code at all. */
    private const string CODE_FAILED = 'Der Code stimmt nicht.';

    private const string PASSKEY_FAILED = 'Mit diesem Passkey klappt die Anmeldung nicht.';

    /** What a page in the panel's preview frame goes out with: no cache, no search engine and no script. */
    public const array PREVIEW_HEADERS = [
        'Content-Type' => 'text/html; charset=utf-8',
        'Cache-Control' => 'no-store',
        'X-Robots-Tag' => 'noindex',
        'X-Content-Type-Options' => 'nosniff',
        'Content-Security-Policy' => "script-src 'none'; frame-ancestors 'self'; form-action 'none'; base-uri 'none'",
    ];

    private const string LAST_ADMIN = 'Jemand muss die Zugänge verwalten, und das ist gerade nur diese Person.';
    private const string CONFLICTED = 'Jemand hat dieselben Felder inzwischen geändert.';
    public const string MOVED_AGAIN = 'Seit deiner Entscheidung hat sich online noch einmal etwas geändert. Es wurde nichts übernommen. Schau dir die neue Fassung an und entscheide noch einmal.';

    private const string LINK_INVALID = 'Dieser Link gilt nicht mehr. Bitte frag nach einem neuen.';
    private const string BAD_NAME = 'Ein Name hat höchstens ' . Accounts::NAME_LENGTH . ' Zeichen und steht in einer Zeile.';

    /** What the panel tells a person about a place no Page can take, by the problem's `code`. */
    public const array GERMAN = [
        'slug' => 'Eine Adresse besteht aus Kleinbuchstaben, Ziffern und einzelnen Bindestrichen.',
        'reservedPath' => 'Diese Adresse braucht Leporello selbst. Wähl bitte eine andere.',
        'underHome' => 'Unter der Startseite liegen keine Seiten.',
        'taken' => 'Unter dieser Adresse liegt schon eine Seite.',
        'insideItself' => 'Eine Seite kann nicht unter eine ihrer eigenen Unterseiten wandern.',
        'noParent' => 'Die Seite darüber gibt es nicht.',
        'hasChildren' => 'Diese Seite hat Unterseiten. Verschieb oder lösch sie bitte zuerst.',
        'displaced' => 'Diese Seite wandert mit einer anderen gleich weiter. Veröffentliche die Schritte bitte einzeln.',
        'urlClash' => 'Diese Adresse hat schon eine andere Seite.',
        'template' => 'Diese Vorlage gibt es nicht.',
        'wrongPlace' => 'Seiten mit dieser Vorlage liegen woanders. Wähl bitte eine andere Stelle.',
        'once' => 'Von dieser Vorlage hat die Website höchstens eine Seite, und die gibt es schon.',
        'homeStatus' => 'Die Startseite ist immer für alle da.',
        'altRequired' => 'Beschreib bitte, was zu sehen ist. Eine Seite zeigt diese Datei an einer Stelle, die eine Beschreibung braucht.',
        'stillUsed' => 'Diese Datei wird noch verwendet. Nimm sie zuerst überall heraus.',
        'wrongKind' => 'Diese Art von Datei passt nicht in dieses Feld. Wähl eine andere aus oder lade eine hoch.',
        'missingMedia' => 'Diese Datei gibt es nicht mehr.',
        'fileWaits' => 'Für diese Datei wartet noch etwas, das du bei der Datei selbst abschließt, etwa eine neue Fassung. Öffne sie in der Bibliothek.',
    ];

    public function __construct(private SiteFiles $site) {}

    /** @return array{int, string, array<string, string>} status, body and headers */
    public function answer(Request $request): array
    {
        try {
            [$status, $body, $headers] = $this->route($request, substr($request->path, strlen(self::PREFIX)));
        } catch (NotYours) {
            [$status, $body, $headers] = $this->notYours();
        } catch (PressAgain) {
            [$status, $body, $headers] = self::pressAgain();
        }

        return [$status, $body, $headers + $this->cors($request)];
    }

    /**
     * The file that `GET media/<id>/file?name=<stored name>` asks for, also one no visitor gets, such as a deleted one or
     * an old version, while its bytes are kept. A document's address has a readable name after `file/`, which only the
     * browser reads. It is for whoever is logged in. Every other request is answer()'s.
     *
     * @return string|array{int, string, array<string, string>}|null its path, the answer that refuses it, or null for another request
     */
    public function file(Request $request): string|array|null
    {
        if (preg_match('~\A' . self::PREFIX . 'media/([^/]+)/file(?:/[^/]+\.pdf)?\z~', $request->path, $match) !== 1 || !in_array($request->method, ['GET', 'HEAD'], true)) {
            return null;
        }
        parse_str($request->query, $query);
        [$id, $name] = [$match[1], is_string($query['name'] ?? null) ? $query['name'] : ''];
        $library = Library::of($this->site);
        $refused = $this->withSession($request, 'GET pages/{record}/file', $id, function (SiteFiles $site) use ($library, $id, $name): array {
            // What visitors get anyway, everyone may open. An old version is for who may change the file.
            $isCurrent = $library->holds($id) && $library->insteadOf($id, $name) === null;

            return $site->access?->mayChange($id) === true || ($isCurrent && $site->access?->mayUse($id)) ? [200, '', []] : $this->notYours();
        });

        return $refused[0] === 200 ? $library->stored($id, $name) ?? self::json(404, ['error' => 'Diese Datei gibt es nicht.']) : $refused;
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
        $page = $parts[0] === 'pages' && $route !== 'pages/order' ? $parts[1] ?? null : null;
        if ($page !== null && !Ids::isPage($page)) {
            return self::json(400, ['error' => 'Das ist keine Seiten-ID.']);
        }
        // A media file is edited through the same routes as a Page, under media/ and by its ID.
        $media = $parts[0] === 'media' && !in_array($route, ['media/publish', 'media/received', 'media/lost', ...FilesApi::ROUTES], true) ? $parts[1] ?? null : null;
        if ($media !== null && !Ids::isMedia($media)) {
            return self::json(400, ['error' => 'Das ist keine Datei-ID.']);
        }
        $accountId = $parts[0] === 'accounts' ? $parts[1] ?? null : null;
        if ($accountId !== null && !Ids::isAccount($accountId)) {
            return self::json(400, ['error' => 'Das ist keine Konto-ID.']);
        }
        $token = $accountId !== null && ($parts[2] ?? null) === 'tokens' ? $parts[3] ?? null : null;
        if ($token !== null && !Ids::isToken($token)) {
            return self::json(400, ['error' => 'Das ist keine Token-ID.']);
        }
        $snapshotToken = $parts[0] === 'snapshot-tokens' ? $parts[1] ?? null : null;
        if ($snapshotToken !== null && !Ids::isSnapshotToken($snapshotToken)) {
            return self::json(400, ['error' => 'Das ist keine Token-ID.']);
        }
        $scheduled = $parts[0] === 'scheduled' ? $parts[1] ?? null : null;
        if ($scheduled !== null && !Ids::isChangeSet($scheduled)) {
            return self::json(400, ['error' => 'Das ist keine ID einer Änderung.']);
        }
        // A set that is no ID is none that anybody finds.
        $set = $scheduled ?? (in_array($parts[0], ['drafts', 'proposals'], true) ? $parts[1] ?? null : null);
        $passkey = $parts[0] === 'passkeys' && ($parts[1] ?? 'options') !== 'options' ? $parts[1] : null;
        $previewLink = $page !== null && ($parts[2] ?? null) === 'preview-links' ? $parts[3] ?? null : null;
        if ($previewLink !== null && !Ids::is('pv', $previewLink)) {
            return self::json(400, ['error' => 'Das ist keine Link-ID.']);
        }
        $form = $parts[0] === 'forms' ? $parts[1] ?? null : null;
        $submission = $form !== null && ($parts[2] ?? null) === 'submissions' ? $parts[3] ?? null : null;
        if ($submission !== null && !Ids::is('fs', $submission)) {
            return self::json(400, ['error' => 'Das ist keine Nachrichten-ID.']);
        }
        if ($request->method === 'OPTIONS') {
            // A preflight carries no cookie. The CORS headers it gets decide whether the browser goes on.
            return [204, '', ['Cache-Control' => 'no-store']];
        }
        $shape = $parts;
        if ($page !== null || $accountId !== null) {
            $shape[1] = $page === null ? '{account}' : '{record}';
        }
        if ($media !== null) {
            // A file has its editing set and its versions, but no preview of its own and no preview links.
            if (preg_match('~\Ahistory(?:/\d+)?\z~', implode('/', array_slice($parts, 2))) !== 1 && !in_array(implode('/', array_slice($parts, 2)), ['', 'change-set', 'change-set/publish', 'change-set/schedule', 'change-set/resolve', 'change-set/discard', 'change-set/restore', 'revert', 'revert/cancel', 'file', 'version'], true)) {
                return self::json(404, ['error' => 'Diese Schnittstelle gibt es nicht.']);
            }
            $shape[0] = 'pages';
            $shape[1] = '{record}';
            $page = $media;
        }
        $version = $page !== null && ($parts[2] ?? null) === 'history' && preg_match('/\A\d{1,8}\z/', $parts[3] ?? '') === 1 ? (int) $parts[3] : null;
        if ($version !== null) {
            $shape[3] = '{seq}';
        }
        $deleted = $parts[0] === 'trash' ? $parts[1] ?? null : null;
        if ($deleted !== null) {
            if (!Ids::isPage($deleted) && !Ids::isMedia($deleted)) {
                return self::json(400, ['error' => 'Das ist keine ID einer Seite oder Datei.']);
            }
            $shape[1] = '{record}';
        }
        if ($token !== null) {
            $shape[3] = '{token}';
        }
        if ($snapshotToken !== null) {
            $shape[1] = '{token}';
        }
        if ($set !== null) {
            $shape[1] = '{set}';
            if (isset($shape[3])) {
                $shape[3] = $shape[2] === 'preview' ? '{page}' : '{link}';
            }
        }
        if ($passkey !== null) {
            $shape[1] = '{passkey}';
        }
        if ($previewLink !== null) {
            $shape[3] = '{link}';
        }
        if ($form !== null) {
            $shape[1] = '{form}';
        }
        if ($submission !== null) {
            $shape[3] = '{submission}';
        }

        $at = "$request->method " . implode('/', $shape);
        $right = Routes::RIGHTS[$at] ?? null;
        if ($right === null) {
            return self::json(404, ['error' => 'Diese Schnittstelle gibt es nicht.']);
        }
        if ($right === Right::Open) {
            return $this->open($request, $at);
        }
        $named = $accountId ?? $page ?? $deleted ?? $set ?? '';
        [$accountId, $page, $version, $deleted, $token, $snapshotToken, $set, $passkey, $previewLink, $form, $submission] = [(string) $accountId, (string) $page, (int) $version, (string) $deleted, (string) $token, (string) $snapshotToken, (string) $set, (string) $passkey, (string) $previewLink, (string) $form, (string) $submission];

        return $this->withSession($request, $at, $named, fn (SiteFiles $site, self $api, Account $account, Session $session, string $id): array => match ($at) {
            'POST password/change' => $api->changePassword($request, $account, $id),
            'PUT account/name' => $api->rename($request, $account, $session),
            'POST login/totp' => $api->logInWithCode($request, $account, $id),
            'GET session' => self::json(200, $api->describe($account, $session), $session->stage === Stage::Full && !EditButton::isMarked($request->cookie(EditButton::COOKIE), $id) ? ['Set-Cookie' => EditButton::mark($id, $session->expiresAt)] : []),
            'POST logout' => $api->logOut($account, $session, $id),
            'GET security' => $api->security($account),
            'POST totp' => $api->startTotp($account),
            'POST totp/confirm' => $api->confirmTotp($request, $account, $session, $id),
            'DELETE totp' => $api->removeFactor($account, static fn (Accounts $accounts): bool => $accounts->removeTotp($account->id)),
            'POST passkeys/options' => self::json(200, ['publicKey' => Passkeys::of($site)->registration($account)]),
            'POST passkeys' => $api->addPasskey($request, $account, $session, $id),
            'DELETE passkeys/{passkey}' => $api->removeFactor($account, static fn (Accounts $accounts): bool => $accounts->removePasskey($account->id, $passkey)),
            'GET schema' => self::json(200, $site->schema()->toDump()),
            'GET editors' => self::json(200, ['editors' => (object) EditorModules::of($site)->urls()]),
            'GET warnings' => self::json(200, ['warnings' => $api->warnings()]),
            'GET doctor' => $api->doctorReport(),
            'POST doctor' => self::json(200, $api->withBackup(Doctor::run($site, $request))),
            'GET history' => (new HistoryApi($site))->recent($request),
            'GET pages/{record}/leftovers' => (new SearchApi($site))->leftovers($request, self::author($account), $page),
            'GET pages/{record}/history' => (new HistoryApi($site))->versions($request, $page),
            'GET pages/{record}/history/{seq}' => (new HistoryApi($site))->version($page, $version),
            'GET pages/{record}/history/{seq}/preview' => (new HistoryApi($site))->preview($request, $account, $page, $version),
            'GET trash' => (new HistoryApi($site))->trash((new DraftsApi($site))->dropped($account)),
            'DELETE trash/{record}' => (new HistoryApi($site))->erase($deleted, self::author($account)),
            'POST trash/{record}' => (new HistoryApi($site))->bringBack($request, $deleted, self::author($account)),
            'GET search' => (new SearchApi($site))->find($request, self::author($account)),
            'GET pages' => $api->pages($account),
            'POST pages' => $api->create($request, $account),
            'POST pages/order' => $api->orderPages($request, $account),
            'GET media' => $api->media($account),
            // PUT, because PHP checks a POST body against `post_max_size`, 8 MB by default, before a
            // `.user.ini` could raise it, and its warning comes before the answer where a host shows errors.
            'PUT media' => $api->upload($request, $account),
            'POST media/publish' => $api->publishArriving($account),
            'POST media/lost' => $api->forgetLost($request, $account),
            'POST media/received' => $api->receivedFiles($request, $account),
            'POST media/deletion' => $api->changeFiles($request, $account, static fn (FilesApi $files): array => $files->delete($request)),
            'POST media/details' => $api->changeFiles($request, $account, static fn (FilesApi $files): array => $files->describe($request)),
            'POST pages/{record}/version' => $media === null ? self::json(404, ['error' => 'Diese Schnittstelle gibt es nicht.']) : (new FilesApi($site, self::author($account)))->bringBack($request, $media),
            'GET pages/{record}' => $media === null ? $api->page($account, $page) : $api->mediaFile($account, $media),
            'PUT pages/{record}/file' => $media === null ? self::json(404, ['error' => 'Diese Schnittstelle gibt es nicht.']) : $api->newVersion($request, $account, $media),
            'GET pages/{record}/preview' => (new DraftsApi($site))->preview($request, $account, self::author($account), $page),
            'GET pages/{record}/preview-links' => $api->previewLinks($account, $page),
            'POST pages/{record}/preview-links' => $api->createPreviewLink($account, $page),
            'DELETE pages/{record}/preview-links/{link}' => $api->revokePreviewLink($account, $page, $previewLink),
            'GET pages/{record}/change-set' => $api->editingSet($request, $account, $page),
            'PUT pages/{record}/change-set' => $api->autosave($request, $account, $page),
            'POST pages/{record}/change-set/publish' => $api->publish($request, $account, $page),
            'POST pages/{record}/change-set/schedule' => $api->schedule($request, $account, $page),
            'GET scheduled' => (new ScheduleApi($site))->list($account),
            'PUT scheduled/{set}' => (new ScheduleApi($site))->move($request, $account, $set),
            'POST scheduled/{set}/draft' => (new ScheduleApi($site))->takeBack($request, $account, $set),
            'POST pages/{record}/change-set/resolve' => $api->resolve($request, $account, $page),
            'POST pages/{record}/change-set/discard' => $api->discard($request, $account, $page),
            'POST pages/{record}/change-set/restore' => $api->restore($request, $account, $page),
            'POST pages/{record}/offline' => $api->takeOffline($request, $account, $page),
            'POST pages/{record}/delete' => $api->deletePage($request, $account, $page),
            'GET pages/{record}/revert' => (new HistoryApi($site))->undo($request, $page, self::author($account)),
            'POST pages/{record}/revert' => $api->revert($request, $account, $page),
            'POST pages/{record}/revert/cancel' => $api->cancelRevert($request, $account),
            'GET writing' => self::json(200, ['writing' => (new DraftsApi($site))->writing($account)]),
            'GET drafts/{set}', 'GET drafts/{set}/preview', 'GET drafts/{set}/online' => (new DraftsApi($site))->read($request, $account, array_slice($parts, 1)),
            // The colleague's own files go online for it, so that is done in their name.
            'POST drafts/{set}/take' => (new DraftsApi($site))->take($account, $set, $this->bring(...)),
            'GET proposals', 'GET proposals/{set}', 'GET proposals/{set}/preview/{page}', 'GET proposals/{set}/preview-links' => (new ProposalApi($site))->read($account, array_slice($parts, 1)),
            'POST proposals/{set}/accept', 'POST proposals/{set}/reject', 'POST proposals/{set}/resolve', 'POST proposals/{set}/preview-links', 'DELETE proposals/{set}/preview-links/{link}' => (new ProposalApi($site))->write($request, array_slice($parts, 1), self::author($account)),
            'GET accounts' => self::json(200, ['accounts' => array_map($api->describeEntry(...), Accounts::of($site)->list())]),
            'POST accounts' => $api->createAccount($request),
            'PUT accounts/{account}/role' => $api->changeRole($request, $account, $accountId),
            'POST accounts/{account}/disable' => $api->disable($account, $accountId),
            'POST accounts/{account}/enable' => $api->entry(Accounts::of($site)->enable($accountId)),
            'POST accounts/{account}/link' => $api->newLink($accountId),
            'DELETE accounts/{account}/link' => $api->entry(Accounts::of($site)->endLink($accountId)),
            'POST accounts/{account}/recover' => $api->recover($request, $account, $accountId),
            'GET accounts/{account}/tokens' => $api->tokens($accountId),
            'POST accounts/{account}/tokens' => $api->createToken($request, $account, $accountId),
            'PUT accounts/{account}/tokens/{token}' => $api->switchToken($request, $account, $accountId, $token),
            'DELETE accounts/{account}/tokens/{token}' => $api->revokeToken($accountId, $token),
            'GET snapshot-tokens' => self::json(200, ['tokens' => SnapshotTokens::of($site)->list()]),
            'POST snapshot-tokens' => $api->createSnapshotToken($request),
            'DELETE snapshot-tokens/{token}' => $api->revokeSnapshotToken($snapshotToken),
            'GET forms' => (new SubmissionsApi($site))->list(),
            'GET forms/{form}/export' => (new SubmissionsApi($site))->export($form),
            'PUT forms/{form}/retention' => $api->keepSubmissions($request, $form),
            'DELETE forms/{form}/submissions/{submission}' => (new SubmissionsApi($site))->delete($form, $submission),
            default => self::json(404, ['error' => 'Diese Schnittstelle gibt es nicht.']),
        });
    }

    /**
     * The routes that take nobody's session: logging in, and a password somebody has forgotten.
     *
     * @return array{int, string, array<string, string>}
     */
    private function open(Request $request, string $at): array
    {
        return match ($at) {
            'POST login' => $this->logIn($request),
            'POST password' => $this->setPassword($request),
            'POST password/link' => $this->readLink($request),
            // Whether the Site can mail a reset link at all, which says nothing about any account.
            'GET password/reset' => self::json(200, ['mail' => $this->site->config()->smtp !== null]),
            'POST password/reset' => $this->requestReset($request),
            'POST login/passkey/options' => self::json(200, ['publicKey' => Passkeys::of($this->site)->loginOptions()]),
            'POST login/passkey' => $this->logInWithPasskey($request),
            default => self::json(404, ['error' => 'Diese Schnittstelle gibt es nicht.']),
        };
    }

    /**
     * @param \Closure(FilesApi): array{int, string, array<string, string>} $change
     * @return array{int, string, array<string, string>}
     */
    private function changeFiles(Request $request, Account $account, \Closure $change): array
    {
        $this->bring(self::author($account), (string) $request->body);

        return $change(new FilesApi($this->site, self::author($account)));
    }

    /** @return array{int, string, array<string, string>} */
    private function schedule(Request $request, Account $account, string $page): array
    {
        $this->bring(self::author($account), (string) $this->editingSets()->of(self::author($account), $page)?->toJson());

        return (new ScheduleApi($this->site))->schedule($request, $account, $page);
    }

    /** @return array{int, string, array<string, string>} */
    private function keepSubmissions(Request $request, string $form): array
    {
        $input = self::input($request);

        return $input instanceof \stdClass ? (new SubmissionsApi($this->site))->keepFor($form, $input) : $input;
    }

    /**
     * What the panel warns about: the host the Site runs on, scheduled changes that can't go live, and a Page at the Site Fields' place.
     *
     * @return list<array<string, string>>
     */
    private function warnings(): array
    {
        $schema = $this->site->schema();
        $zone = $this->site->config()->zone;
        $warning = HtmlCache::of($this->site)?->apacheZone()->warning($zone);
        $overdue = array_map(static fn (array $set): array => [
            'code' => 'overdue',
            'message' => 'Eine geplante Änderung sollte seit ' . (new \DateTimeImmutable($set['publishAt']))->setTimezone($zone)->format('j.n.Y, G:i') . ' Uhr online sein, lässt sich aber nicht veröffentlichen.',
            'id' => $set['id'],
            'publishAt' => $set['publishAt'],
            'reason' => $set['code'],
        ], array_values(array_filter(Publish::of($this->site, $schema)->overdue(), fn (array $set): bool => $this->site->access?->mayChangeSet($set['id']) !== false)));
        if ($this->site->access?->isWhole() === false) {
            return $overdue;
        }

        $backup = LastBackup::of($this->site)->warning();

        return [...($warning === null ? [] : [$warning]), ...$overdue, ...$this->siteFieldsTaken(), ...($backup === null ? [] : [$backup])];
    }

    /** @return list<array<string, string>> the warning that a Page sits where the Site Fields go, which keeps them empty and out of the panel */
    private function siteFieldsTaken(): array
    {
        $label = $this->site->schema()->siteFields()?->label;
        $pages = $this->livePages();
        if ($label === null || $pages->pathOf(Page::SITE) !== null) {
            return [];
        }
        foreach ($pages->all($this->site->schema()) as $path => $page) {
            if (str_starts_with("$path/", Template::SITE . '/')) {
                $title = $page->field('title');
                $name = is_string($title) ? " „{$title}“" : '';

                return [[
                    'code' => 'siteFieldsTaken',
                    'message' => "Unter der Adresse /$path/ liegt die Seite$name. Diesen Platz braucht die Website für „{$label}“, also für Angaben wie die Telefonnummer. Sie bleiben leer, bis du der Seite eine andere Adresse gibst.",
                    'page' => $page->id,
                ]];
            }
        }

        return [];
    }

    /**
     * Creates an account from `{email, role?, name?}`, an editor's unless `role` says otherwise. A new admin
     * enrolls a second factor at their first login. The answer carries the one-time password link's
     * token, which the admin hands to its person; it appears nowhere else.
     *
     * @return array{int, string, array<string, string>}
     */
    private function createAccount(Request $request): array
    {
        $input = self::input($request);
        if (!$input instanceof \stdClass) {
            return $input;
        }
        [$email, $role] = [$input->email ?? null, $this->role($input->role ?? 'editor')];
        if (!is_string($email)) {
            return self::json(400, ['error' => 'Ein neues Konto braucht email.']);
        }
        if (is_array($role)) {
            return $role;
        }
        $name = is_string($input->name ?? '') ? Accounts::readName($input->name ?? '') : false;
        if ($name === false) {
            return self::json(400, ['error' => self::BAD_NAME]);
        }
        try {
            [$entry, $link] = Accounts::of($this->site)->invite($email, $role, $name);
        } catch (AccountTaken) {
            return self::json(409, ['error' => 'Für diese E-Mail-Adresse gibt es schon ein Konto.']);
        } catch (AccountError) {
            return self::json(400, ['error' => 'Das ist keine E-Mail-Adresse.']);
        }

        return self::json(201, ['account' => $this->describeEntry($entry), 'link' => $link->toJson()]);
    }

    /** @return 'admin'|'editor'|'areas'|array{int, string, array<string, string>} what an account may do, or the answer that there is no such thing on this Site */
    private function role(mixed $role): string|array
    {
        return match (true) {
            $role === 'areas' && $this->site->schema()->areas() === [] => self::json(400, ['error' => 'Diese Website hat keine Bereiche wie Nachrichten oder Termine.']),
            $role === 'admin', $role === 'editor', $role === 'areas' => $role,
            default => self::json(400, ['error' => 'role ist admin, editor oder areas.']),
        };
    }

    /**
     * Gives the account the role `{role}`, from its next request on. Someone who becomes an admin sets up a second
     * factor first, or gives the one they have: what they are logged in with now is worth no more than their password.
     * Preview links they made to what they may no longer change end, since they would show what others write there from now on.
     *
     * @return array{int, string, array<string, string>}
     */
    private function changeRole(Request $request, Account $caller, string $id): array
    {
        if ($caller->id === $id) {
            return self::json(409, ['error' => 'Was du selbst darfst, ändert jemand anderes, der Zugänge verwaltet.']);
        }
        $input = self::input($request);
        if (!$input instanceof \stdClass) {
            return $input;
        }
        $role = $this->role($input->role ?? null);
        if (is_array($role)) {
            return $role;
        }
        TestHooks::crashPoint('account');
        try {
            $entry = Accounts::of($this->site)->changeRole($id, $role);
        } catch (AccountError) {
            return self::json(409, ['error' => self::LAST_ADMIN]);
        }
        if ($entry !== null) {
            Sessions::of($this->site)->roleChanged($entry->account, SecondFactor::of($this->site)->afterPassword($entry->account));
            $access = Access::of($this->site, $entry->account);
            PreviewLinks::of($this->site)->endOf(self::author($entry->account), static fn (string $set): bool => $access->mayChangeSet($set) !== true);
        }

        return $this->entry($entry);
    }

    /**
     * Disables the account and ends every session it has, so its next request finds itself logged out, and the preview
     * links it made.
     *
     * @return array{int, string, array<string, string>}
     */
    private function disable(Account $caller, string $id): array
    {
        if ($caller->id === $id) {
            return self::json(409, ['error' => 'Deinen eigenen Zugang kannst du nicht beenden.']);
        }
        TestHooks::crashPoint('account');
        try {
            $entry = Accounts::of($this->site)->disable($id);
        } catch (AccountError) {
            return self::json(409, ['error' => self::LAST_ADMIN]);
        }
        if ($entry !== null) {
            Sessions::of($this->site)->endAllOf($id);
            PreviewLinks::of($this->site)->endOf(self::author($entry->account), static fn (): bool => true);
        }

        return $this->entry($entry);
    }

    /** @return array{int, string, array<string, string>} */
    private function newLink(string $id): array
    {
        try {
            $made = Accounts::of($this->site)->newLink($id);
        } catch (AccountError) {
            return self::json(409, ['error' => 'Dieser Zugang ist beendet. Lass die Person erst wieder zu.']);
        }
        if ($made === null) {
            return $this->entry(null);
        }
        [$entry, $link] = $made;

        return self::json(200, ['account' => $this->describeEntry($entry), 'link' => $link->toJson()]);
    }

    /**
     * Lets the person of another account back in who lost their phone. It hands over the account whole, so the
     * admin proves again who they are, as `refuseUnproven()` reads it. At once the account's password, second
     * factors, sessions and OAuth connections are gone, and the link in the answer is the only way in. It leads
     * to a new password, and an admin then enrolls a second factor before anything else, as after an invitation.
     *
     * @return array{int, string, array<string, string>}
     */
    private function recover(Request $request, Account $caller, string $id): array
    {
        if ($caller->id === $id) {
            return self::json(409, ['error' => 'Deinen eigenen Zugang änderst du unter „Für dich“.']);
        }
        $input = self::input($request);
        if (!$input instanceof \stdClass) {
            return $input;
        }
        $refused = $this->refuseUnproven($request, $input, $caller);
        if ($refused !== null) {
            return $refused;
        }
        try {
            $made = Accounts::of($this->site)->recover($id, $caller->id);
        } catch (AccountError) {
            return self::json(409, ['error' => 'Diese Person hat gerade keinen Zugang, den du zurücksetzen könntest.']);
        }
        if ($made === null) {
            return $this->entry(null);
        }
        Sessions::of($this->site)->endAllOf($id);
        Grants::of($this->site)->endAllOf($id);
        [$entry, $link] = $made;

        return self::json(200, ['account' => $this->describeEntry($entry), 'link' => $link->toJson()]);
    }

    /** @return array{int, string, array<string, string>} */
    private function entry(?AccountEntry $entry): array
    {
        return $entry === null ? self::json(404, ['error' => 'Dieses Konto gibt es nicht.']) : self::json(200, ['account' => $this->describeEntry($entry)]);
    }

    /** @return array<string, mixed> the account as an admin sees it, with who recovered it once someone did */
    private function describeEntry(AccountEntry $entry): array
    {
        return [
            ...$entry->toJson(),
            ...($entry->recovered === null ? [] : ['recovered' => ['at' => $entry->recovered['at'], 'by' => People::of($this->site)->who("user:{$entry->recovered['by']}")['name']]]),
        ];
    }

    /**
     * Whose link `{token}` is, so that the page it opens greets its person and says at once when the link no
     * longer works. The token comes in the body, which no log keeps, and reading uses nothing up. Whoever holds
     * it can set the password, so the name and address tell them nothing more.
     *
     * @return array{int, string, array<string, string>}
     */
    private function readLink(Request $request): array
    {
        $input = self::loginInput($request);
        if (!$input instanceof \stdClass) {
            return $input;
        }
        $account = is_string($input->token ?? null) ? Accounts::of($this->site)->linked($input->token) : null;

        return $account === null ? self::json(404, ['error' => self::LINK_INVALID]) : self::json(200, ['name' => $account->name, 'email' => $account->email]);
    }

    /**
     * Sets a password from `{token, password, name?}`, where the token comes from a password link, and logs
     * its person in. An empty name leaves the one they have. The account's other sessions end, as with every password change.
     *
     * @return array{int, string, array<string, string>}
     */
    private function setPassword(Request $request): array
    {
        $input = self::loginInput($request);
        if (!$input instanceof \stdClass) {
            return $input;
        }
        [$token, $password] = [$input->token ?? null, $input->password ?? null];
        if (!is_string($token) || !is_string($password)) {
            return self::json(400, ['error' => 'Das Passwort braucht token und password.']);
        }
        $name = is_string($input->name ?? '') ? Accounts::readName($input->name ?? '') : false;
        if ($name === false) {
            return self::json(400, ['error' => self::BAD_NAME]);
        }
        try {
            $account = Accounts::of($this->site)->setPassword($token, $password, $name);
        } catch (LinkInvalid) {
            return self::json(404, ['error' => self::LINK_INVALID]);
        } catch (AccountError) {
            return self::json(400, ['error' => 'Das Passwort braucht 12 bis 72 Zeichen. Umlaute zählen doppelt.']);
        }
        // A password link stands in for the password alone, so the second factor still comes after it.
        return $this->passwordChanged($account, $request->cookie(self::COOKIE), SecondFactor::of($this->site)->afterPassword($account));
    }

    /**
     * Gives the person of the session the name `{name}`, which colleagues see, or none when it is empty.
     *
     * @return array{int, string, array<string, string>}
     */
    private function rename(Request $request, Account $account, Session $session): array
    {
        $input = self::input($request);
        if (!$input instanceof \stdClass) {
            return $input;
        }
        $name = is_string($input->name ?? null) ? Accounts::readName($input->name) : false;
        if ($name === false) {
            return self::json(400, ['error' => self::BAD_NAME]);
        }
        $renamed = Accounts::of($this->site)->rename($account->id, $name);

        return $renamed === null ? $this->entry(null) : self::json(200, $this->describe($renamed->account, $session));
    }

    /**
     * Ends everything the old password opened, every session and every OAuth connection's refresh
     * token, and starts a fresh session for this device in place of $sessionId, at $stage.
     *
     * @return array{int, string, array<string, string>}
     */
    private function passwordChanged(Account $account, string $sessionId, Stage $stage): array
    {
        $sessions = Sessions::of($this->site);
        $sessions->endAllOf($account->id);
        $sessions->end($sessionId);
        Grants::of($this->site)->endAllOf($account->id);

        return $this->started($account, $stage);
    }

    /**
     * Mails a reset link for `{email}` when an active or invited account has that address. The answer
     * is the same whether one does or not, and the mail goes out after it, so the time it takes
     * tells nothing either.
     *
     * @return array{int, string, array<string, string>}
     */
    private function requestReset(Request $request): array
    {
        $input = self::loginInput($request);
        if (!$input instanceof \stdClass) {
            return $input;
        }
        $email = $input->email ?? null;
        if (!is_string($email)) {
            return self::json(400, ['error' => 'Das Zurücksetzen braucht email.']);
        }
        try {
            Throttle::resets($this->site)->attempt(Accounts::normalize($email), $request->address, function () use ($email): ?\stdClass {
                // Without a mailbox the link would reach no one.
                $made = $this->site->config()->smtp === null ? null : Accounts::of($this->site)->resetLink($email);
                if ($made !== null) {
                    Mailer::of($this->site)->sendAfterTheAnswer($this->resetMail(...$made));
                }

                return null;
            });
        } catch (TooManyFailures $e) {
            return self::json(429, ['error' => 'Zu viele Anfragen. Versuch es in ein paar Minuten noch einmal.'], ['Retry-After' => (string) $e->retryAfterSeconds]);
        }

        return [202, '', ['Cache-Control' => 'no-store']];
    }

    private function resetMail(Account $account, PasswordLink $link): Message
    {
        $config = $this->site->config();
        // From the config alone, never from the request: a forged Host must not reach the mail.
        $url = $config->origin() . '/panel/#/neues-passwort/' . $link->token;

        return new Message($account->email, 'Passwort zurücksetzen', <<<TEXT
            Hallo,

            für dein Konto bei {$config->hosts[0]} wurde ein neues Passwort angefordert. Mit diesem Link legst du es fest:

            $url

            Der Link gilt 30 Minuten und nur einmal. Wenn du kein neues Passwort angefordert hast, kannst du diese E-Mail ignorieren. Dein bisheriges Passwort gilt dann weiter.
            TEXT);
    }

    /**
     * Changes the session's password from `{current, password}`, ends every session of the account,
     * and starts a fresh one for this device.
     *
     * @return array{int, string, array<string, string>}
     */
    private function changePassword(Request $request, Account $account, string $sessionId): array
    {
        $input = self::input($request);
        if (!$input instanceof \stdClass) {
            return $input;
        }
        [$current, $password] = [$input->current ?? null, $input->password ?? null];
        if (!is_string($current) || !is_string($password)) {
            return self::json(400, ['error' => 'Das Ändern braucht current und password.']);
        }
        $accounts = Accounts::of($this->site);
        try {
            // On the login's counters: guessing the current password is guessing a login.
            $changed = Throttle::of($this->site)->attempt($account->email, $request->address, static fn (): ?Account => $accounts->changePassword($account->id, $current, $password));
        } catch (TooManyFailures $e) {
            return self::json(429, ['error' => 'Zu viele Fehlversuche. Versuch es in ein paar Minuten noch einmal.'], ['Retry-After' => (string) $e->retryAfterSeconds]);
        } catch (AccountError) {
            return self::json(400, ['error' => 'Das neue Passwort braucht 12 bis 72 Zeichen. Umlaute zählen doppelt.']);
        }
        if ($changed === null) {
            return self::json(403, ['error' => 'Dein bisheriges Passwort stimmt nicht.']);
        }
        // The session that changed it had finished its login.
        return $this->passwordChanged($changed, $sessionId, Stage::Full);
    }

    /** @return array{int, string, array<string, string>} */
    private function doctorReport(): array
    {
        $report = Doctor::report($this->site);

        return $report === null ? self::json(404, ['error' => 'Der Doctor-Check ist noch nicht gelaufen.']) : self::json(200, $this->withBackup($report));
    }

    /**
     * The doctor's report with when the last backup was stored as of now, since the report may be months old.
     *
     * @param array<string, mixed> $report
     * @return array<string, mixed>
     */
    private function withBackup(array $report): array
    {
        return $report + ['backupStoredAt' => LastBackup::of($this->site)->storedAt()];
    }

    /** @return array{int, string, array<string, string>} */
    private function tokens(string $accountId): array
    {
        $owner = $this->tokenOwner($accountId);
        if (!$owner instanceof AccountEntry) {
            return $owner;
        }

        return self::json(200, ['tokens' => $this->describeTokens($owner, AssistantTokens::of($this->site)->ofAccount($accountId))]);
    }

    /**
     * @param list<AssistantToken> $tokens of the account $owner
     * @return list<array<string, mixed>> the tokens as the panel shows them
     */
    private function describeTokens(AccountEntry $owner, array $tokens): array
    {
        $uses = AssistantTokens::of($this->site);
        $renewable = Grants::of($this->site)->renewableUntil();

        return array_map(static function (AssistantToken $token) use ($owner, $uses, $renewable): array {
            // An access token lasts an hour, but the connection as long as its client can renew it.
            $renews = isset($renewable[$token->id]) ? gmdate('Y-m-d\TH:i:s\Z', $renewable[$token->id]) : null;

            return $token->toJson($uses->lastUsedAt($token), max($token->expiresAt, $renews), $owner->status === 'disabled');
        }, $tokens);
    }

    /**
     * Creates an Assistant token from `{name, publish?}`. One that may publish also takes what
     * refusePublishing() asks for. The answer is the only place the token ever appears.
     *
     * @return array{int, string, array<string, string>}
     */
    private function createToken(Request $request, Account $caller, string $accountId): array
    {
        $owner = $this->tokenOwner($accountId);
        if (!$owner instanceof AccountEntry) {
            return $owner;
        }
        if ($owner->status !== 'active') {
            return self::json(409, ['error' => 'Einen Zugang bekommt nur ein aktives Konto.']);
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
        $refused = $publish ? $this->refusePublishing($request, $input, $caller, $accountId) : null;
        if ($refused !== null) {
            return $refused;
        }
        [$secret, $token] = AssistantTokens::of($this->site)->create($owner->account, trim($name), $publish);

        return self::json(201, ['token' => $this->describeTokens($owner, [$token])[0], 'secret' => $secret]);
    }

    /**
     * Sets a token's publish switch from `{publish}`. Switching it off takes nothing more; switching
     * it on also takes what refusePublishing() asks for.
     *
     * @return array{int, string, array<string, string>}
     */
    private function switchToken(Request $request, Account $caller, string $accountId, string $id): array
    {
        $owner = $this->tokenOwner($accountId);
        if (!$owner instanceof AccountEntry) {
            return $owner;
        }
        $input = self::input($request);
        if (!$input instanceof \stdClass) {
            return $input;
        }
        $publish = $input->publish ?? null;
        if (!is_bool($publish)) {
            return self::json(400, ['error' => 'publish ist true oder false.']);
        }
        $refused = $publish ? $this->refusePublishing($request, $input, $caller, $accountId) : null;
        if ($refused !== null) {
            return $refused;
        }
        $token = AssistantTokens::of($this->site)->setPublish($accountId, $id, $publish);

        return $token === null ? self::json(404, ['error' => 'Diesen Zugang gibt es nicht mehr.']) : self::json(200, ['token' => $this->describeTokens($owner, [$token])[0]]);
    }

    /**
     * Whether $caller may let an Assistant publish in the name of the account. Only the account's own
     * person may, and they prove again who they are.
     *
     * @return ?array{int, string, array<string, string>} the answer that refuses, or null when they may
     */
    private function refusePublishing(Request $request, \stdClass $input, Account $caller, string $accountId): ?array
    {
        if ($caller->id !== $accountId) {
            return self::json(403, ['error' => 'Das Veröffentlichen erlaubt nur die Person, der der Zugang gehört.']);
        }

        return $this->refuseUnproven($request, $input, $caller);
    }

    /**
     * Whether $caller proves again who they are, so that a session left open is not enough: with `password`,
     * and `code` when the account has a second factor, or with a passkey's `credential`.
     *
     * @return ?array{int, string, array<string, string>} the answer that refuses, or null when they do
     */
    private function refuseUnproven(Request $request, \stdClass $input, Account $caller): ?array
    {
        if (isset($input->credential)) {
            return Passkeys::of($this->site)->logIn($input->credential)?->id === $caller->id ? null : self::json(403, ['error' => 'Mit diesem Passkey klappt die Bestätigung nicht.']);
        }
        $password = is_string($input->password ?? null) ? $input->password : '';
        $code = is_string($input->code ?? null) ? $input->code : '';
        $factor = SecondFactor::of($this->site);
        $accounts = Accounts::of($this->site);
        try {
            // On the login's counters: guessing the password here is guessing a login.
            if (Throttle::of($this->site)->attempt($caller->email, $request->address, static fn (): ?Account => $accounts->logIn($caller->email, $password)) === null) {
                return self::json(403, ['error' => 'Dein Passwort stimmt nicht.']);
            }
            if ($factor->afterPassword($caller) !== Stage::Full && !$factor->code($caller, $code, $request->address)) {
                return self::json(403, ['error' => self::CODE_FAILED]);
            }
        } catch (TooManyFailures $e) {
            return self::json(429, ['error' => 'Zu viele Fehlversuche. Versuch es in ein paar Minuten noch einmal.'], ['Retry-After' => (string) $e->retryAfterSeconds]);
        }

        return null;
    }

    /**
     * Creates a snapshot token from `{name}`. The answer is the only place the token ever appears.
     *
     * @return array{int, string, array<string, string>}
     */
    private function createSnapshotToken(Request $request): array
    {
        $input = self::input($request);
        if (!$input instanceof \stdClass) {
            return $input;
        }
        $name = $input->name ?? null;
        if (!is_string($name) || trim($name) === '' || mb_strlen($name) > 80) {
            return self::json(400, ['error' => 'Ein Token braucht einen Namen mit bis zu 80 Zeichen.']);
        }
        [$secret, $token] = SnapshotTokens::of($this->site)->create(trim($name));

        return self::json(201, ['token' => $token->toJson(null), 'secret' => $secret]);
    }

    /** @return array{int, string, array<string, string>} */
    private function revokeSnapshotToken(string $id): array
    {
        $token = SnapshotTokens::of($this->site)->revoke($id);

        return $token === null ? self::json(404, ['error' => 'Dieses Token gibt es nicht.']) : self::json(200, ['token' => $token]);
    }

    /** @return array{int, string, array<string, string>} */
    private function revokeToken(string $accountId, string $id): array
    {
        $owner = $this->tokenOwner($accountId);
        if (!$owner instanceof AccountEntry) {
            return $owner;
        }
        $token = AssistantTokens::of($this->site)->revoke($accountId, $id);

        return $token === null
            ? self::json(404, ['error' => 'Dieses Token gibt es nicht.'])
            : self::json(200, ['token' => $this->describeTokens($owner, [$token])[0]]);
    }

    /** @return AccountEntry|array{int, string, array<string, string>} the account whose tokens these are, a disabled one too, or the answer that there is none */
    private function tokenOwner(string $accountId): AccountEntry|array
    {
        return Accounts::of($this->site)->entryOf($accountId) ?? self::json(404, ['error' => 'Dieses Konto gibt es nicht.']);
    }

    /**
     * Gives the Pages of one folder the order of `{under, pages}`, live at once: `under` is the folder,
     * null for the top, and `pages` every Page in it but the home Page and those listed by a date. "Rückgängig" reverts the answer's
     * `id` through any Page.
     *
     * @return array{int, string, array<string, string>}
     */
    private function orderPages(Request $request, Account $account): array
    {
        $input = self::input($request);
        if (!$input instanceof \stdClass) {
            return $input;
        }
        $under = $input->under ?? null;
        $sent = is_array($input->pages ?? null) ? array_values($input->pages) : null;
        $pages = array_values(array_filter($sent ?? [], static fn (mixed $id): bool => is_string($id) && Ids::isPage($id)));
        if (!($under === null || (is_string($under) && Pages::isPath($under))) || $pages !== $sent) {
            return self::json(400, ['error' => 'Die Reihenfolge braucht under, einen Ordner oder null, und pages, die IDs seiner Seiten.']);
        }
        $answer = (new PageOrder($this->site->content, $this->site->schema(), Publish::of($this->site, $this->site->schema(), AfterTheAnswer::index(...))))(self::author($account), $under, $pages);

        return match ($answer['result']) {
            'unchanged' => self::json(200, $answer),
            'otherPages' => self::json(409, ['error' => 'Inzwischen gibt es hier andere Seiten. Schau dir die Liste an und versuch es noch einmal.', 'code' => 'otherPages', 'pages' => $answer['pages']]),
            default => self::published($answer),
        };
    }

    /**
     * The live Pages, and among them the Pages the editor creates, which are not live yet, in order:
     * Pages::inOrder(). The Page of the Site Fields comes apart from them, as `site`. Each carries the
     * editor's draft of it if there is one, and one of an Area what its list shows. The editor's drafts that
     * were discarded or taken over lately come along, so the panel tells them, and so do everyone's drafts (DraftsApi).
     * `team` tells whether anyone else can log in, so whether there is somebody to say something about.
     * `today` is the day on the Site's clock, which tells what is still to come. A Page the person may not change is there
     * when visitors see it, since a link can lead to it, and says `readOnly`.
     *
     * @return array{int, string, array<string, string>}
     */
    private function pages(Account $account): array
    {
        $sets = $this->editingSets();
        $sets->discardOld();
        $drafts = $sets->drafts(self::author($account));
        $pages = $this->livePages();
        $schema = $this->site->schema();
        $entries = new AreaEntries($schema, Library::of($this->site));
        $summary = static function (string $id, string $path, Page $page) use ($schema, $entries): array {
            $title = $page->field('title');
            // What its Template lists it by, null while it is empty. Only such a Page has the key.
            $listedBy = $schema->template($page->template)?->dateField();
            $date = $listedBy === null ? [] : ['date' => $page->field($listedBy)];

            $inMenu = $schema->template($page->template)?->isInMenu($page);
            $hasCard = $schema->template($page->template)?->hasCard($page);

            return ['id' => $id, 'path' => $path, 'template' => $page->template, 'status' => $page->status, 'title' => is_string($title) ? $title : null] + ($inMenu === null ? [] : ['inMenu' => $inMenu]) + ($hasCard === null ? [] : ['hasCard' => $hasCard]) + $date + $entries->of($page) + ['sections' => LinkableSections::of($page, $schema)];
        };
        // How much there is to translate on each Page, once the editor's draft of it is published.
        $translations = static fn (Page $page, ?ChangeSet $set = null): array => ['translations' => (object) Translations::counts($sets->translationStates($page, $set))];
        $tree = UrlTree::of($this->site);
        // Where visitors find the Page, by language; empty while they can't.
        $urls = static fn (string $path, Page $page): array => ['urls' => (object) ($page->status === 'draft' ? [] : $tree->urls($path))];
        $access = $this->site->access;
        $readOnly = static fn (string $template): array => $access?->mayCreate($template) === false ? ['readOnly' => true] : [];
        $siteFields = null;
        if ($schema->siteFields() !== null && $pages->pathOf(Page::SITE) !== null) {
            $page = $pages->get(Page::SITE);
            $draft = $readOnly(Template::SITE) === [] ? $drafts[Page::SITE] ?? null : null;
            // Its preview is the home Page, so that is where to see it online.
            $siteFields = $readOnly(Template::SITE) + ['title' => $schema->siteFields()->label] + $summary(Page::SITE, Template::SITE, $page)
                + ['urls' => (object) $tree->urls('home')] + $translations($page, $draft) + $this->draft($sets, $draft);
        }
        // Who may not change a Page that is online still links to it.
        $live = $all = array_filter($pages->all($schema), static fn (Page $page): bool => $access?->mayRead($page) !== false);
        $created = [];
        foreach ($sets->created(self::author($account)) as $id => [$path, $page]) {
            if ($readOnly($page->template) !== []) {
                continue;
            }
            $all[$path] ??= $page;
            $created[$path][] = $summary($id, $path, $page) + ['urls' => new \stdClass()] + $translations($page) + ['created' => true] + $this->draft($sets, $drafts[$id] ?? null);
        }
        $list = [];
        foreach (Pages::inOrder($all, $schema) as $path => $page) {
            if (isset($live[$path])) {
                $path = (string) $path;
                $isTheirs = $readOnly($page->template) === [];
                $draft = $isTheirs ? $drafts[$page->id] ?? null : null;
                $list[] = $summary($page->id, $path, $page) + $urls($path, $page) + $translations($page, $draft) + $this->draft($sets, $draft) + $readOnly($page->template);
            }
            array_push($list, ...$created[$path] ?? []);
        }
        $discarded = array_map(fn (ChangeSet $set): array => [
            'id' => $set->id,
            'page' => $set->record(),
            'title' => $sets->titleOf($set),
            'changes' => count($sets->shown($set)),
            'updatedAt' => $set->updatedAt(),
            'discardedAt' => $set->rejectedAt(),
            // Who took it over, when it didn't just lie too long.
            'by' => $set->wasTaken() ? People::of($this->site)->who((string) $set->rejectedBy())['name'] : null,
        ], array_values(array_filter($sets->discarded(self::author($account)), static fn (ChangeSet $set): bool => $access?->covers($set->changes) !== false)));

        return self::json(200, [
            'pages' => $list,
            'site' => $siteFields,
            'discarded' => $discarded,
            'drafts' => (new DraftsApi($this->site))->all($account),
            'team' => count(array_filter(Accounts::of($this->site)->list(), static fn (AccountEntry $entry): bool => $entry->status === 'active')) > 1,
            'today' => $this->site->now()->format('Y-m-d'),
            'documents' => $this->hasDocuments(),
        ]);
    }

    /** @return array{int, string, array<string, string>} */
    private function page(Account $account, string $id): array
    {
        $pages = $this->livePages();
        $sets = $this->editingSets();
        $sets->discardOld();
        $revert = array_values(array_filter($this->reverts($sets)->on(self::author($account), $id), fn (ChangeSet $set): bool => $this->site->access?->covers($set->changes) !== false))[0] ?? null;
        $editing = [
            'changeSet' => $this->changeSet($sets, $id, $sets->of(self::author($account), $id)),
            ...$this->translations($sets, $account, $id),
            'revert' => $revert === null ? null : $this->revertView($sets, $id, $revert),
            ...$this->beside($account, $id),
            ...$this->closed($sets, $account, $id),
        ];
        $path = $pages->pathOf($id);
        if ($path !== null) {
            $page = $pages->get($id);
            $cameFrom = $page->status === 'draft' ? ['cameFrom' => PageOffline::cameFrom(new History($this->site, Publish::of($this->site, $this->site->schema(), AfterTheAnswer::index(...))), $id)] : [];

            return self::json(200, ['path' => $path, 'page' => Json::decode($page->toJson())] + $editing + $cameFrom);
        }
        $created = $sets->created(self::author($account))[$id] ?? null;
        if ($created === null) {
            return self::json(404, ['error' => 'Diese Seite gibt es nicht.']);
        }

        return self::json(200, ['path' => $created[0], 'page' => Json::decode($created[1]->toJson())] + $editing + ['created' => true]);
    }

    /**
     * The files the editor's draft of the Page shows whose texts are not theirs, since somebody else's Page has them
     * too. What the draft says about one goes no further, and the panel shows it to them once more.
     *
     * @return array{closed?: list<string>}
     */
    private function closed(EditingChangeSets $sets, Account $account, string $page): array
    {
        $access = $this->site->access;
        if ($access === null || $access->isWhole()) {
            return [];
        }
        $shown = $sets->preview(self::author($account), $page);
        $files = $shown === null ? [] : array_map(strval(...), array_keys(Uses::inPage($shown)));
        $closed = array_values(array_filter($files, static fn (string $file): bool => $access->mayChange($file) === false));

        return $closed === [] ? [] : ['closed' => $closed];
    }

    /**
     * The state of each Translation the Page needs, by language and Field path, once the editor's set
     * is published: what the panel marks and lists. A media file has none here.
     *
     * @return array{translations?: \stdClass}
     */
    private function translations(EditingChangeSets $sets, Account $account, string $record): array
    {
        $page = Ids::isMedia($record) ? null : $sets->preview(self::author($account), $record);

        return $page === null ? [] : ['translations' => (object) array_map(static fn (array $states): \stdClass => (object) $states, $sets->translationStates($page))];
    }

    /**
     * The answer when a template cannot render a preview: that nothing is lost, and who can fix it. An
     * admin also reads the file and the line, as `check` names them. The reason itself goes to the error
     * log alone, since it may name folders of the host.
     *
     * @param string $saved the sentence that says what is safe
     * @param array<string, string> $headers
     * @return array{int, string, array<string, string>}
     */
    public static function noPreview(\Throwable $e, Account $account, SiteFiles $site, string $saved, array $headers): array
    {
        error_log("Leporello: a preview failed: $e");
        $where = $account->role === 'admin' ? Check::where($e, $site->code) : null;
        $hint = $account->role !== 'admin' ? '' : '<p>Für die Technik: Der Fehler ' . ($where === null ? '' : 'liegt bei <code>' . htmlspecialchars($where) . '</code>. Der Grund ') . 'steht im Fehlerprotokoll der Website.</p>';

        return [422, '<!doctype html><html lang="de"><meta charset="utf-8"><title>Keine Vorschau</title>'
            . '<body style="margin:0;padding:24px;font:16px/1.5 system-ui,sans-serif;overflow-wrap:anywhere">'
            . "<p><strong>Diese Seite lässt sich gerade nicht anzeigen.</strong></p><p>$saved Der Fehler liegt in der Technik der Website, nicht bei dir. Beheben kann ihn, wer eure Website betreut: Sag dort Bescheid, welche Seite es ist.</p>$hint</body></html>", $headers];
    }

    /**
     * The living preview links to the editor's draft of the Page, with what they wrote about the files it shows. None without a draft.
     *
     * @return array{int, string, array<string, string>}
     */
    private function previewLinks(Account $account, string $page): array
    {
        return self::json(200, ['links' => array_map(fn (PreviewLink $link): array => Preview::linked($this->site, $link), PreviewLinks::of($this->site)->to($page, self::author($account))), 'team' => $this->team($account, $page)]);
    }

    /** @return list<string> the names of everyone else who can log in and may change the Page, so sees its drafts on the start page */
    private function team(Account $account, string $page): array
    {
        $others = array_filter(Accounts::of($this->site)->list(), fn (AccountEntry $entry): bool => $entry->status === 'active' && $entry->account->id !== $account->id && Access::of($this->site, $entry->account)->mayChange($page) === true);
        $names = array_values(array_map(static fn (AccountEntry $entry): string => $entry->account->displayName(), $others));
        sort($names, SORT_LOCALE_STRING);

        return $names;
    }

    /**
     * A new preview link to the editor's draft of the Page.
     *
     * @return array{int, string, array<string, string>}
     */
    private function createPreviewLink(Account $account, string $page): array
    {
        $set = $this->editingSets()->of(self::author($account), $page);
        if ($set === null) {
            return self::json(409, ['error' => 'Hier gibt es noch nichts Unveröffentlichtes zu zeigen.', 'code' => 'noDraft']);
        }
        $this->bring(self::author($account), $set->toJson());

        return self::json(201, ['link' => Preview::linked($this->site, PreviewLinks::of($this->site)->create($set, self::author($account), $page))]);
    }

    /** @return array{int, string, array<string, string>} the links that remain */
    private function revokePreviewLink(Account $account, string $page, string $id): array
    {
        if (!PreviewLinks::of($this->site)->revoke($id, $page, self::author($account))) {
            return self::json(404, ['error' => 'Diesen Vorschau-Link gibt es nicht.']);
        }

        return $this->previewLinks($account, $page);
    }

    /**
     * The editor's draft of a Page as the list of Pages shows it: how many changes the editor sees in
     * it, and how many whole days since it was last saved.
     *
     * @return array{draft?: array{changes: int, days: ?int}}
     */
    private function draft(EditingChangeSets $sets, ?ChangeSet $set): array
    {
        return $set === null ? [] : ['draft' => ['changes' => count($sets->shown($set)), 'days' => EditingChangeSets::days($set->updatedAt())]];
    }

    /**
     * Starts the editor's editing Change set that creates a Page from `{template, path, fields}`, with
     * each Field empty but those `fields` sets. The new Page's ID is the server's.
     *
     * @return array{int, string, array<string, string>}
     */
    private function create(Request $request, Account $account): array
    {
        $input = self::input($request);
        if (!$input instanceof \stdClass) {
            return $input;
        }
        [$template, $path, $fields] = [$input->template ?? null, $input->path ?? null, $input->fields ?? new \stdClass()];
        if (!is_string($template) || !is_string($path) || !$fields instanceof \stdClass) {
            return self::json(400, ['error' => 'Eine neue Seite braucht template, path und fields.']);
        }
        $edits = [];
        foreach (get_object_vars($fields) as $field => $after) {
            $edits[] = ['field' => (string) $field, 'lang' => null, 'before' => null, 'after' => $after];
        }
        $sets = $this->editingSets();
        if ($this->site->access?->mayCreate($template) === false) {
            throw new NotYours("$account->id may not create a Page from the Template $template.");
        }
        $saved = $sets->create(self::author($account), $template, $path, $edits, $this->site->now());
        if ($saved['result'] !== 'saved' || $saved['changeSet'] === null) {
            return self::invalid($saved['problems'] ?? []);
        }
        $set = $saved['changeSet'];

        return self::json(201, ['id' => $set->record(), 'changeSet' => $this->changeSet($sets, (string) $set->record(), $set)]);
    }

    /** Whether the library holds a PDF, so that the start page has all its tasks at once and not after the whole library. */
    private function hasDocuments(): bool
    {
        $library = Library::of($this->site);
        foreach ($library->ids() as $id) {
            if ($library->get($id)?->file()['type'] === 'application/pdf') {
                return true;
            }
        }

        return false;
    }

    /**
     * The library's files, newest first, for an image Field to pick from and for the library to list: each with the
     * Pages that use it, since when its version is online (null when nothing says), and the editor's draft of it if there is one. `maxBytes` says how large an
     * upload of each kind may be, so the panel tells the person before it sends one. A file the person may not change is
     * there to be used, when visitors see it, and says `readOnly`.
     *
     * @return array{int, string, array<string, string>}
     */
    private function media(Account $account): array
    {
        $uses = $this->uses();
        $sets = $this->editingSets();
        $drafts = $sets->drafts(self::author($account));
        // What the person is sending is theirs to use before the last file is there and all go live.
        $arriving = $sets->arriving(self::author($account));
        $library = Publish::of($this->site, $this->site->schema())->media()->library($arriving)->forPanel();
        $access = $this->site->access;
        $live = $this->livePages();
        $pages = array_filter($live->all($this->site->schema()), static fn (Page $page): bool => $access?->mayRead($page) !== false);
        $since = new Replacements($this->site);
        // A logo that its partner's name describes wherever it stands waits for no description.
        $described = (new Shapes(Renderer::dump($this->site->schema())))->described(array_column([...array_values($pages), ...($live->pathOf(Page::SITE) === null ? [] : [$live->get(Page::SITE)])], null, 'id'), $uses);
        $media = [];
        foreach (array_reverse(array_unique([...$library->ids(), ...array_column($arriving, 'page')])) as $id) {
            $file = $library->get($id);
            if ($file !== null) {
                $media[] = self::mediaEntry($library, $file) + ['uses' => $this->usedOn($pages, $uses[$id] ?? []), 'since' => $since->of($id)] + ($access?->mayChange($id) === false ? ['readOnly' => true] : $this->draft($sets, $drafts[$id] ?? null)) + (isset($described[$id]) ? ['described' => true] : []);
            }
        }

        // A thousand files make 600 KB of JSON that shrinks to a tenth, and not every host compresses what PHP answers.
        ini_set('zlib.output_compression', '1');

        return self::json(200, ['media' => $media, 'maxBytes' => Doctor::uploadLimits($this->site)]);
    }

    /**
     * One file as the library edits it: its record, its metadata Fields as the Formular shows them,
     * the Pages that use it, every version whose bytes are kept, and the editor's editing set for it.
     * Its alt text is required when a Page shows it where the Schema requires alt text.
     *
     * @return array{int, string, array<string, string>}
     */
    private function mediaFile(Account $account, string $id): array
    {
        $this->bring(self::author($account), $id);
        $library = Library::of($this->site)->forPanel();
        $file = $library->get($id);
        if ($file === null) {
            return self::json(404, ['error' => 'Diese Datei gibt es nicht.']);
        }
        $sets = $this->editingSets();
        $sets->discardOld();
        $revert = array_values(array_filter($this->reverts($sets)->on(self::author($account), $id), fn (ChangeSet $set): bool => $this->site->access?->covers($set->changes) !== false))[0] ?? null;
        // Only a photo has a description and shapes, and both ask the whole Site.
        $isImage = Upload::kind($file->file()['type']) === 'image';
        $requireAlt = $isImage && array_filter(
            Publish::of($this->site, $this->site->schema())->problemsOf([new FieldChange($id, 'alt', null, $file->field('alt'), null)]),
            static fn (array $problem): bool => $problem['code'] === 'altRequired',
        ) !== [];
        $fields = array_map(
            static fn (Field $field): array => $field->toDump() + ($requireAlt && $field->name === 'alt' ? ['required' => true] : []),
            array_values(MediaFile::fieldsOf($file)),
        );

        $set = $sets->of(self::author($account), $id);
        $next = $set === null ? null : $sets->exchanges($set);
        $files = new FilesApi($this->site, self::author($account));

        return self::json(200, [
            'media' => self::mediaEntry($library, $file),
            'record' => $file->decoded(),
            'fields' => $fields,
            'uses' => $this->usedWith($id),
            'versions' => array_map(static fn (array $entry): array => $entry + $library->urls($id, $entry['version']), $files->versions($id)),
            'shapes' => $isImage ? $this->shapes($id) : [],
            'next' => $next === null ? null : ['version' => $next, 'called' => $library->nameOf($id, $next['name'])] + $library->urls($id, $next),
            'changeSet' => $this->changeSet($sets, $id, $set),
            'revert' => $revert === null ? null : $this->revertView($sets, $id, $revert),
            ...$this->beside($account, $id),
        ]);
    }

    /** @return list<array{page: string, path: string, title: ?string, says: list<array{field: string, text: string}>}> the Pages the file is on, each with what it says beside it */
    private function usedWith(string $id): array
    {
        $pages = $this->livePages();
        $text = new PageText(Renderer::dump($this->site->schema()), forTeam: true);

        return array_map(
            static fn (array $use): array => $use + ['says' => $text->beside($pages->get($use['page']), $id)],
            $this->usedOn($pages->all($this->site->schema()), $this->uses()[$id] ?? []),
        );
    }

    /** @return list<string> the shapes the Site cuts the photo to on the Pages that use it, by name */
    private function shapes(string $id): array
    {
        $pages = $this->livePages();
        $on = array_unique(array_column($this->uses()[$id] ?? [], 'page'));

        return (new Shapes(Renderer::dump($this->site->schema())))->of($id, array_map($pages->get(...), array_values(array_filter($on, static fn (string $page): bool => $pages->pathOf($page) !== null))));
    }

    /**
     * Where each file is used, brought up to the log's head under the Site lock.
     *
     * @return array<string, list<array{page: string, field: string, lang?: string}>>
     */
    private function uses(): array
    {
        $uses = new Uses($this->site->content, new AtomicFiles("{$this->site->content}/.changes/tmp"));

        return Publish::of($this->site, $this->site->schema(), AfterTheAnswer::index(...))->hold(static fn (): array => $uses->refresh())['uses'];
    }

    /**
     * The Pages a file's uses are on, once each, in order, as the library lists them, the Site Fields first.
     *
     * @param array<int|string, Page> $pages every Page by path, read once for all files
     * @param list<array{page: string, field: string, lang?: string}> $uses
     * @return list<array{page: string, path: string, title: ?string}>
     */
    private function usedOn(array $pages, array $uses): array
    {
        $on = array_flip(array_column($uses, 'page'));
        $list = isset($on[Page::SITE]) ? [['page' => Page::SITE, 'path' => Template::SITE, 'title' => $this->site->schema()->siteFields()?->label]] : [];
        unset($on[Page::SITE]);
        foreach ($pages as $path => $page) {
            if ($on === []) {
                // Asked for each of thousands of files.
                break;
            }
            if (isset($on[$page->id])) {
                unset($on[$page->id]);
                $title = $page->field('title');
                $list[] = ['page' => $page->id, 'path' => (string) $path, 'title' => is_string($title) ? $title : null];
            }
        }

        return $list;
    }

    /**
     * Stores the body as a new version of the file and has the person's draft of it exchange the current one for that:
     * the bytes are checked and resized as an upload's. A replacement keeps the file's kind. When they are the ones
     * online now, the answer is `same`. The draft is written here and not by the panel, whose tab may be closed by now.
     *
     * @return array{int, string, array<string, string>}
     */
    private function newVersion(Request $request, Account $account, string $id): array
    {
        $this->bring(self::author($account), $id);
        $library = Library::of($this->site)->forPanel();
        $current = $library->get($id)?->file();
        if ($current === null) {
            return self::json(404, ['error' => 'Diese Datei gibt es nicht.']);
        }

        $key = $request->header('X-Leporello-Upload');

        return $this->withReceipt($request, $account, fn (): array => $this->received($request, function (string $path, string $name) use ($account, $library, $id, $current, $key): array {
            $upload = Upload::check($path, $name);
            if (MediaFile::replacementProblem($current, $upload) !== null) {
                return self::json(422, ['error' => 'Eine Datei ersetzt du nur durch eine Datei derselben Art.', 'code' => 'kind']);
            }
            $version = $library->add($id, $path, $upload, $name);
            $answer = ['result' => $this->editingSets()->exchange(self::author($account), $id, $version, $key === '' ? null : $key)];

            return match ($answer['result']) {
                'gone' => self::json(404, ['error' => 'Diese Datei gibt es nicht mehr.']),
                'same' => self::json(200, $answer),
                'draft' => self::json(201, $answer + $this->text($library, $id, $version, $answer)),
            };
            // The same file again, when what was answered then is gone: it chose its version once, and what the person did since stands.
        }), static fn (): array => self::json(201, ['result' => 'draft']));
    }

    /**
     * Answers an upload under the receipt that `X-Leporello-Upload` names, if any, so that receivedFiles() can say
     * what became of it.
     *
     * @param \Closure(?\Closure(string): void, ?Receipts): array{int, string, array<string, string>} $answer
     * @param ?\Closure(): array{int, string, array<string, string>} $done what to say to one that is stored and whose answer is gone (Receipts::during())
     * @return array{int, string, array<string, string>}
     */
    private function withReceipt(Request $request, Account $account, \Closure $answer, ?\Closure $done = null): array
    {
        $key = $request->header('X-Leporello-Upload');
        if ($key === '') {
            return $answer(null, null);
        }
        if (!Receipts::isKey($key)) {
            return self::json(400, ['error' => 'X-Leporello-Upload ist eine ULID.']);
        }
        $receipts = new Receipts($this->site, self::author($account));

        return $receipts->during($key, static fn (\Closure $note): array => $answer($note, $receipts), $done);
    }

    /**
     * What $store answers for the uploaded file, which it gets as a temp file with the name the person
     * gave it, or the answer that refuses it.
     *
     * @param \Closure(string, string): array{int, string, array<string, string>} $store
     * @return array{int, string, array<string, string>}
     */
    private function received(Request $request, \Closure $store): array
    {
        $name = self::fileName($request);
        if ($name === null) {
            return self::json(400, ['error' => 'Eine Datei braucht ihren Namen in X-Leporello-File-Name.']);
        }
        $most = max(Upload::MAX_BYTES);
        // Refused before it is copied, when the browser says how much it sends.
        $path = (int) $request->header('Content-Length') > $most ? null : Library::of($this->site)->receive(Request::upload(), $most);
        try {
            $limit = $path === null ? $most : Upload::maxBytes($path);
            // A cut-off MP3 would pass as a shorter one.
            if ($path !== null && $request->header('Content-Length') !== '' && filesize($path) !== (int) $request->header('Content-Length')) {
                return self::json(400, ['error' => 'Die Datei ist nicht vollständig angekommen.', 'code' => 'cutShort']);
            }
            if ($path === null || filesize($path) > $limit) {
                $isWav = strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'wav';

                return self::json(413, ['error' => sprintf('Die Datei ist größer als %d MB.', $limit >> 20) . ($isWav ? ' Speichere die Aufnahme als MP3, dann ist sie etwa zehnmal kleiner.' : ''), 'code' => 'tooBig']);
            }
            TestHooks::crashPoint('received');
            $turn = $this->turn();

            return $store($path, $name);
        } catch (ImageTooLarge $e) {
            return self::json(422, ['error' => $e->getMessage(), 'code' => 'imageTooLarge', 'maxMp' => $e->maxMp]);
        } catch (Refused $e) {
            return self::json(422, ['error' => $e->refusal->german(), 'code' => $e->refusal->value]);
        } finally {
            if ($path !== null) {
                @unlink($path);
            }
        }
    }

    /**
     * Reads a PDF version's text, so search finds what it says. A PDF that runs PHP out of memory
     * ends the request, so its 201, which says the text was not read, goes out from the shutdown.
     * A new file is live by then and a Page may use it, so the search index is brought up to it.
     *
     * @param array{name: string, type: string, size: int, width?: int, height?: int} $version
     * @param array<string, mixed> $answer what the request answers besides
     * @return array{text?: bool} whether the text was read, for a PDF
     */
    private function text(Library $library, string $id, array $version, array $answer): array
    {
        if ($version['type'] !== 'application/pdf') {
            return [];
        }
        [, $body, $headers] = self::json(201, $answer + ['text' => false]);

        $read = PdfText::store($library, $id, $version, static function () use ($body, $headers): void {
            if (!headers_sent()) {
                // PHP's fatal error set a 500 status line, which only another status line replaces.
                header('HTTP/1.1 201 Created');
                foreach ($headers as $header => $value) {
                    header("$header: $value");
                }
            }
            echo $body;
        });
        if ($read) {
            Publish::of($this->site, $this->site->schema(), AfterTheAnswer::index(...))->hold(static fn () => null);
        }

        return ['text' => $read];
    }

    /** The client's file name from X-Leporello-File-Name, or null when it is none a file can have. */
    private static function fileName(Request $request): ?string
    {
        $name = rawurldecode($request->header('X-Leporello-File-Name'));

        return preg_match('~\A[^/\\\\\x00-\x1F\x7F]{1,255}\z~u', $name) === 1 ? $name : null;
    }

    /**
     * Adds the body to the library as the file `X-Leporello-File-Name` names, live at once, as
     * `media:import` does. The panel has shrunk a photo before it sent it. The file's title is its
     * name without the extension, so the person recognises it in the library. For a file the library
     * has already, the answer is that one, with `known`. `X-Leporello-More` says that others belong to the
     * same upload: the file goes live with them through publishArriving(), and the answer says that it `waits`.
     * `X-Leporello-Upload` names the upload, so that receivedFiles() can say what became of it.
     *
     * @return array{int, string, array<string, string>}
     */
    private function upload(Request $request, Account $account): array
    {
        return $this->withReceipt($request, $account, fn (?\Closure $note, ?Receipts $receipts): array => $this->received($request, function (string $path, string $name) use ($request, $account, $receipts, $note): array {
            $waits = $request->header('X-Leporello-More') !== '';
            [$file, $answer] = (new Import($this->site, self::author($account)))->file($path, $name, $waits, $note);
            $isAlone = $answer['result'] === 'waits' && $receipts?->isAlone($request->header('X-Leporello-Upload')) === true;
            // The same file may wait from an upload before, and this one asks for it online.
            if ($isAlone || (!$waits && $answer['result'] === 'known' && in_array($file->id, array_column($this->editingSets()->arriving(self::author($account)), 'page'), true))) {
                $this->publishWaiting(self::author($account));
            }

            return $this->imported($file, $answer);
        }));
    }

    /**
     * Which of the uploads `{uploads: [<ULID>]}` the server stored, for a panel that never got their answers. One
     * the server is still at is waited for.
     *
     * @return array{int, string, array<string, string>}
     */
    private function receivedFiles(Request $request, Account $account): array
    {
        $input = self::input($request);
        if (!$input instanceof \stdClass) {
            return $input;
        }
        $keys = $input->uploads ?? null;
        if (!is_array($keys) || array_filter($keys, Receipts::isKey(...)) !== $keys) {
            return self::json(400, ['error' => 'uploads ist eine Liste von ULIDs.']);
        }
        $receipts = new Receipts($this->site, self::author($account));
        // Under the Site lock, which first finishes what a request that died had put online.
        $holds = fn (string $id): bool => Publish::of($this->site, $this->site->schema(), AfterTheAnswer::index(...))->hold(
            fn (): bool => Library::of($this->site)->holds($id) || in_array($id, array_column($this->editingSets()->arriving(self::author($account)), 'page'), true),
        );

        return self::json(200, ['stored' => array_values(array_filter($keys, static fn (mixed $key): bool => is_string($key) && $receipts->has($key, $holds)))]);
    }

    /**
     * Puts the files online that the person sent and that wait for the rest, as nothing more of them is to come.
     * One still under way, of a tab that closed or that the panel broke off, follows by itself.
     *
     * @return array{int, string, array<string, string>}
     */
    private function publishArriving(Account $account): array
    {
        (new Receipts($this->site, self::author($account)))->leaveAlone();
        // One that is being resized right now goes along.
        fclose($this->turn());

        return $this->publishWaiting(self::author($account));
    }

    /**
     * Puts the files online that wait, in one Change set. One whose bytes are gone can't go along: `lost` names
     * it each time, until the panel says that the person has read it (forgetLost()).
     *
     * @return array{int, string, array<string, string>}
     */
    private function publishWaiting(string $author): array
    {
        [$id, $lost] = $this->editingSets()->partArriving($author);
        $answer = $id === null ? ['result' => 'nothing'] : Publish::of($this->site, $this->site->schema(), AfterTheAnswer::index(...))($id);

        return in_array($answer['result'], ['nothing', 'live', 'already'], true) ? self::json(200, $answer + ['lost' => $lost]) : self::published($answer);
    }

    /**
     * The person has read that the files `{files: [<media ID>]}` are not whole any more.
     *
     * @return array{int, string, array<string, string>}
     */
    private function forgetLost(Request $request, Account $account): array
    {
        $input = self::input($request);
        if (!$input instanceof \stdClass) {
            return $input;
        }
        if (!is_array($input->files ?? null)) {
            return self::json(400, ['error' => 'files ist eine Liste von Datei-IDs.']);
        }
        $this->editingSets()->forgetLost(self::author($account), array_values(array_filter($input->files, is_string(...))));

        return self::json(200, ['result' => 'forgotten']);
    }

    /**
     * Waits until no other upload is being taken in. The next file arrives while the one before is resized,
     * and a photo's pixels lie outside PHP's memory limit, so the host holds those of one at a time.
     *
     * @return resource the lock, which ends with it
     */
    private function turn()
    {
        $lock = fopen($this->site->storage('state') . '/upload.lock', 'c') ?: throw new \RuntimeException('Could not open storage/state/upload.lock.');
        flock($lock, LOCK_EX);

        return $lock;
    }

    /** Puts the files online that still wait for the rest when one is in $text: IDs, or a Change set that is about to go live. */
    private function bring(string $author, string $text): void
    {
        foreach ($this->editingSets()->arriving($author) as $change) {
            if (str_contains($text, $change->page)) {
                fclose($this->turn());
                $this->publishWaiting($author);

                return;
            }
        }
    }

    /**
     * @param Answer|array{result: 'known'|'waits'} $answer
     * @return array{int, string, array<string, string>}
     */
    private function imported(MediaFile $file, array $answer): array
    {
        if (!in_array($answer['result'], ['live', 'known', 'waits'], true)) {
            return self::published($answer);
        }
        // One that waits has no record in the folder yet.
        $library = Library::of($this->site)->with([$file->id => $file])->forPanel();
        $entry = ['media' => self::mediaEntry($library, $file)];
        if ($answer['result'] === 'known') {
            return self::json(200, $entry + ['known' => true]);
        }
        $entry += $answer['result'] === 'waits' ? ['waits' => true] : [];

        return self::json(201, $entry + $this->text($library, $file->id, $file->file(), $entry));
    }

    /**
     * A file as the panel lists it, an image with a thumbnail.
     *
     * @return array{id: string, type: string, url: string, thumbnail: ?string, title: mixed, alt: mixed, record: \stdClass}
     */
    private static function mediaEntry(Library $library, MediaFile $file): array
    {
        $urls = $library->urls($file->id, $file->file());

        return [
            'id' => $file->id,
            'type' => $file->file()['type'],
            'url' => $urls['url'],
            'thumbnail' => isset($file->file()['width']) ? $urls['thumbnail'] : null,
            'title' => $file->field('title'),
            'alt' => $file->field('alt'),
            // What deleting it with the Page that uses it replaces.
            'record' => $file->decoded(),
        ];
    }

    /**
     * 422 with every problem. Those whose `code` the server words for the person carry a German
     * message; any other keeps its English one, and the panel words it by its code.
     *
     * @param list<array{page?: string, field?: string, lang?: string, code: string, message: string, uses?: list<array<string, string>>}> $problems
     * @return array{int, string, array<string, string>}
     */
    public static function invalid(array $problems): array
    {
        $worded = array_map(static function (array $problem): array {
            $german = self::GERMAN[$problem['code']] ?? null;

            // A problem on a media file names it, and one on a file still in use names where.
            $kept = array_intersect_key($problem, ['field' => true, 'lang' => true, 'uses' => true]) + (Ids::isMedia($problem['page'] ?? '') ? ['page' => $problem['page'] ?? ''] : []);

            return $german === null ? $problem : $kept + ['code' => $problem['code'], 'message' => $german];
        }, $problems);

        return self::json(422, ['error' => 'Das passt nicht zu den Feldern dieser Seite.', 'code' => 'invalid', 'problems' => $worded]);
    }

    /**
     * The editor's editing Change set for the Page alone, so the panel re-checks which of its Fields
     * moved on the live Site without loading the Page again. `?live=` names the live state the panel shows, and
     * `published` says who put another one online since. `?seen=` names the set it shows, and `takenBy` who took that over.
     *
     * @return array{int, string, array<string, string>}
     */
    private function editingSet(Request $request, Account $account, string $page): array
    {
        parse_str($request->query, $query);
        $sets = $this->editingSets();
        $set = $sets->of(self::author($account), $page);
        $beside = $this->beside($account, $page);
        $isOther = is_string($query['live'] ?? null) && $beside['live'] !== null && $beside['live'] !== $query['live'];
        // Every open tab asks this now and then. One that shows what is live and has no draft knows the rest already.
        $isKnown = $set === null && !$isOther && isset($query['live']);

        return self::json(200, ['changeSet' => $this->changeSet($sets, $page, $set)] + ($isKnown ? [] : $this->translations($sets, $account, $page) + $this->liveStatus($page)) + $beside
            + ($isOther ? ['published' => (new HistoryApi($this->site))->lastOn($page, 0) ?? 'Jemand'] : [])
            + (is_string($query['seen'] ?? null) ? $this->takenBy($sets, $account, $query['seen']) : []));
    }

    /**
     * What stands beside the editor's own draft of a record: which state of it is live, and what colleagues have open on it.
     *
     * @return array{live: ?string, others: list<array<string, mixed>>}
     */
    private function beside(Account $account, string $record): array
    {
        $drafts = new DraftsApi($this->site);

        return ['live' => $drafts->live($record), 'others' => $drafts->besides($account, $record)];
    }

    /** @return array{takenBy?: string} the colleague who took the editor's draft $id over, by name */
    private function takenBy(EditingChangeSets $sets, Account $account, ?string $id): array
    {
        $by = $sets->takenBy(self::author($account), $id);

        return $by === null ? [] : ['takenBy' => People::of($this->site)->who($by)['name']];
    }

    /**
     * The answer to a tab whose draft is another one by now, since another tab saved it or a colleague took it over.
     *
     * @return array{int, string, array<string, string>}
     */
    private function stale(EditingChangeSets $sets, Account $account, string $record, ?string $seen, ?ChangeSet $now): array
    {
        return self::json(409, ['error' => 'Diese Änderungen wurden inzwischen woanders gespeichert.', 'code' => 'stale', 'changeSet' => $this->changeSet($sets, $record, $now)] + $this->takenBy($sets, $account, $seen));
    }

    /** @return array{status?: string} who sees the Page now; nothing for a media file or a Page that isn't live */
    private function liveStatus(string $page): array
    {
        $pages = $this->livePages();

        return Ids::isMedia($page) || $pages->pathOf($page) === null ? [] : ['status' => $pages->get($page)->status];
    }

    private function offline(): PageOffline
    {
        return new PageOffline($this->site->content, $this->site->schema(), Publish::of($this->site, $this->site->schema(), AfterTheAnswer::index(...)));
    }

    /**
     * Takes a Page off the Website: at once, or with `{start, end?}` at that time and back at its end. Either way it is
     * the Page's Status alone, and what the person has begun to write there goes on waiting.
     *
     * @return array{int, string, array<string, string>}
     */
    private function takeOffline(Request $request, Account $account, string $page): array
    {
        $input = self::input($request);
        if (!$input instanceof \stdClass || !property_exists($input, 'start')) {
            $answer = $this->offline()(self::author($account), $page);
        } else {
            $publish = Publish::of($this->site, $this->site->schema(), AfterTheAnswer::index(...));
            $answer = (new Scheduled($this->site->content, new WallClock($this->site->config()->zone), $publish, $this->editingSets()))->offline(self::author($account), $page, $input->start, $input->end ?? null);
        }

        return match ($answer['result']) {
            'unknown' => self::json(404, ['error' => 'Diese Seite gibt es nicht.']),
            'unchanged', 'approved' => self::json(200, $answer),
            'badTime' => ScheduleApi::badTime($answer['code']),
            'conflicted' => self::json(409, ['error' => 'Jemand hat inzwischen geändert, wer die Seite sieht.', 'code' => 'conflicted']),
            default => self::published($answer),
        };
    }

    /**
     * Deletes a Page at once, with those of `{files: [<media ID>]}` that no other Page uses. The answer names the
     * person's `draft` that went with it, for `restore` once the Page is back.
     *
     * @return array{int, string, array<string, string>}
     */
    private function deletePage(Request $request, Account $account, string $page): array
    {
        $input = self::input($request);
        if (!$input instanceof \stdClass) {
            return $input;
        }
        $files = array_values(array_filter(is_array($input->files ?? null) ? $input->files : [], static fn (mixed $id): bool => is_string($id) && Ids::isMedia($id)));
        $publish = Publish::of($this->site, $this->site->schema(), AfterTheAnswer::index(...));
        [$answer, $draft] = (new PageDeletion($this->site->content, $publish, new EditingChangeSets($this->site->content, $this->site->schema(), $publish)))(self::author($account), $page, $files);

        return match ($answer['result']) {
            'unknown' => self::json(404, ['error' => 'Diese Seite gibt es nicht mehr. Vielleicht hat sie schon jemand gelöscht.']),
            'stays' => self::json(409, ['error' => 'Ohne diese Seite geht die Website nicht. Sie bleibt.', 'code' => 'stays']),
            'hasChildren' => self::json(409, ['error' => self::GERMAN['hasChildren'], 'code' => 'hasChildren']),
            default => self::published($answer + ($draft === null ? [] : ['draft' => $draft])),
        };
    }

    /**
     * Discards the person's draft as they saw it. The answer names it, for `restore`.
     *
     * @return array{int, string, array<string, string>}
     */
    private function discard(Request $request, Account $account, string $page): array
    {
        $input = self::input($request);
        if (!$input instanceof \stdClass) {
            return $input;
        }
        $seen = self::seen($input, true);
        if ($seen === null) {
            return self::json(400, ['error' => 'Das Verwerfen braucht changeSet und rev. Lade die Seite neu.']);
        }
        $sets = $this->editingSets();
        $answer = $sets->discard(self::author($account), $page, $seen);
        PreviewLinks::of($this->site)->prune();

        return $answer['result'] === 'discarded'
            ? self::json(200, $answer)
            : $this->stale($sets, $account, $page, $seen[0], $answer['changeSet']);
    }

    /**
     * Brings back a draft the person discarded.
     *
     * @return array{int, string, array<string, string>}
     */
    private function restore(Request $request, Account $account, string $page): array
    {
        $input = self::input($request);
        if (!$input instanceof \stdClass) {
            return $input;
        }
        $id = $input->id ?? null;
        if (!is_string($id) || !Ids::isChangeSet($id)) {
            return self::json(400, ['error' => 'Das Zurückholen braucht die ID eines Entwurfs.']);
        }
        $answer = $this->editingSets()->restore(self::author($account), $id, is_int($input->rev ?? null) ? $input->rev : null);

        return match ($answer['result']) {
            'restored' => self::json(200, $answer),
            'unknown' => self::json(404, ['error' => 'Diesen Entwurf gibt es nicht mehr.', 'code' => 'unknown']),
            'draftExists' => self::json(409, ['error' => 'Hier gibt es schon wieder einen Entwurf. Veröffentliche oder verwirf ihn zuerst.', 'code' => 'draftExists']),
        };
    }

    /**
     * Saves the editor's editing Change set for the Page from `{changeSet, rev, changes: [{field, lang?,
     * before, after}]}`, which lists every Field change the editor holds, each with the live value they
     * saw when they made it.
     *
     * @return array{int, string, array<string, string>}
     */
    private function autosave(Request $request, Account $account, string $page): array
    {
        $input = self::input($request);
        if (!$input instanceof \stdClass) {
            return $input;
        }
        $seen = self::seen($input);
        if ($seen === null) {
            return self::json(400, ['error' => 'Das Speichern braucht changeSet, rev und changes. Lade die Seite neu.']);
        }
        $edits = self::edits($input->changes ?? null, 'changes');
        $inFlight = property_exists($input, 'inFlight') ? self::edits($input->inFlight, 'inFlight') : null;
        if (is_string($edits) || is_string($inFlight)) {
            return self::json(400, ['error' => is_string($edits) ? $edits : $inFlight]);
        }
        $sets = $this->editingSets();
        if (Ids::isMedia($page) ? !Library::of($this->site)->holds($page) : $this->livePages()->pathOf($page) === null && !isset($sets->created(self::author($account))[$page])) {
            return self::json(404, ['error' => Ids::isMedia($page) ? 'Diese Datei gibt es nicht.' : 'Diese Seite gibt es nicht.']);
        }
        // The description of a photo is a change on it, so the photo goes online first.
        $this->bring(self::author($account), implode(' ', array_column($edits, 'page')));
        $saved = $sets->save(self::author($account), $page, $seen, $edits, $inFlight);

        return match ($saved['result']) {
            'saved' => self::json(200, ['changeSet' => $this->changeSet($sets, $page, $saved['changeSet'])] + $this->translations($sets, $account, $page) + $this->liveStatus($page) + $this->beside($account, $page)),
            // The tab reloads from what the other tab saved.
            'stale' => $this->stale($sets, $account, $page, $seen[0], $saved['changeSet']),
            'invalid' => self::invalid($saved['problems']),
        };
    }

    /**
     * The draft a request builds on, as the editor's tab last saw it: its ID in `changeSet` and its `rev`, and in `with`
     * the `rev` of each further draft it was shown together with, by ID. Without a draft, `changeSet` is null or left
     * out and `rev` is 0. A request without `with` saw no further draft.
     *
     * A request that takes the draft out of the person's hands says in `changes` what the form holds, as an autosave
     * lists it ($holds). That counts in place of `with`.
     *
     * @return ?array{?string, int, array<string, int>, ?list<array{page: ?string, field: string, lang: ?string, before: mixed, after: mixed}>} null when the request does not say
     */
    public static function seen(\stdClass $input, bool $holds = false): ?array
    {
        $held = $holds && property_exists($input, 'changes') ? self::edits($input->changes, 'changes') : null;
        if (is_string($held)) {
            return null;
        }
        [$id, $rev, $with] = [$input->changeSet ?? null, $input->rev ?? null, $input->with ?? new \stdClass()];
        if (!is_int($rev) || $rev < 0 || !($id === null ? $rev === 0 : is_string($id) && Ids::isChangeSet($id)) || !$with instanceof \stdClass) {
            return null;
        }
        $revs = [];
        foreach (get_object_vars($with) as $part => $at) {
            if (!is_int($at) || !Ids::isChangeSet((string) $part)) {
                return null;
            }
            $revs[(string) $part] = $at;
        }

        return [$id, $rev, $revs, $held];
    }

    /**
     * Field changes from a request: a list of `{page?, field, lang?, before, after}`, where `page` names a
     * media file the set changes besides its own record.
     *
     * @return list<array{page: ?string, field: string, lang: ?string, before: mixed, after: mixed}>|string the edits, or why they are refused
     */
    private static function edits(mixed $changes, string $key): array|string
    {
        if (!is_array($changes)) {
            return "Das Speichern braucht rev und $key.";
        }
        $edits = [];
        foreach (array_values($changes) as $i => $change) {
            $lang = $change instanceof \stdClass ? $change->lang ?? null : null;
            $page = $change instanceof \stdClass ? $change->page ?? null : null;
            if (!$change instanceof \stdClass || !is_string($change->field ?? null) || !property_exists($change, 'before') || !property_exists($change, 'after') || !($lang === null || is_string($lang)) || !($page === null || is_string($page))) {
                // A panel from before an update sends no `before`. Its edits stay in the browser and come back with the reload.
                return "{$key}[$i] braucht field, before und after, und lang und page sind Texte. Lade die Seite neu.";
            }
            $edits[] = ['page' => $page, 'field' => $change->field, 'lang' => $lang, 'before' => $change->before, 'after' => $change->after];
        }

        return $edits;
    }

    /**
     * Publishes the editor's editing Change set for the Page, through the same Publish as the CLI.
     * `{changeSet, rev}` names the autosave the editor saw, so another tab's is not published unseen.
     *
     * @return array{int, string, array<string, string>}
     */
    private function publish(Request $request, Account $account, string $page): array
    {
        $input = self::input($request);
        if (!$input instanceof \stdClass) {
            return $input;
        }
        $seen = self::seen($input, true);
        if ($seen === null) {
            return self::json(400, ['error' => 'Das Veröffentlichen braucht changeSet und rev. Lade die Seite neu.']);
        }
        $sets = $this->editingSets();
        $set = $sets->of(self::author($account), $page);
        // Asked again after a lost answer: it went online.
        $seq = $seen[0] === null || $set !== null ? null : $this->log()->seqOf($seen[0]);
        if ($seq !== null && $this->log()->changeSet($seq)?->answersFor() === self::author($account)) {
            return self::json(200, ['result' => 'already', 'id' => $seen[0], 'seq' => $seq]);
        }
        if ($set !== null) {
            $this->bring(self::author($account), $set->toJson());
        }
        $answer = Publish::of($this->site, $this->site->schema(), AfterTheAnswer::index(...))->write(fn (): Together|array => $sets->toPublish(self::author($account), $page, $seen));
        // A link to what left the person's hands is over, also for a draft they begin later.
        PreviewLinks::of($this->site)->prune();

        return match ($answer['result']) {
            'stale' => $this->stale($sets, $account, $page, $seen[0], $sets->of(self::author($account), $page)),
            'conflicted' => self::json(409, ['error' => self::CONFLICTED, 'code' => 'conflicted'] + $answer + ['changeSet' => $this->changeSet($sets, $page, $sets->of(self::author($account), $page))]),
            'missing' => self::json(404, ['error' => 'Auf dieser Seite gibt es nichts zu veröffentlichen.']),
            default => self::published($answer),
        };
    }

    /**
     * Resolves each Field of the editor's editing set that moved on the live Site, from
     * `{changeSet, rev, resolutions: [{field, lang?, keep: "theirs"|"mine", now}]}`.
     *
     * @return array{int, string, array<string, string>}
     */
    private function resolve(Request $request, Account $account, string $page): array
    {
        $input = self::input($request);
        if (!$input instanceof \stdClass) {
            return $input;
        }
        $seen = self::seen($input);
        $resolutions = self::resolutions($input->resolutions ?? null);
        if ($seen === null || is_string($resolutions)) {
            return self::json(400, ['error' => is_string($resolutions) ? $resolutions : 'Das Entscheiden braucht changeSet, rev und resolutions. Lade die Seite neu.']);
        }
        $sets = $this->editingSets();
        $resolved = $sets->resolve(self::author($account), $page, $seen, self::at($page, $resolutions));
        $changeSet = ['changeSet' => $this->changeSet($sets, $page, $resolved['changeSet'])];

        return match ($resolved['result']) {
            'saved' => self::json(200, $changeSet + $this->translations($sets, $account, $page) + $this->liveStatus($page) + $this->beside($account, $page) + (isset($resolved['aside']) ? ['aside' => $resolved['aside']] : [])),
            'movedAgain' => self::json(409, ['error' => self::MOVED_AGAIN, 'code' => 'conflicted'] + $changeSet),
            'stale' => $this->stale($sets, $account, $page, $seen[0], $resolved['changeSet']),
        };
    }

    /**
     * Takes a Publish back: reverts the Change set `{id}` from the log by a new one, published at once. With
     * `alone`, only what it changed on this record. When a
     * colleague changed one of its Fields since, nothing is overwritten: the answer is 409 with the
     * conflicts, and the editor sends `{id, revert, resolutions}` to resolve each Field and publish it, where `revert`
     * names the waiting revert the choices were made on.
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
        $waiting = $input->revert ?? null;
        $resolutions = property_exists($input, 'resolutions') ? self::resolutions($input->resolutions) : null;
        if (!is_string($id) || !Ids::isChangeSet($id) || is_string($resolutions) || !($waiting === null || is_string($waiting))) {
            return self::json(400, ['error' => is_string($resolutions) ? $resolutions : 'Zurücknehmen braucht die ID einer Änderung.']);
        }
        $sets = $this->editingSets();
        $reverts = $this->reverts($sets);
        $answer = $reverts->revert(self::author($account), $page, $id, $resolutions === null ? null : self::at($page, $resolutions), ($input->alone ?? false) === true, $waiting);

        return match ($answer['result']) {
            'conflicted' => self::json(409, [
                'error' => 'Jemand hat dieselben Felder inzwischen geändert. Entscheide bei jedem, welche Fassung gilt.',
                'code' => 'conflicted',
                'revert' => $this->revertView($sets, $page, $reverts->pending(self::author($account), $id) ?? throw new \LogicException('A conflicted revert stays pending.')),
            ]),
            'gone' => self::json(409, ['error' => 'Diese Frage ist nicht mehr offen. Sieh nach, was jetzt online ist.', 'code' => 'gone']),
            'orderMoved' => self::json(409, ['error' => 'Die Reihenfolge hat sich seitdem noch einmal geändert. Es bleibt alles, wie es jetzt ist.', 'code' => 'orderMoved']),
            'unknown' => self::json(404, ['error' => 'Diese Änderung ist nicht veröffentlicht.', 'code' => 'unknown']),
            'cannot' => self::json(422, ['error' => 'Das lässt sich hier nicht zurücknehmen.', 'code' => 'cannot']),
            'alreadyReverted' => self::json(409, ['error' => 'Das ist schon zurückgenommen.', 'code' => 'alreadyReverted'] + $answer),
            'nothing' => self::json(200, $answer),
            default => self::published($answer),
        };
    }

    /** @return array{int, string, array<string, string>} */
    private function cancelRevert(Request $request, Account $account): array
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
            : self::json(404, ['error' => 'Hier wartet nichts darauf, zurückgenommen zu werden.', 'code' => 'unknown']);
    }

    /**
     * What a Publish answered, as the API answers it. Each refusal names a `code` the panel knows.
     *
     * @param array{result: string, problems?: list<array{field?: string, lang?: string, code: string, message: string}>} $answer
     * @return array{int, string, array<string, string>}
     */
    public static function published(array $answer): array
    {
        return match ($answer['result']) {
            'live', 'already' => self::json(200, $answer),
            'invalid' => self::invalid($answer['problems'] ?? []),
            'format-mismatch' => self::json(409, ['error' => 'Leporello wurde inzwischen aktualisiert. Bitte lade die Seite neu.', 'code' => 'formatMismatch'] + $answer),
            'missing' => self::json(404, ['error' => 'Auf dieser Seite gibt es nichts zu veröffentlichen.', 'code' => 'missing']),
            default => throw new \LogicException("Publish answered {$answer['result']}, which the caller handles."),
        };
    }

    /**
     * How the editor resolves each Field that conflicts: a list of `{page?, field, lang?, keep, now}`,
     * where `now` is the live value they were shown.
     *
     * @return list<array{page: ?string, field: string, lang: ?string, keep: 'theirs'|'mine', now: mixed}>|string the resolutions, or why they are refused
     */
    public static function resolutions(mixed $resolutions): array|string
    {
        if (!is_array($resolutions)) {
            return 'resolutions ist eine Liste.';
        }
        $list = [];
        foreach (array_values($resolutions) as $i => $resolution) {
            $lang = $resolution instanceof \stdClass ? $resolution->lang ?? null : null;
            $keep = $resolution instanceof \stdClass ? $resolution->keep ?? null : null;
            $page = $resolution instanceof \stdClass ? $resolution->page ?? null : null;
            if (!$resolution instanceof \stdClass || !is_string($resolution->field ?? null) || !($lang === null || is_string($lang)) || !($page === null || is_string($page)) || ($keep !== 'theirs' && $keep !== 'mine') || !property_exists($resolution, 'now')) {
                return "resolutions[$i] braucht field, keep (theirs oder mine) und now, und lang und page sind Texte. Lade die Seite neu.";
            }
            $list[] = ['page' => $page, 'field' => $resolution->field, 'lang' => $lang, 'keep' => $keep, 'now' => $resolution->now];
        }

        return $list;
    }

    /**
     * Choices with the record each is about: the one the request is at, unless a choice names a file.
     *
     * @param list<array{page: ?string, field: string, lang: ?string, keep: 'theirs'|'mine', now: mixed}> $resolutions
     * @return list<array{page: string, field: string, lang: ?string, keep: 'theirs'|'mine', now: mixed}>
     */
    private static function at(string $record, array $resolutions): array
    {
        return array_map(static fn (array $resolution): array => ['page' => $resolution['page'] ?? $record] + $resolution, $resolutions);
    }

    /**
     * What the panel sees of a revert that conflicted, on the record $record: what it puts back, and the Fields a colleague
     * changed since, with their live value.
     *
     * @return array<string, mixed>
     */
    private function revertView(EditingChangeSets $sets, string $record, ChangeSet $revert): array
    {
        return [
            'id' => $revert->id,
            'reverts' => $revert->reverts(),
            'again' => (new History($this->site, Publish::of($this->site, $this->site->schema())))->bringsBack($revert),
            'changes' => self::shownChanges($record, $revert->changes),
            'conflicts' => self::shownMoved($record, $sets->moved($revert)),
        ];
    }

    /**
     * What the panel sees of the draft of $record: its changes, and which of their Fields moved on
     * the live Site since their `before`, with who changed the record last since the set began, and the head seq
     * to compare with the set's `baseSeq`.
     *
     * @return ?array<string, mixed>
     */
    private function changeSet(EditingChangeSets $sets, string $record, ?ChangeSet $set): ?array
    {
        if ($set === null) {
            return null;
        }

        // What a photo says now that lies on somebody else's Page by now is not for this draft to tell.
        $moved = array_values(array_filter($sets->moved($set), fn (array $change): bool => $change['page'] === $record || $this->site->access?->mayChange($change['page']) !== false));

        return [
            'id' => $set->id,
            'status' => $set->status,
            'rev' => $set->rev,
            'with' => (object) $set->with,
            'baseSeq' => $set->baseSeq,
            'head' => $sets->head(),
            'days' => EditingChangeSets::days($set->updatedAt()),
            'changes' => self::shownChanges($record, $sets->shown($set)),
            'moved' => self::shownMoved($record, $moved),
            'movedBy' => $moved === [] ? null : (new HistoryApi($this->site))->lastOn($record, $set->baseSeq ?? 0),
        ];
    }

    /**
     * Changes as the panel sees them at $record: a change on that record without `page`, and one on a
     * media file with it.
     *
     * @param list<FieldChange> $shown
     * @return list<array<string, mixed>>
     */
    private static function shownChanges(string $record, array $shown): array
    {
        return array_map(static fn (FieldChange $change): array => $change->page === $record ? array_diff_key($change->toJson(), ['page' => true]) : $change->toJson(), $shown);
    }

    /**
     * @param list<array{page: string, field: string, lang?: string, now: mixed}> $moved
     * @return list<array{page?: string, field: string, lang?: string, now: mixed}> named as shownChanges() names them
     */
    private static function shownMoved(string $record, array $moved): array
    {
        return array_map(static fn (array $change): array => ($change['page'] === $record ? [] : ['page' => $change['page']]) + ['field' => $change['field']] + (isset($change['lang']) ? ['lang' => $change['lang']] : []) + ['now' => $change['now']], $moved);
    }

    private function reverts(EditingChangeSets $sets): Reverts
    {
        $schema = $this->site->schema();

        return new Reverts($this->site->content, $schema, Publish::of($this->site, $schema, AfterTheAnswer::index(...)), $sets);
    }

    private function editingSets(): EditingChangeSets
    {
        $schema = $this->site->schema();

        return new EditingChangeSets($this->site->content, $schema, Publish::of($this->site, $schema, AfterTheAnswer::index(...)));
    }

    private function log(): ChangeLog
    {
        return new ChangeLog("{$this->site->content}/.changes/log", new AtomicFiles("{$this->site->content}/.changes/tmp"));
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
    public static function input(Request $request): \stdClass|array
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
    public static function author(Account $account): string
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
        $own = array_map(static fn (string $host): string => "https://$host", $this->site->config()->hosts);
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
        $input = self::loginInput($request);
        if (!$input instanceof \stdClass) {
            return $input;
        }
        [$email, $password] = [$input->email ?? null, $input->password ?? null];
        if (!is_string($email) || !is_string($password)) {
            return self::json(400, ['error' => 'Die Anmeldung braucht email und password.']);
        }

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
        // The ID changes on every login, so a session ID planted before it is worth nothing after.
        Sessions::of($this->site)->end($request->cookie(self::COOKIE));

        return $this->started($account, SecondFactor::of($this->site)->afterPassword($account));
    }

    /**
     * Finishes the login of a session at the second factor with `{code}`, the account's TOTP code.
     *
     * @return array{int, string, array<string, string>}
     */
    private function logInWithCode(Request $request, Account $account, string $sessionId): array
    {
        $input = self::loginInput($request);
        if (!$input instanceof \stdClass) {
            return $input;
        }
        $code = is_string($input->code ?? null) ? $input->code : '';
        try {
            $right = SecondFactor::of($this->site)->code($account, $code, $request->address);
        } catch (TooManyFailures $e) {
            return self::json(429, ['error' => 'Zu viele Fehlversuche. Versuch es in ein paar Minuten noch einmal.'], ['Retry-After' => (string) $e->retryAfterSeconds]);
        }
        if (!$right) {
            return self::json(401, ['error' => self::CODE_FAILED]);
        }

        return $this->finished($account, $sessionId);
    }

    /**
     * Logs in with `{credential}`, a passkey's answer to the login options. A passkey verifies its
     * person on the device, so it needs no password and no further factor.
     *
     * @return array{int, string, array<string, string>}
     */
    private function logInWithPasskey(Request $request): array
    {
        $input = self::loginInput($request);
        if (!$input instanceof \stdClass) {
            return $input;
        }
        $account = Passkeys::of($this->site)->logIn($input->credential ?? null);
        if ($account === null) {
            return self::json(401, ['error' => self::PASSKEY_FAILED]);
        }

        return $this->finished($account, $request->cookie(self::COOKIE));
    }

    /** @return array{int, string, array<string, string>} the account's second factors, never the TOTP secret */
    private function security(Account $account): array
    {
        return self::json(200, Accounts::of($this->site)->secondFactors($account->id)->toJson());
    }

    /**
     * Starts enrolling TOTP. This answer is the only one that ever carries the secret: the panel shows
     * it once, as a QR code and as text, and a code from it confirms it.
     *
     * @return array{int, string, array<string, string>}
     */
    private function startTotp(Account $account): array
    {
        try {
            $secret = Accounts::of($this->site)->startTotp($account->id);
        } catch (AccountError) {
            return self::json(409, ['error' => 'Du hast den Code vom Handy schon eingerichtet. Entferne ihn, um ihn neu einzurichten.']);
        }
        if ($secret === null) {
            return self::json(404, ['error' => 'Dieses Konto gibt es nicht.']);
        }

        return self::json(201, ['secret' => $secret, 'uri' => Totp::uri($secret, $this->site->config()->hosts[0], $account->email)]);
    }

    /**
     * Confirms the TOTP secret being enrolled with `{code}`. An admin who was enrolling has finished
     * the login with it.
     *
     * @return array{int, string, array<string, string>}
     */
    private function confirmTotp(Request $request, Account $account, Session $session, string $sessionId): array
    {
        $input = self::input($request);
        if (!$input instanceof \stdClass) {
            return $input;
        }
        $code = is_string($input->code ?? null) ? $input->code : '';
        try {
            $right = SecondFactor::of($this->site)->code($account, $code, $request->address, confirm: true);
        } catch (TooManyFailures $e) {
            return self::json(429, ['error' => 'Zu viele Fehlversuche. Versuch es in ein paar Minuten noch einmal.'], ['Retry-After' => (string) $e->retryAfterSeconds]);
        }
        if (!$right) {
            return self::json(400, ['error' => self::CODE_FAILED]);
        }

        return $session->stage === Stage::Full ? self::json(200, $this->describe($account, $session)) : $this->finished($account, $sessionId);
    }

    /**
     * Registers a passkey from `{credential}`, the answer to the registration options. An admin who was
     * enrolling has finished the login with it.
     *
     * @return array{int, string, array<string, string>}
     */
    private function addPasskey(Request $request, Account $account, Session $session, string $sessionId): array
    {
        $input = self::input($request);
        if (!$input instanceof \stdClass) {
            return $input;
        }
        if (Passkeys::of($this->site)->register($account, $input->credential ?? null) === null) {
            return self::json(400, ['error' => 'Der Passkey ließ sich nicht hinzufügen. Versuch es bitte noch einmal.']);
        }

        return $session->stage === Stage::Full ? self::json(200, $this->describe($account, $session)) : $this->finished($account, $sessionId);
    }

    /**
     * @param \Closure(Accounts): bool $remove whether there was something to remove
     * @return array{int, string, array<string, string>}
     */
    private function removeFactor(Account $account, \Closure $remove): array
    {
        $accounts = Accounts::of($this->site);
        try {
            if (!$remove($accounts)) {
                return self::json(404, ['error' => 'Das gibt es bei deinem Konto nicht.']);
            }
        } catch (AccountError) {
            return self::json(409, ['error' => 'Du verwaltest Zugänge, deshalb bleibt mindestens ein zweiter Nachweis. Richte erst einen anderen ein.']);
        }

        return self::json(200, $accounts->secondFactors($account->id)->toJson());
    }

    /**
     * The login is done: a full session replaces the one that got here, so the ID changes once more.
     *
     * @return array{int, string, array<string, string>}
     */
    private function finished(Account $account, string $sessionId): array
    {
        Sessions::of($this->site)->end($sessionId);

        return $this->started($account, Stage::Full);
    }

    /** @return array{int, string, array<string, string>} a new session at $stage, described, with its cookie */
    private function started(Account $account, Stage $stage): array
    {
        TestHooks::crashPoint('session');
        $sessions = Sessions::of($this->site);
        [$id, $session] = $sessions->start($account, $stage);
        // An admin may have changed the role since this login read it, and saw no session of it yet.
        $now = Accounts::of($this->site)->find($account->id);
        if ($now !== null && $now->role !== $account->role) {
            $sessions->roleChanged($now, SecondFactor::of($this->site)->afterPassword($now));
            [$account, $session] = [$now, $sessions->find($id) ?? $session];
            $stage = $session->stage;
        }

        $mark = $stage === Stage::Full ? EditButton::mark($id, $session->expiresAt) . "\n" : '';

        return self::json(200, $this->describe($account, $session), ['Set-Cookie' => $mark . self::cookie($id, $stage->lifetimeSeconds() + Sessions::KNOWN_SECONDS)]);
    }

    /**
     * The JSON object a request without a session sends, such as a login, or the answer that refuses it.
     *
     * @return \stdClass|array{int, string, array<string, string>}
     */
    private static function loginInput(Request $request): \stdClass|array
    {
        // A form or a no-CORS fetch from another site cannot send this type, so no one logs a visitor in unasked.
        if (preg_match('~\Aapplication/json\s*(?:;|\z)~i', $request->header('Content-Type')) !== 1) {
            return self::json(415, ['error' => 'Die Anmeldung erwartet JSON.']);
        }

        return self::input($request);
    }

    /** @return array{int, string, array<string, string>} */
    private function logOut(Account $account, Session $session, string $id): array
    {
        Sessions::of($this->site)->end($id);

        return [204, '', ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store', 'Set-Cookie' => EditButton::cleared() . "\n" . self::cookie('', 0)]];
    }

    /**
     * The Kit preview at `/panel/kit/`, for people who are logged in. It shows sample Content, so it
     * stays out of search engines and every cache.
     *
     * @return array{int, string, array<string, string>}
     */
    public function kit(Request $request): array
    {
        $private = [
            'X-Robots-Tag' => 'noindex',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "frame-ancestors 'self'; form-action 'none'; base-uri 'none'",
        ];
        $session = $this->session($request);
        if ($session === null || $session[1]->stage !== Stage::Full) {
            return [401, "<!doctype html>\n<html lang=\"de\">\n<meta charset=\"utf-8\">\n<meta name=\"robots\" content=\"noindex\">\n<title>Bitte melde dich an</title>\n<h1>Bitte melde dich an</h1>\n<p>Das Kit siehst du, wenn du im Panel angemeldet bist. <a href=\"/panel/\">Zum Panel</a></p>\n</html>\n", $private];
        }

        return [200, (new Kit($this->site))->html(), $private];
    }

    /**
     * A Site's editor module for a custom Field type, for people who are logged in. The panel loads
     * it as a script, which sends the session cookie like any other same-origin request.
     *
     * @return array{int, string, array<string, string>}
     */
    public function editorModule(Request $request): array
    {
        $session = $this->session($request);
        if ($session === null || $session[1]->stage !== Stage::Full) {
            return [401, '', ['Cache-Control' => 'no-store']];
        }

        return EditorModules::of($this->site)->answer($request->path);
    }

    /**
     * Runs $then for the request's session, with the Site and this API in the hands of its account. This is the one
     * gate of every route but the open ones. It checks the CSRF token of whatever isn't a GET, and how far the login
     * got: a session whose login is not done reaches only the routes that name its stage, and every other answers 403
     * with the stage as `code`. Then it asks Access for the Right the route $at carries on $named, the ID in its address.
     *
     * @param \Closure(SiteFiles, self, Account, Session, string): array{int, string, array<string, string>} $then
     * @return array{int, string, array<string, string>}
     */
    private function withSession(Request $request, string $at, string $named, \Closure $then): array
    {
        $found = $this->session($request);
        if ($found === null) {
            // The panel keeps unsaved edits through a session that ran out, and drops them when one was ended.
            $ranOut = Sessions::of($this->site)->ranOut($request->cookie(self::COOKIE));

            return self::json(401, ['error' => 'Du bist nicht angemeldet.'] + ($ranOut ? ['code' => 'sessionRanOut'] : []));
        }
        [$account, $session, $id] = $found;
        if (!in_array($request->method, ['GET', 'HEAD'], true) && !$session->allowsWrite($request->header('X-Leporello-Csrf'))) {
            return self::json(403, ['error' => 'Das CSRF-Token fehlt oder stimmt nicht.']);
        }
        // The doctor's first run only probes the host, so it needs no second factor. Every later run needs a finished login.
        $stages = $at === 'POST doctor' && Doctor::report($this->site) === null ? [Stage::Full, Stage::Enrol] : Routes::stages($at);
        if (!in_array($session->stage, $stages, true)) {
            return self::json(403, ['error' => $session->stage === Stage::Enrol
                ? 'Du verwaltest Zugänge. Richte dafür bitte zuerst deinen zweiten Nachweis ein.'
                : 'Bestätige die Anmeldung erst mit deinem zweiten Nachweis.', 'code' => $session->stage->value]);
        }
        $access = Access::of($this->site, $account);
        $right = Routes::RIGHTS[$at];
        $may = match ($right) {
            Right::Open, Right::Own, Right::Share => true,
            Right::Account => $access->isAdmin() || $access->isOwn($named),
            Right::Record => $access->mayChange($named),
            Right::ChangeSet => $access->mayChangeSet($named),
            Right::Site => $access->isWhole(),
            Right::Admin => $access->isAdmin(),
        };
        if ($may !== true) {
            return match (true) {
                $may === null => self::json(404, ['error' => 'Das gibt es nicht mehr.', 'code' => 'gone']),
                $right === Right::Account => self::json(403, ['error' => 'Du verwaltest nur deine eigenen Tokens.']),
                $right === Right::Admin => self::json(403, ['error' => 'Das dürfen nur Admins.']),
                default => $this->notYours(),
            };
        }
        $as = self::pressed($request);
        if (is_array($as)) {
            return $as;
        }
        $site = $this->site->actingAs($access, $as);

        return $then($site, new self($site), $account, $session, $id);
    }

    /**
     * The ID that a person's press gave the Change set this request makes, in `as` of its JSON body. The panel makes
     * one for each press that puts something online or into the schedule at once, so the request can arrive twice. An
     * ID holds the time it was made at, and one that is more than a day from now is of no press that still counts:
     * the log is searched no further back, and may reach no further.
     *
     * @return string|array{int, string, array<string, string>}|null the ID, none, or the answer to one that can't be taken
     */
    private static function pressed(Request $request): string|array|null
    {
        $input = $request->method === 'GET' || !str_starts_with((string) $request->body, '{') ? null : json_decode((string) $request->body);
        if (!$input instanceof \stdClass || !property_exists($input, 'as')) {
            return null;
        }
        if (!is_string($input->as) || preg_match('/\Acs_' . Ids::ULID . '\z/', $input->as) !== 1) {
            return self::json(400, ['error' => 'as ist die ID, die ein Klick seiner Änderung gibt: cs_ und eine ULID.']);
        }

        return abs(Ids::madeAt($input->as) - TestHooks::time()) > 86400 ? self::pressAgain() : $input->as;
    }

    /** @return array{int, string, array<string, string>} the answer to a press that nothing can tell from a new one any more */
    private static function pressAgain(): array
    {
        return self::json(409, ['error' => 'Das hat zu lange gedauert. Drück bitte noch einmal.', 'code' => 'pressAgain']);
    }

    /** @return array{int, string, array<string, string>} the answer to someone who may not change that, with who may */
    private function notYours(): array
    {
        $names = array_slice(Access::whoMay($this->site), 0, 3);
        $last = array_pop($names);

        return self::json(403, ['error' => 'Das kannst du nicht ändern. Frag ' . ($names === [] ? '' : implode(', ', $names) . ' oder ') . "$last.", 'code' => 'notYours']);
    }

    /** @return array{Account, Session, string}|null the account and session of the request's cookie, and the session's ID */
    private function session(Request $request): ?array
    {
        $id = $request->cookie(self::COOKIE);
        $session = Sessions::of($this->site)->find($id);
        $account = $session === null ? null : Accounts::of($this->site)->find($session->accountId);

        return $session === null || $account === null ? null : [$account, $session, $id];
    }

    /**
     * The session as the panel sees it. One at the second factor also says how the account can give it.
     *
     * @return array<string, mixed>
     */
    private function describe(Account $account, Session $session): array
    {
        return [
            'account' => $account->toJson(),
            'csrf' => $session->csrf,
            'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', $session->expiresAt),
            'stage' => $session->stage->value,
            // Who has only the Areas hears whom to ask for the rest.
            ...($account->role === 'areas' ? ['ask' => Access::whoMay($this->site)] : []),
            ...($session->stage === Stage::SecondFactor ? ['methods' => SecondFactor::of($this->site)->methods($account)] : []),
        ];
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
    public static function json(int $status, array $body, array $headers = []): array
    {
        return [$status, json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR), [
            'Content-Type' => 'application/json; charset=utf-8',
            'Cache-Control' => 'no-store',
            ...$headers,
        ]];
    }
}
