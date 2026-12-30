<?php

declare(strict_types=1);

namespace Leporello\Users;

use Leporello\AtomicFiles;
use Leporello\Content\Ids;
use Leporello\Json;
use Leporello\SiteFiles;

/**
 * Assistant tokens, one file each in `storage/tokens/`, named by the SHA-256 of the token. The token
 * itself is shown once and stored nowhere, so the folder alone authenticates no one.
 *
 * Each token's use sits apart in `storage/token-use/<tk_ ID>.json`: the times of its calls in the
 * last minute and when it was last used. Only a call writes there, so a call never loses a write to
 * the token's own file. Writes to that file hold `storage/tokens.lock`, so a revoke cannot race a
 * renewal that moves the token to a new file.
 */
final readonly class AssistantTokens
{
    public const int CALLS_PER_MINUTE = 60;

    private const string FORMAT = '/\Alep_[A-Za-z0-9_-]{43}\z/';

    private function __construct(
        private string $folder,
        private string $useFolder,
        private AtomicFiles $files,
    ) {}

    public static function of(SiteFiles $site): self
    {
        return new self($site->storage('tokens'), $site->storage('token-use'), new AtomicFiles($site->storage('tmp')));
    }

    /**
     * @param ?int $expiresAt Unix seconds, for a token that OAuth issues
     * @return array{string, AssistantToken} the token, `lep_` plus 256 random bits in URL-safe base64, and its record
     */
    public function create(Account $account, string $name, bool $publish, ?int $expiresAt = null): array
    {
        $secret = self::newSecret();
        $token = new AssistantToken(Ids::new('tk'), $account->id, $name, $publish, gmdate('Y-m-d\TH:i:s\Z'), null, $expiresAt === null ? null : gmdate('Y-m-d\TH:i:s\Z', $expiresAt));
        $this->write(hash('sha256', $secret), $token);

        return [$secret, $token];
    }

    /** The token a request presented, unless it is unknown, revoked or expired. */
    public function find(string $secret): ?AssistantToken
    {
        if (preg_match(self::FORMAT, $secret) !== 1) {
            return null;
        }
        $token = $this->read("$this->folder/" . hash('sha256', $secret) . '.json');

        return $token !== null && $token->revokedAt === null && !self::expired($token) ? $token : null;
    }

    /**
     * Gives the account's token $id a new secret that lasts until $expiresAt, and retires its old
     * one. The record, its publish switch and its use stay, so a connection stays one token.
     *
     * @return ?array{string, AssistantToken} the new secret and the record, or null when the token is revoked or gone
     */
    public function renew(string $accountId, string $id, int $expiresAt): ?array
    {
        return $this->locked(function () use ($accountId, $id, $expiresAt): ?array {
            foreach ($this->all() as $hash => $token) {
                if ($token->id !== $id || $token->accountId !== $accountId) {
                    continue;
                }
                if ($token->revokedAt !== null) {
                    return null;
                }
                $secret = self::newSecret();
                $renewed = new AssistantToken($token->id, $token->accountId, $token->name, $token->publish, $token->createdAt, null, gmdate('Y-m-d\TH:i:s\Z', $expiresAt));
                $this->write(hash('sha256', $secret), $renewed);
                unlink("$this->folder/$hash.json");

                return [$secret, $renewed];
            }

            return null;
        });
    }

    /** The account the token $id works for, whether the token still works or not. */
    public function accountOf(string $id): ?string
    {
        foreach ($this->all() as $token) {
            if ($token->id === $id) {
                return $token->accountId;
            }
        }

        return null;
    }

    /** @return list<AssistantToken> the account's tokens, revoked ones included, oldest first */
    public function ofAccount(string $accountId): array
    {
        $tokens = array_values(array_filter($this->all(), static fn (AssistantToken $token): bool => $token->accountId === $accountId));
        usort($tokens, static fn (AssistantToken $a, AssistantToken $b): int => [$a->createdAt, $a->id] <=> [$b->createdAt, $b->id]);

        return $tokens;
    }

    /** The name of the token a Change set names as its $author, revoked or not, or null when there is none. */
    public function nameOf(string $author): ?string
    {
        foreach ($this->all() as $token) {
            if ($token->author() === $author) {
                return $token->name;
            }
        }

        return null;
    }

    /** Revokes the account's token $id for good, or returns null when the account has no such token. */
    public function revoke(string $accountId, string $id): ?AssistantToken
    {
        return $this->locked(function () use ($accountId, $id): ?AssistantToken {
            foreach ($this->all() as $hash => $token) {
                if ($token->id === $id && $token->accountId === $accountId) {
                    if ($token->revokedAt !== null) {
                        return $token;
                    }
                    $revoked = new AssistantToken($token->id, $token->accountId, $token->name, $token->publish, $token->createdAt, gmdate('Y-m-d\TH:i:s\Z'), $token->expiresAt);
                    $this->write($hash, $revoked);

                    return $revoked;
                }
            }

            return null;
        });
    }

    /** Ends the hour of every token that OAuth gave the account's connections. A token someone made by hand has no end and stays. */
    public function expireConnections(string $accountId): void
    {
        $this->locked(function () use ($accountId): void {
            foreach ($this->all() as $hash => $token) {
                if ($token->accountId === $accountId && $token->expiresAt !== null && $token->revokedAt === null && !self::expired($token)) {
                    $this->write($hash, new AssistantToken($token->id, $token->accountId, $token->name, $token->publish, $token->createdAt, null, gmdate('Y-m-d\TH:i:s\Z')));
                }
            }
        });
    }

    /** Sets the publish switch of the account's token $id, or returns null when the account has no such token or it is revoked. */
    public function setPublish(string $accountId, string $id, bool $publish): ?AssistantToken
    {
        return $this->locked(function () use ($accountId, $id, $publish): ?AssistantToken {
            foreach ($this->all() as $hash => $token) {
                if ($token->id === $id && $token->accountId === $accountId && $token->revokedAt === null) {
                    $switched = new AssistantToken($token->id, $token->accountId, $token->name, $publish, $token->createdAt, null, $token->expiresAt);
                    $this->write($hash, $switched);

                    return $switched;
                }
            }

            return null;
        });
    }

    /**
     * Counts one call against the token's limit of CALLS_PER_MINUTE. A refused call does not count,
     * so a client that waits as told gets through.
     *
     * @return int 0 when the call may go on, or the seconds until it may
     */
    public function admit(AssistantToken $token): int
    {
        $handle = fopen($this->useFile($token->id), 'c+');
        if ($handle === false || !flock($handle, LOCK_EX)) {
            throw new \RuntimeException('Could not lock a token\'s use counter.');
        }
        try {
            $now = time();
            $use = json_decode((string) stream_get_contents($handle), true);
            $recent = array_values(array_filter(
                is_array($use) && is_array($use['recent'] ?? null) ? $use['recent'] : [],
                static fn (mixed $time): bool => is_int($time) && $time > $now - 60,
            ));
            if (count($recent) >= self::CALLS_PER_MINUTE) {
                return max(1, $recent[count($recent) - self::CALLS_PER_MINUTE] + 60 - $now);
            }
            $recent = array_slice([...$recent, $now], -self::CALLS_PER_MINUTE);
            // In place: a rename would leave the lock on the old file.
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string) json_encode(['lastUsedAt' => gmdate('Y-m-d\TH:i:s\Z', $now), 'recent' => $recent]));
            fflush($handle);

            return 0;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    public function lastUsedAt(AssistantToken $token): ?string
    {
        $use = json_decode((string) @file_get_contents($this->useFile($token->id)), true);

        return is_array($use) && is_string($use['lastUsedAt'] ?? null) ? $use['lastUsedAt'] : null;
    }

    /** @return array<string, AssistantToken> every token by the hash its file is named by */
    private function all(): array
    {
        $tokens = [];
        foreach (glob("$this->folder/*.json") ?: [] as $file) {
            $token = $this->read($file);
            if ($token !== null) {
                $tokens[basename($file, '.json')] = $token;
            }
        }

        return $tokens;
    }

    private function read(string $file): ?AssistantToken
    {
        $bytes = @file_get_contents($file);
        $record = is_string($bytes) ? json_decode($bytes) : null;
        if (
            !$record instanceof \stdClass || !is_string($record->id ?? null) || !is_string($record->account ?? null) || !is_string($record->name ?? null)
            || !is_bool($record->publish ?? null) || !is_string($record->createdAt ?? null)
        ) {
            return null;
        }
        $revokedAt = $record->revokedAt ?? null;
        $expiresAt = $record->expiresAt ?? null;
        if (($revokedAt !== null && !is_string($revokedAt)) || ($expiresAt !== null && !is_string($expiresAt))) {
            return null;
        }

        return new AssistantToken($record->id, $record->account, $record->name, $record->publish, $record->createdAt, $revokedAt, $expiresAt);
    }

    private function write(string $hash, AssistantToken $token): void
    {
        $this->files->replace("$this->folder/$hash.json", Json::encode([
            'id' => $token->id,
            'account' => $token->accountId,
            'name' => $token->name,
            'publish' => $token->publish,
            'createdAt' => $token->createdAt,
            'revokedAt' => $token->revokedAt,
            'expiresAt' => $token->expiresAt,
        ]));
    }

    /**
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    private function locked(\Closure $work): mixed
    {
        $lock = fopen(dirname($this->folder) . '/tokens.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new \RuntimeException('Could not lock the tokens.');
        }
        try {
            return $work();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private static function expired(AssistantToken $token): bool
    {
        // Both sides are UTC in one format, so they compare as text.
        return $token->expiresAt !== null && $token->expiresAt <= gmdate('Y-m-d\TH:i:s\Z');
    }

    private static function newSecret(): string
    {
        return 'lep_' . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    private function useFile(string $id): string
    {
        return "$this->useFolder/$id.json";
    }
}
