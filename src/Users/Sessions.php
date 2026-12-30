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
        $session = new Session($account->id, self::randomToken(), time() + $stage->lifetimeSeconds(), $stage, $account->passwordMark);
        $this->write($this->file($id), $session);

        return [$id, $session];
    }

    public function find(string $id): ?Session
    {
        $session = $this->byId($id);

        return $session === null || $session->expiresAt <= time() ? null : $session;
    }

    /** What names the session $id without opening it: the name of its file. */
    public static function mark(string $id): string
    {
        return hash('sha256', $id);
    }

    /** The session whose mark is $mark, while it lasts. */
    public function marked(string $mark): ?Session
    {
        $session = preg_match('/\A[0-9a-f]{64}\z/', $mark) === 1 ? self::read("$this->folder/$mark.json") : null;

        return $session === null || $session->expiresAt <= time() ? null : $session;
    }

    /** Whether $id is a session that ran out, rather than one that was ended or never was. Only its holder can ask. */
    public function ranOut(string $id): bool
    {
        $session = $this->byId($id);

        return $session !== null && $session->expiresAt <= time();
    }

    private function byId(string $id): ?Session
    {
        return preg_match('/\A[A-Za-z0-9_-]{43}\z/', $id) === 1 ? self::read($this->file($id)) : null;
    }

    private static function read(string $file): ?Session
    {
        $bytes = @file_get_contents($file);
        $record = is_string($bytes) ? json_decode($bytes) : null;
        $stage = $record instanceof \stdClass && is_string($record->stage ?? null) ? Stage::tryFrom($record->stage) : null;
        if (!$record instanceof \stdClass || !is_string($record->account ?? null) || !is_string($record->csrf ?? null) || !is_int($record->expiresAt ?? null) || $stage === null) {
            return null;
        }

        return new Session($record->account, $record->csrf, $record->expiresAt, $stage, is_string($record->password ?? null) ? $record->password : null);
    }

    private function write(string $file, Session $session): void
    {
        $this->files->replace($file, Json::encode(['account' => $session->accountId, 'csrf' => $session->csrf, 'expiresAt' => $session->expiresAt, 'stage' => $session->stage->value]
            + ($session->passwordMark === null ? [] : ['password' => $session->passwordMark])));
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

    /**
     * Puts the sessions of an account whose role changed where a password leads now, $stage: an admin's back to what is
     * asked of an admin, and anyone else's on, when it waited for the second factor an admin has to set up. What its person has
     * not saved stays in their tab.
     */
    public function roleChanged(Account $account, Stage $stage): void
    {
        foreach (glob("$this->folder/*.json") ?: [] as $file) {
            $session = self::read($file);
            if ($session?->accountId !== $account->id || $session->stage === $stage || $session->expiresAt <= time() || ($account->role !== 'admin' && $session->stage !== Stage::Enrol)) {
                continue;
            }
            $ends = time() + $stage->lifetimeSeconds();
            $this->write($file, new Session($account->id, $session->csrf, $stage === Stage::Full ? $ends : min($session->expiresAt, $ends), $stage, $session->passwordMark));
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
        return "$this->folder/" . self::mark($id) . '.json';
    }

    /** 256 random bits in URL-safe base64, 43 characters. */
    private static function randomToken(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }
}
