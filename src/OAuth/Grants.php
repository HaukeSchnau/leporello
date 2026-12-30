<?php

declare(strict_types=1);

namespace Leporello\OAuth;

use Leporello\AtomicFiles;
use Leporello\Json;
use Leporello\SiteFiles;
use Leporello\Users\Account;
use Leporello\Users\Accounts;
use Leporello\Users\AssistantTokens;

/**
 * What OAuth hands a client after a person consents: a one-time authorization code, then an
 * Assistant token with a refresh token. Codes live in `storage/oauth-codes/` and refresh tokens in
 * `storage/oauth-refresh/`, each file named by the SHA-256 of its secret, so the folders alone grant
 * nothing.
 *
 * A refresh token works once. Using it retires the token's secret and gives out a new secret and a
 * new refresh token. A used refresh token that comes back means a copy is out there, so the whole
 * connection is revoked. A password change ends every connection of the account, since each was
 * granted with the old password, and a disabled account refreshes nothing until an
 * admin enables it again.
 */
final readonly class Grants
{
    public const int ACCESS_SECONDS = 3600;
    private const int CODE_SECONDS = 60;
    private const int REFRESH_SECONDS = 30 * 86400;

    private function __construct(
        private SiteFiles $site,
        private string $codes,
        private string $refreshes,
        private AtomicFiles $files,
    ) {}

    public static function of(SiteFiles $site): self
    {
        return new self($site, $site->storage('oauth-codes'), $site->storage('oauth-refresh'), new AtomicFiles($site->storage('tmp')));
    }

    /** @return string a code, 256 random bits, that the token endpoint takes once within a minute */
    public function issueCode(Client $client, string $redirectUri, string $challenge, Account $account): string
    {
        self::sweep($this->codes);
        $code = self::random();
        $this->files->replace(self::file($this->codes, $code), Json::encode([
            'client' => $client->id,
            'tokenName' => $client->tokenName(),
            'redirectUri' => $redirectUri,
            'challenge' => $challenge,
            'account' => $account->id,
            'password' => $account->passwordMark,
            'expiresAt' => time() + self::CODE_SECONDS,
        ]));

        return $code;
    }

    /**
     * Exchanges a code for tokens. The code is spent by this call whatever it answers, so a code
     * that leaked with a wrong verifier is worth nothing after.
     *
     * @return Tokens|string the tokens, or why the grant is invalid
     */
    public function exchange(string $code, string $clientId, string $redirectUri, string $verifier): Tokens|string
    {
        return $this->locked(fn (): Tokens|string => $this->exchanged($code, $clientId, $redirectUri, $verifier));
    }

    private function exchanged(string $code, string $clientId, string $redirectUri, string $verifier): Tokens|string
    {
        $record = self::take(self::file($this->codes, $code));
        if ($record === null || !is_int($record['expiresAt'] ?? null) || $record['expiresAt'] <= time()) {
            return 'The code is unknown, used or expired.';
        }
        if (($record['client'] ?? null) !== $clientId) {
            return 'The code was issued to another client.';
        }
        if (($record['redirectUri'] ?? null) !== $redirectUri) {
            return 'redirect_uri differs from the authorization request.';
        }
        // RFC 7636 asks for 43 to 128 characters; a shorter verifier could be guessed.
        if (preg_match('/\A[A-Za-z0-9._~-]{43,128}\z/', $verifier) !== 1 || !is_string($record['challenge'] ?? null) || !hash_equals($record['challenge'], self::challenge($verifier))) {
            return 'code_verifier does not match the code_challenge.';
        }
        $account = is_string($record['account'] ?? null) ? Accounts::of($this->site)->find($record['account']) : null;
        $name = $record['tokenName'] ?? null;
        if ($account === null || !is_string($name)) {
            return 'The account is gone.';
        }
        // A consent with the old password may have been on its way as a new one ended them all.
        if (($record['password'] ?? null) !== $account->passwordMark) {
            return 'The password changed since the person consented.';
        }
        [$secret, $token] = AssistantTokens::of($this->site)->create($account, $name, false, time() + self::ACCESS_SECONDS);

        return new Tokens($secret, $this->issueRefresh($account->id, $token->id, $clientId), $token->publish);
    }

    /**
     * Uses a refresh token once: the Assistant token gets a new secret, and the client a new refresh token.
     *
     * @return Tokens|string the tokens, or why the grant is invalid
     */
    public function refresh(string $refreshToken, string $clientId): Tokens|string
    {
        return $this->locked(fn (): Tokens|string => $this->refreshed($refreshToken, $clientId));
    }

    private function refreshed(string $refreshToken, string $clientId): Tokens|string
    {
        $file = self::file($this->refreshes, $refreshToken);
        $json = preg_match('/\Alrt_[A-Za-z0-9_-]{43}\z/', $refreshToken) === 1 ? @file_get_contents($file) : false;
        $record = $json === false ? null : json_decode($json, true);
        if (!is_array($record) || !is_string($record['account'] ?? null) || !is_string($record['token'] ?? null) || !is_string($record['client'] ?? null) || !is_int($record['expiresAt'] ?? null)) {
            return 'The refresh token is unknown.';
        }
        if ($clientId !== $record['client']) {
            return 'The refresh token was issued to another client.';
        }
        $tokens = AssistantTokens::of($this->site);
        if (($record['usedAt'] ?? null) !== null) {
            $tokens->revoke($record['account'], $record['token']);

            return 'The refresh token was used before, so the connection is revoked.';
        }
        // Before the token is spent, so enabling the account again lets the connection go on.
        if (Accounts::of($this->site)->find($record['account']) === null) {
            return 'The account is disabled.';
        }
        if ($record['expiresAt'] <= time()) {
            return 'The refresh token expired.';
        }
        $this->files->replace($file, Json::encode(['usedAt' => time()] + $record));
        $renewed = $tokens->renew($record['account'], $record['token'], time() + self::ACCESS_SECONDS);
        if ($renewed === null) {
            return 'The Assistant token was revoked.';
        }
        [$secret, $token] = $renewed;

        return new Tokens($secret, $this->issueRefresh($record['account'], $token->id, $record['client']), $token->publish);
    }

    /** @return array<string, int> until when a client can still renew each connection, in Unix seconds by the Assistant token's ID */
    public function renewableUntil(): array
    {
        $until = [];
        foreach (glob("$this->refreshes/*.json") ?: [] as $file) {
            $record = json_decode((string) @file_get_contents($file), true);
            if (is_array($record) && is_string($record['token'] ?? null) && is_int($record['expiresAt'] ?? null) && ($record['usedAt'] ?? null) === null) {
                $until[$record['token']] = $record['expiresAt'];
            }
        }

        return $until;
    }

    /** Ends whatever the account granted, as a password change does: each connection, and each consent whose code is still on its way. */
    public function endAllOf(string $accountId): void
    {
        $this->locked(function () use ($accountId): void {
            foreach ([...glob("$this->codes/*.json") ?: [], ...glob("$this->refreshes/*.json") ?: []] as $file) {
                $record = json_decode((string) @file_get_contents($file));
                if ($record instanceof \stdClass && ($record->account ?? null) === $accountId) {
                    @unlink($file);
                }
            }
            AssistantTokens::of($this->site)->expireConnections($accountId);
        });
    }

    /**
     * One at a time, so that no refresh token is used twice, and no connection being renewed outlives a new password.
     *
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    private function locked(\Closure $work): mixed
    {
        $lock = fopen("$this->refreshes/.lock", 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new \RuntimeException('Could not lock the OAuth connections.');
        }
        try {
            return $work();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function issueRefresh(string $accountId, string $tokenId, string $clientId): string
    {
        // A used refresh token stays until it expires, so a reuse is still recognized.
        self::sweep($this->refreshes);
        $refreshToken = 'lrt_' . self::random();
        $this->files->replace(self::file($this->refreshes, $refreshToken), Json::encode([
            'account' => $accountId,
            'token' => $tokenId,
            'client' => $clientId,
            'expiresAt' => time() + self::REFRESH_SECONDS,
            'usedAt' => null,
        ]));

        return $refreshToken;
    }

    /**
     * Reads and deletes a file in one step that only one caller can win: it is renamed first.
     *
     * @return ?array<mixed>
     */
    private function take(string $file): ?array
    {
        $taken = "$file." . bin2hex(random_bytes(8));
        if (!@rename($file, $taken)) {
            return null;
        }
        $record = json_decode((string) file_get_contents($taken), true);
        unlink($taken);

        return is_array($record) ? $record : null;
    }

    /** Deletes the folder's expired records. */
    private static function sweep(string $folder): void
    {
        foreach (glob("$folder/*.json") ?: [] as $file) {
            $record = json_decode((string) @file_get_contents($file), true);
            if (!is_array($record) || !is_int($record['expiresAt'] ?? null) || $record['expiresAt'] <= time()) {
                @unlink($file);
            }
        }
    }

    private static function file(string $folder, string $secret): string
    {
        return "$folder/" . hash('sha256', $secret) . '.json';
    }

    /** The S256 code challenge of a PKCE verifier (RFC 7636). */
    private static function challenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    /** 256 random bits in URL-safe base64, 43 characters. */
    private static function random(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }
}
