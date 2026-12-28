<?php

declare(strict_types=1);

namespace Leporello\Http;

use Leporello\Mcp\Server;
use Leporello\OAuth\Client;
use Leporello\OAuth\ClientMetadata;
use Leporello\OAuth\Grants;
use Leporello\OAuth\Tokens;
use Leporello\SiteFiles;
use Leporello\Users\Account;
use Leporello\Users\Accounts;
use Leporello\Users\Passkeys;
use Leporello\Users\SecondFactor;
use Leporello\Users\Sessions;
use Leporello\Users\Stage;
use Leporello\Users\Throttle;
use Leporello\Users\TooManyFailures;

/**
 * OAuth 2.1 for Assistants, so Claude and ChatGPT connect through a login and consent screen: the
 * metadata documents of RFC 9728 and RFC 8414, the authorize page, and the token endpoint. Clients
 * identify by Client ID Metadata Documents; there is no registration. The authorize page is the
 * consent screen, and logging in on it is the consent. Its login passes the panel's second-factor
 * gate: a password that needs a second factor leads to a second step, which carries the login as a
 * session at that stage in place of the password.
 */
final readonly class OAuth
{
    public const string RESOURCE_METADATA = '/.well-known/oauth-protected-resource';
    private const string SERVER_METADATA = '/.well-known/oauth-authorization-server';
    private const string AUTHORIZE = '/panel/oauth/authorize';
    private const string TOKEN = '/panel/oauth/token';

    /**
     * What consent grants, and so all the metadata advertises: ChatGPT asks for every advertised
     * scope. `publish` only ever comes from the token's switch in the panel.
     */
    public const array SCOPES = ['propose'];

    private const string TOO_MANY = 'Zu viele Fehlversuche. Versuch es in ein paar Minuten noch einmal.';

    /** The authorization request's parameters, which the consent form carries along. */
    private const array REQUEST = ['response_type', 'client_id', 'redirect_uri', 'state', 'code_challenge', 'code_challenge_method', 'scope', 'resource'];

    public function __construct(private SiteFiles $site) {}

    public static function handles(string $path): bool
    {
        return in_array($path, [self::RESOURCE_METADATA, self::RESOURCE_METADATA . Server::PATH, self::SERVER_METADATA, self::AUTHORIZE, self::TOKEN], true);
    }

    /** @return array{int, string, array<string, string>} status, body and headers */
    public function answer(Request $request): array
    {
        $origin = $request->origin();

        return match ($request->path) {
            self::AUTHORIZE => $this->authorize($request),
            self::TOKEN => $this->token($request),
            default => $request->method !== 'GET' ? [405, '', ['Allow' => 'GET']] : self::json(200, $request->path === self::SERVER_METADATA
                ? [
                    'issuer' => $origin,
                    'authorization_endpoint' => $origin . self::AUTHORIZE,
                    'token_endpoint' => $origin . self::TOKEN,
                    'response_types_supported' => ['code'],
                    'grant_types_supported' => ['authorization_code', 'refresh_token'],
                    'code_challenge_methods_supported' => ['S256'],
                    'token_endpoint_auth_methods_supported' => ['none'],
                    'scopes_supported' => self::SCOPES,
                    'client_id_metadata_document_supported' => true,
                    // ChatGPT uses its one stable client ID only where every authorization response names its issuer.
                    'authorization_response_iss_parameter_supported' => true,
                ]
                : [
                    'resource' => $origin . Server::PATH,
                    'authorization_servers' => [$origin],
                    'scopes_supported' => self::SCOPES,
                    'bearer_methods_supported' => ['header'],
                    'resource_name' => $this->site->config()->hosts[0],
                ]),
        };
    }

    /**
     * The authorize page. Until the client and its redirect URI check out, errors show here and
     * never redirect, so no one can bounce a visitor to a URL of their choosing.
     *
     * @return array{int, string, array<string, string>}
     */
    private function authorize(Request $request): array
    {
        if (!in_array($request->method, ['GET', 'POST'], true)) {
            return [405, '', ['Allow' => 'GET, POST']];
        }
        parse_str($request->method === 'POST' ? (string) $request->body : $request->query, $raw);
        $p = [];
        foreach ([...self::REQUEST, 'email', 'password', 'decision', 'login', 'code', 'passkey'] as $key) {
            $p[$key] = is_string($raw[$key] ?? null) ? $raw[$key] : '';
        }
        $client = ClientMetadata::allows($p['client_id']) ? ClientMetadata::of($this->site)->client($p['client_id']) : null;
        if ($client === null) {
            return self::page(400, 'Anmeldung nicht möglich', '<p>' . (ClientMetadata::allows($p['client_id'])
                ? 'Die Angaben dieser Anwendung ließen sich nicht laden.'
                : 'Diese Anwendung ist hier nicht zugelassen.') . '</p>');
        }
        if (!$client->allowsRedirect($p['redirect_uri'])) {
            return self::page(400, 'Anmeldung nicht möglich', '<p>Diese Rückkehradresse gehört nicht zu dieser Anwendung.</p>');
        }

        // RFC 9207: every answer names the issuer, so a client can tell which server sent it.
        $back = static fn (array $params): array => [302, '', ['Location' => $p['redirect_uri'] . (str_contains($p['redirect_uri'], '?') ? '&' : '?')
            . http_build_query($params + ($p['state'] === '' ? [] : ['state' => $p['state']]) + ['iss' => $request->origin()]), 'Cache-Control' => 'no-store']];
        $invalid = match (true) {
            $p['response_type'] !== 'code' => ['unsupported_response_type', 'Only the authorization code flow is supported.'],
            $p['code_challenge_method'] !== 'S256' || preg_match('/\A[A-Za-z0-9_-]{43}\z/', $p['code_challenge']) !== 1 => ['invalid_request', 'PKCE with S256 is required.'],
            $p['resource'] !== '' && $p['resource'] !== $request->origin() . Server::PATH => ['invalid_target', 'This server protects only ' . $request->origin() . Server::PATH . '.'],
            default => null,
        };
        if ($invalid !== null) {
            return $back(['error' => $invalid[0], 'error_description' => $invalid[1]]);
        }
        if ($request->method === 'GET') {
            return $this->consentPage(200, $client, $p);
        }
        // Never check Origin here: Claude's and ChatGPT's logins post this form with `Origin: null`,
        // because the page sends no referrer. The password every consent asks for protects it.
        if ($p['decision'] !== 'allow') {
            return $back(['error' => 'access_denied']);
        }

        if ($p['login'] !== '') {
            return $this->secondStep($request, $client, $p, $back);
        }

        $accounts = Accounts::of($this->site);
        try {
            $account = Throttle::of($this->site)->attempt(
                Accounts::normalize($p['email']),
                $request->address,
                static fn (): ?Account => $accounts->logIn($p['email'], $p['password']),
            );
        } catch (TooManyFailures $e) {
            return self::retryAfter($this->consentPage(429, $client, $p, self::TOO_MANY), $e);
        }
        if ($account === null) {
            return $this->consentPage(401, $client, $p, 'E-Mail-Adresse oder Passwort stimmt nicht.');
        }

        return match (SecondFactor::of($this->site)->afterPassword($account)) {
            Stage::Full => $back(['code' => Grants::of($this->site)->issueCode($client, $p['redirect_uri'], $p['code_challenge'], $account)]),
            Stage::Enrol => $this->consentPage(403, $client, $p, 'Du verwaltest Zugänge. Melde dich dafür bitte zuerst auf eurer Website unter /panel an und richte den zweiten Nachweis ein.'),
            Stage::SecondFactor => $this->factorPage(200, $client, $p, Sessions::of($this->site)->start($account, Stage::SecondFactor)[0], $account),
        };
    }

    /**
     * The consent's second step: the session its first step started, and `code` or `passkey` to finish it.
     *
     * @param array<string, string> $p
     * @param \Closure(array<string, string>): array{int, string, array<string, string>} $back
     * @return array{int, string, array<string, string>}
     */
    private function secondStep(Request $request, Client $client, array $p, \Closure $back): array
    {
        $sessions = Sessions::of($this->site);
        $session = $sessions->find($p['login']);
        $account = $session?->stage === Stage::SecondFactor ? Accounts::of($this->site)->find($session->accountId) : null;
        if ($account === null) {
            return $this->consentPage(401, $client, $p, 'Die Anmeldung ist abgelaufen. Melde dich bitte noch einmal an.');
        }
        if ($p['passkey'] !== '') {
            $right = Passkeys::of($this->site)->logIn(json_decode($p['passkey']))?->id === $account->id;
        } else {
            try {
                $right = SecondFactor::of($this->site)->code($account, $p['code'], $request->address);
            } catch (TooManyFailures $e) {
                return self::retryAfter($this->factorPage(429, $client, $p, $p['login'], $account, self::TOO_MANY), $e);
            }
        }
        if (!$right) {
            return $this->factorPage(401, $client, $p, $p['login'], $account, $p['passkey'] !== '' ? 'Mit diesem Passkey klappt die Anmeldung nicht.' : 'Der Code stimmt nicht.');
        }
        $sessions->end($p['login']);

        return $back(['code' => Grants::of($this->site)->issueCode($client, $p['redirect_uri'], $p['code_challenge'], $account)]);
    }

    /**
     * The step after the password: the code from the authenticator app, or the passkey, whichever the
     * account has. The login so far rides along as `login`, never the password.
     *
     * @param array<string, string> $p
     * @return array{int, string, array<string, string>}
     */
    private function factorPage(int $status, Client $client, array $p, string $login, Account $account, string $error = ''): array
    {
        $hidden = '<input type="hidden" name="login" value="' . self::h($login) . '">';
        foreach (self::REQUEST as $key) {
            $hidden .= '<input type="hidden" name="' . $key . '" value="' . self::h($p[$key]) . '">';
        }
        $methods = SecondFactor::of($this->site)->methods($account);
        $nonce = rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
        [$code, $body, $headers] = self::page($status, 'Anmeldung bestätigen', '<p class="lead">Bestätige, dass du es bist, damit <strong>' . self::h($client->host) . '</strong> auf ' . self::h($this->site->config()->hosts[0]) . ' zugreifen darf.</p>'
            . ($error === '' ? '' : '<p class="error" role="alert">' . self::h($error) . '</p>')
            . (in_array('totp', $methods, true)
                ? '<form method="post" action="' . self::AUTHORIZE . '">' . $hidden
                    . '<label>Code aus der App auf deinem Handy<input name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]*" required autofocus></label>'
                    . '<div class="actions"><button name="decision" value="allow">Erlauben</button></div></form>'
                : '')
            . (in_array('passkey', $methods, true)
                // The options come from the panel's own login route, whose challenge works once.
                ? '<form method="post" action="' . self::AUTHORIZE . '" id="passkey-form">' . $hidden
                    . '<input type="hidden" name="decision" value="allow"><input type="hidden" name="passkey">'
                    . '<div class="actions"><button type="button" class="quiet" id="passkey">Mit Passkey bestätigen</button></div></form>'
                    . '<script nonce="' . $nonce . '">document.getElementById("passkey").addEventListener("click",async()=>{const f=document.getElementById("passkey-form");'
                    . 'const o=await(await fetch("/panel/api/login/passkey/options",{method:"POST"})).json();'
                    . 'const c=await navigator.credentials.get({publicKey:PublicKeyCredential.parseRequestOptionsFromJSON(o.publicKey)});'
                    . 'f.passkey.value=JSON.stringify(c.toJSON());f.submit()})</script>'
                : ''));

        return [$code, $body, ['Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; script-src 'nonce-$nonce'; connect-src 'self'; frame-ancestors 'none'"] + $headers];
    }

    /**
     * @param array{int, string, array<string, string>} $answer
     * @return array{int, string, array<string, string>}
     */
    private static function retryAfter(array $answer, TooManyFailures $e): array
    {
        return [$answer[0], $answer[1], $answer[2] + ['Retry-After' => (string) $e->retryAfterSeconds]];
    }

    /**
     * The consent screen: who asks, what they get, and the login that allows it.
     *
     * @param array<string, string> $p the authorization request
     * @return array{int, string, array<string, string>}
     */
    private function consentPage(int $status, Client $client, array $p, string $error = ''): array
    {
        $hidden = '';
        foreach (self::REQUEST as $key) {
            $hidden .= '<input type="hidden" name="' . $key . '" value="' . self::h($p[$key]) . '">';
        }

        return self::page($status, 'Zugriff erlauben', '<p class="lead"><strong>' . self::h($client->host) . '</strong> möchte auf ' . self::h($this->site->config()->hosts[0]) . ' zugreifen.</p>'
            . ($client->name === null ? '' : '<p>Es nennt sich „' . self::h($client->name) . '“.</p>')
            . '<p>Es darf Seiten lesen und Änderungen vorschlagen. Jede Änderung gibst du selbst frei.</p>'
            . '<p>Veröffentlichen darf es nicht.</p>'
            . ($error === '' ? '' : '<p class="error" role="alert">' . self::h($error) . '</p>')
            . '<form method="post" action="' . self::AUTHORIZE . '">' . $hidden
            . '<label>E-Mail-Adresse<input type="email" name="email" autocomplete="username" required value="' . self::h($p['email']) . '"></label>'
            . '<label>Passwort<input type="password" name="password" autocomplete="current-password" required></label>'
            . '<div class="actions"><button name="decision" value="allow">Erlauben</button><button name="decision" value="deny" formnovalidate class="quiet">Ablehnen</button></div>'
            . '</form>');
    }

    /** @return array{int, string, array<string, string>} */
    private function token(Request $request): array
    {
        if ($request->method !== 'POST') {
            return [405, '', ['Allow' => 'POST', 'Cache-Control' => 'no-store']];
        }
        parse_str((string) $request->body, $raw);
        $p = static fn (string $key): string => is_string($raw[$key] ?? null) ? $raw[$key] : '';
        $resource = $p('resource');
        if ($resource !== '' && $resource !== $request->origin() . Server::PATH) {
            return self::tokenError('invalid_target', 'This server protects only ' . $request->origin() . Server::PATH . '.');
        }
        $grants = Grants::of($this->site);
        $tokens = match ($p('grant_type')) {
            'authorization_code' => $grants->exchange($p('code'), $p('client_id'), $p('redirect_uri'), $p('code_verifier')),
            'refresh_token' => $grants->refresh($p('refresh_token'), $p('client_id')),
            default => null,
        };

        return match (true) {
            $tokens instanceof Tokens => self::json(200, $tokens->toJson()),
            $tokens === null => self::tokenError('unsupported_grant_type', 'Use authorization_code or refresh_token.'),
            default => self::tokenError('invalid_grant', $tokens),
        };
    }

    /** @return array{int, string, array<string, string>} */
    private static function tokenError(string $error, string $description): array
    {
        return self::json(400, ['error' => $error, 'error_description' => $description]);
    }

    /**
     * @param array<string, mixed> $body
     * @return array{int, string, array<string, string>}
     */
    private static function json(int $status, array $body): array
    {
        return [$status, json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store']];
    }

    /** @return array{int, string, array<string, string>} */
    private static function page(int $status, string $title, string $body): array
    {
        $html = <<<HTML
            <!doctype html>
            <html lang="de">
            <meta charset="utf-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <meta name="referrer" content="no-referrer">
            <title>{$title}</title>
            <style>
            :root{color-scheme:light dark;--mat:#ecebe8;--paper:#fff;--ink:#1d1d1b;--muted:#5d5c58;--line:#b9b7b1;--error:#9b1c1c}
            @media (prefers-color-scheme:dark){:root{--mat:#1b1b1a;--paper:#262624;--ink:#ecebe7;--muted:#a9a7a1;--line:#5b5a56;--error:#f2a7a7}}
            *{box-sizing:border-box}
            body{margin:0;min-height:100vh;display:grid;place-items:center;padding:16px;background:var(--mat);color:var(--ink);font:16px/1.5 system-ui,-apple-system,"Segoe UI",sans-serif}
            main{width:100%;max-width:26rem;background:var(--paper);padding:32px 28px;border-radius:4px}
            h1{font-size:1.25rem;font-weight:600;margin:0 0 16px}
            p{margin:0 0 12px}.lead{font-size:1.0625rem}
            label{display:block;margin:20px 0 0;color:var(--muted);font-size:.875rem}
            input{display:block;width:100%;margin-top:4px;padding:6px 0;border:0;border-bottom:1px solid var(--line);background:transparent;color:var(--ink);font:inherit;font-size:1rem}
            input:focus{outline:none;border-bottom-color:var(--ink)}
            .actions{display:flex;gap:12px;margin-top:28px}
            button{font:inherit;padding:8px 18px;border:1px solid var(--ink);border-radius:999px;background:var(--ink);color:var(--paper);cursor:pointer}
            button.quiet{background:transparent;color:var(--ink)}
            .error{color:var(--error)}
            </style>
            <main>
            <h1>{$title}</h1>
            {$body}
            </main>
            </html>

            HTML;

        return [$status, $html, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store', 'X-Frame-Options' => 'DENY', 'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'none'", 'Referrer-Policy' => 'no-referrer']];
    }

    private static function h(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}
