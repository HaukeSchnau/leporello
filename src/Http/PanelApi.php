<?php

declare(strict_types=1);

namespace Leporello\Http;

use Leporello\SiteFiles;
use Leporello\Users\Account;
use Leporello\Users\Accounts;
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

    public function __construct(private SiteFiles $site) {}

    /** @return array{int, string, array<string, string>} status, body and headers */
    public function answer(Request $request): array
    {
        return match ([$request->method, substr($request->path, strlen(self::PREFIX))]) {
            ['POST', 'login'] => $this->logIn($request),
            ['GET', 'session'] => $this->withSession($request, write: false, then: static fn (Account $account, Session $session): array => self::json(200, self::describe($account, $session))),
            ['POST', 'logout'] => $this->withSession($request, write: true, then: $this->logOut(...)),
            default => self::json(404, ['error' => 'Diese Schnittstelle gibt es nicht.']),
        };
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
        return [$status, json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), [
            'Content-Type' => 'application/json; charset=utf-8',
            'Cache-Control' => 'no-store',
            ...$headers,
        ]];
    }
}
