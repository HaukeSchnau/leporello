<?php

declare(strict_types=1);

namespace Leporello\Users;

use lbuchs\WebAuthn\WebAuthn;
use lbuchs\WebAuthn\WebAuthnException;
use Leporello\AtomicFiles;
use Leporello\Json;
use Leporello\SiteFiles;
use Leporello\TestHooks;

/**
 * Passkey ceremonies (WebAuthn): registering one for an account, and logging in with one, which needs
 * no password because the authenticator verifies its person itself. lbuchs/webauthn checks the
 * authenticator's data and signatures.
 *
 * The relying party is the Site's host the browser was on, and only a host in `site/config.php`
 * counts, over `https://` with no port. The options leave the RP ID out, so the browser fills in its
 * own host, and the server checks that host against the config; the request's Host header is never read.
 *
 * Each ceremony's challenge lasts five minutes and works once. It carries its end and the Site's seal,
 * so asking for one stores nothing: anyone may ask, and a flood must neither fill the disk nor lock
 * people out. Only a challenge that was used is kept, in `storage/challenges/`, until it runs out.
 */
final readonly class Passkeys
{
    private const int CHALLENGE_SECONDS = 5 * 60;

    /** A challenge's end and its random bytes, before the seal. */
    private const int HEAD_BYTES = 4 + 16;

    /** ES256 and RS256, what authenticators offer. */
    private const array ALGORITHMS = [-7, -257];

    /** @param non-empty-list<string> $hosts */
    private function __construct(
        private string $folder,
        private AtomicFiles $files,
        private array $hosts,
        private Accounts $accounts,
    ) {}

    public static function of(SiteFiles $site): self
    {
        return new self($site->storage('challenges'), new AtomicFiles($site->storage('tmp')), $site->config()->hosts, Accounts::of($site));
    }

    /**
     * The options `navigator.credentials.create()` takes, in WebAuthn's JSON form. The passkey is
     * discoverable, so it can log in without an address, and its authenticator must verify its person.
     *
     * @return array<string, mixed>
     */
    public function registration(Account $account): array
    {
        return [
            'rp' => ['name' => $this->hosts[0]],
            'user' => ['id' => self::base64url($account->id), 'name' => $account->email, 'displayName' => $account->email],
            'challenge' => $this->challenge('register', $account->id),
            'pubKeyCredParams' => array_map(static fn (int $alg): array => ['type' => 'public-key', 'alg' => $alg], self::ALGORITHMS),
            'timeout' => self::CHALLENGE_SECONDS * 1000,
            'attestation' => 'none',
            'authenticatorSelection' => ['residentKey' => 'required', 'requireResidentKey' => true, 'userVerification' => 'required'],
            'excludeCredentials' => array_map(
                static fn (Passkey $passkey): array => ['type' => 'public-key', 'id' => $passkey->id],
                $this->accounts->secondFactors($account->id)->passkeys,
            ),
        ];
    }

    /**
     * Registers the passkey `navigator.credentials.create()` answered, as its `toJSON()` gives it.
     *
     * @return ?Passkey null when the answer does not check out
     */
    public function register(Account $account, mixed $credential): ?Passkey
    {
        $response = self::response($credential, ['clientDataJSON', 'attestationObject']);
        $checked = $response === null ? null : $this->check($response['clientDataJSON'], 'register', $account->id);
        if ($response === null || $checked === null) {
            return null;
        }
        [$webAuthn, $challenge, $rpId] = $checked;
        try {
            $made = $webAuthn->processCreate($response['clientDataJSON'], $response['attestationObject'], $challenge, true, true, false);
        } catch (WebAuthnException) {
            return null;
        }
        $id = is_string($made->credentialId ?? null) ? self::base64url($made->credentialId) : null;
        $key = is_string($made->credentialPublicKey ?? null) ? $made->credentialPublicKey : null;
        if ($id === null || $key === null || $this->accounts->passkey($id) !== null || !$this->useUp($challenge)) {
            return null;
        }
        $passkey = new Passkey($id, $key, $rpId, is_int($made->signatureCounter ?? null) ? $made->signatureCounter : 0, TestHooks::now(), null);
        $this->accounts->addPasskey($account->id, $passkey);

        return $passkey;
    }

    /**
     * The options `navigator.credentials.get()` takes. They name no passkeys, so the browser offers
     * whichever it holds for this host.
     *
     * @return array<string, mixed>
     */
    public function loginOptions(): array
    {
        return ['challenge' => $this->challenge('login', null), 'timeout' => self::CHALLENGE_SECONDS * 1000, 'userVerification' => 'required'];
    }

    /**
     * The account the passkey in `navigator.credentials.get()`'s answer belongs to, when its
     * signature checks out. Every failure is null.
     */
    public function logIn(mixed $credential): ?Account
    {
        $response = self::response($credential, ['clientDataJSON', 'authenticatorData', 'signature']);
        $id = $credential instanceof \stdClass && is_string($credential->id ?? null) ? $credential->id : null;
        $checked = $response === null ? null : $this->check($response['clientDataJSON'], 'login', null);
        $found = $id === null ? null : $this->accounts->passkey($id);
        if ($response === null || $checked === null || $found === null) {
            return null;
        }
        [$account, $passkey] = $found;
        // A passkey names its account; one that names another belongs to no one here.
        $sent = $credential->response instanceof \stdClass ? $credential->response->userHandle ?? null : null;
        $handle = is_string($sent) && $sent !== '' ? self::binary($sent) : null;
        if (is_string($sent) && $sent !== '' && ($handle === null || !hash_equals($account->id, $handle))) {
            return null;
        }
        [$webAuthn, $challenge] = $checked;
        try {
            $webAuthn->processGet($response['clientDataJSON'], $response['authenticatorData'], $response['signature'], $passkey->publicKey, $challenge, $passkey->signCount, true, true);
        } catch (WebAuthnException) {
            return null;
        }
        if (!$this->useUp($challenge)) {
            return null;
        }
        $this->accounts->passkeyUsed($account->id, $passkey->id, $webAuthn->getSignatureCounter() ?? 0);

        return $account;
    }

    /** A fresh challenge for one ceremony: its end, 16 random bytes and the Site's seal. */
    private function challenge(string $purpose, ?string $accountId): string
    {
        $head = pack('N', time() + self::CHALLENGE_SECONDS) . random_bytes(16);

        return self::base64url($head . $this->seal($head, $purpose, $accountId));
    }

    /**
     * Checks that the challenge the browser signed is this Site's, for this ceremony and still good,
     * and finds the relying party its origin names.
     *
     * @return ?array{WebAuthn, string, string} the checker for that relying party, the challenge's bytes and the RP ID
     */
    private function check(string $clientDataJson, string $purpose, ?string $accountId): ?array
    {
        $clientData = json_decode($clientDataJson);
        if (!$clientData instanceof \stdClass || !is_string($clientData->challenge ?? null) || !is_string($clientData->origin ?? null)) {
            return null;
        }
        $challenge = self::binary($clientData->challenge);
        $rpId = $this->rpId($clientData->origin);
        if ($rpId === null || $challenge === null || strlen($challenge) !== self::HEAD_BYTES + 32) {
            return null;
        }
        $head = substr($challenge, 0, self::HEAD_BYTES);
        if (!hash_equals($this->seal($head, $purpose, $accountId), substr($challenge, self::HEAD_BYTES)) || self::endOf($challenge) <= time()) {
            return null;
        }

        return [new WebAuthn($this->hosts[0], $rpId, null, true), $challenge, $rpId];
    }

    /** Uses the challenge up. Whoever creates its file uses it, so two requests with it never both pass. */
    private function useUp(string $challenge): bool
    {
        foreach (glob("$this->folder/*.json") ?: [] as $file) {
            $used = json_decode((string) @file_get_contents($file));
            // A minute late, so a request that checked the challenge just before its end still finds the file.
            if (!$used instanceof \stdClass || !is_int($used->expiresAt ?? null) || $used->expiresAt + 60 <= time()) {
                @unlink($file);
            }
        }

        return $this->files->create("$this->folder/" . hash('sha256', $challenge) . '.json', Json::encode(['expiresAt' => self::endOf($challenge)]));
    }

    private static function endOf(string $challenge): int
    {
        /** @var array{1: int} $end */
        $end = unpack('N', $challenge);

        return $end[1];
    }

    private function seal(string $head, string $purpose, ?string $accountId): string
    {
        return hash_hmac('sha256', "$purpose\n$accountId\n$head", $this->files->key("$this->folder/.key"), true);
    }

    /** The configured host whose panel $origin is. Browsers treat localhost as secure, so it may come over plain HTTP. */
    private function rpId(string $origin): ?string
    {
        foreach ($this->hosts as $host) {
            if ($origin === "https://$host" || ($host === 'localhost' && preg_match('~\Ahttp://localhost(?::[0-9]{1,5})?\z~', $origin) === 1)) {
                return $host;
            }
        }

        return null;
    }

    /**
     * The decoded fields of a credential's `response`, when each of $fields is base64url.
     *
     * @param list<string> $fields
     * @return ?array<string, string>
     */
    private static function response(mixed $credential, array $fields): ?array
    {
        $response = $credential instanceof \stdClass ? ($credential->response ?? null) : null;
        if (!$response instanceof \stdClass) {
            return null;
        }
        $decoded = [];
        foreach ($fields as $field) {
            $value = is_string($response->{$field} ?? null) ? self::binary($response->{$field}) : null;
            if ($value === null) {
                return null;
            }
            $decoded[$field] = $value;
        }

        return $decoded;
    }

    private static function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function binary(string $base64url): ?string
    {
        if (preg_match('/\A[A-Za-z0-9_-]*\z/', $base64url) !== 1) {
            return null;
        }
        $bytes = base64_decode(strtr($base64url, '-_', '+/'), true);

        return $bytes === false ? null : $bytes;
    }
}
