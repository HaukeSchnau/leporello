<?php

declare(strict_types=1);

namespace Leporello\Users;

use Leporello\AtomicFiles;
use Leporello\Json;
use Leporello\SiteFiles;

/**
 * Panel sessions, one file each in `storage/sessions/`. A file is named by the SHA-256 of its
 * session ID, so the folder alone gives no one a session. Each session has its own CSRF token.
 */
final readonly class Sessions
{
    public const int LIFETIME_SECONDS = 7 * 86400;

    /** How long a session that ran out is still known, so its panel hears that it did: as long as an untouched draft is kept. */
    public const int KNOWN_SECONDS = 90 * 86400;

    private function __construct(
        private string $folder,
        private AtomicFiles $files,
    ) {}

    public static function of(SiteFiles $site): self
    {
        return new self($site->storage('sessions'), new AtomicFiles($site->storage('tmp')));
    }

    /** @return array{string, Session} a fresh session ID, never one a client sent, and its session */
    public function start(Account $account, Stage $stage): array
    {
        $this->sweep();
        $id = self::randomToken();
        $session = new Session($account->id, self::randomToken(), time() + $stage->lifetimeSeconds(), $stage);
        $this->files->replace($this->file($id), Json::encode(['account' => $session->accountId, 'csrf' => $session->csrf, 'expiresAt' => $session->expiresAt, 'stage' => $stage->value]));

        return [$id, $session];
    }

    public function find(string $id): ?Session
    {
        $session = $this->read($id);

        return $session === null || $session->expiresAt <= time() ? null : $session;
    }

    /** Whether $id is a session that ran out, rather than one that was ended or never was. Only its holder can ask. */
    public function ranOut(string $id): bool
    {
        $session = $this->read($id);

        return $session !== null && $session->expiresAt <= time();
    }

    private function read(string $id): ?Session
    {
        if (preg_match('/\A[A-Za-z0-9_-]{43}\z/', $id) !== 1) {
            return null;
        }
        $bytes = @file_get_contents($this->file($id));
        $record = is_string($bytes) ? json_decode($bytes) : null;
        $stage = $record instanceof \stdClass && is_string($record->stage ?? null) ? Stage::tryFrom($record->stage) : null;
        if (!$record instanceof \stdClass || !is_string($record->account ?? null) || !is_string($record->csrf ?? null) || !is_int($record->expiresAt ?? null) || $stage === null) {
            return null;
        }

        return new Session($record->account, $record->csrf, $record->expiresAt, $stage);
    }

    public function end(string $id): void
    {
        if (preg_match('/\A[A-Za-z0-9_-]{43}\z/', $id) === 1) {
            @unlink($this->file($id));
        }
    }

    /** Ends every session of the account, as disabling it or changing its password does. */
    public function endAllOf(string $accountId): void
    {
        foreach (glob("$this->folder/*.json") ?: [] as $file) {
            $record = json_decode((string) @file_get_contents($file));
            if ($record instanceof \stdClass && ($record->account ?? null) === $accountId) {
                @unlink($file);
            }
        }
    }

    /** Deletes sessions that ran out long ago, so they do not pile up. */
    private function sweep(): void
    {
        foreach (glob("$this->folder/*.json") ?: [] as $file) {
            $record = json_decode((string) @file_get_contents($file));
            if (!$record instanceof \stdClass || !is_int($record->expiresAt ?? null) || $record->expiresAt + self::KNOWN_SECONDS <= time()) {
                @unlink($file);
            }
        }
    }

    private function file(string $id): string
    {
        return "$this->folder/" . hash('sha256', $id) . '.json';
    }

    /** 256 random bits in URL-safe base64, 43 characters. */
    private static function randomToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }
}
