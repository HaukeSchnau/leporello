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
use Leporello\Users\Throttle;
use Leporello\Users\TooManyFailures;

/**
 * OAuth 2.1 for Assistants, so Claude and ChatGPT connect through a login and consent screen: the
 * metadata documents of RFC 9728 and RFC 8414, the authorize page, and the token endpoint. Clients
 * identify by Client ID Metadata Documents; there is no registration. The authorize page is the
 * consent screen, and logging in on it is the consent.
 */
final readonly class OAuth
{
    public const string RESOURCE_METADATA = '/.well-known/oauth-protected-resource';
    private const string SERVER_METADATA = '/.well-known/oauth-authorization-server';
    private const string AUTHORIZE = '/panel/oauth/authorize';
    private const string TOKEN = '/panel/oauth/token';

    /** `propose` is what consent grants. `publish` only ever comes from the token's switch. */
    public const array SCOPES = ['propose', 'publish'];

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
                    'resource_name' => $this->site->schema()->allowedHosts()[0],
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
        foreach ([...self::REQUEST, 'email', 'password', 'decision'] as $key) {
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
        if ($p['decision'] !== 'allow') {
            return $back(['error' => 'access_denied']);
        }

        $accounts = Accounts::of($this->site);
        try {
            $account = Throttle::of($this->site)->attempt(
                Accounts::normalize($p['email']),
                $request->address,
                static fn (): ?Account => $accounts->logIn($p['email'], $p['password']),
            );
        } catch (TooManyFailures $e) {
            [$status, $body, $headers] = $this->consentPage(429, $client, $p, 'Zu viele Fehlversuche. Versuch es in ein paar Minuten noch einmal.');

            return [$status, $body, $headers + ['Retry-After' => (string) $e->retryAfterSeconds]];
        }
        if ($account === null) {
            return $this->consentPage(401, $client, $p, 'E-Mail-Adresse oder Passwort stimmt nicht.');
        }

        return $back(['code' => Grants::of($this->site)->issueCode($client, $p['redirect_uri'], $p['code_challenge'], $account)]);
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

        return self::page($status, 'Zugriff erlauben', '<p class="lead"><strong>' . self::h($client->host) . '</strong> möchte auf ' . self::h($this->site->schema()->allowedHosts()[0]) . ' zugreifen.</p>'
            . ($client->name === null ? '' : '<p>Es nennt sich „' . self::h($client->name) . '“.</p>')
            . '<p>Es darf Seiten lesen und Änderungen vorschlagen. Jede Änderung gibst du im Panel frei.</p>'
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
            'refresh_token' => $grants->refresh($p('refresh_token'), $p('client_id') === '' ? null : $p('client_id')),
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
