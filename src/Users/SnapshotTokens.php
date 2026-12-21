<?php

declare(strict_types=1);

namespace Leporello\Users;

use Leporello\AtomicFiles;
use Leporello\Content\Ids;
use Leporello\Json;
use Leporello\SiteFiles;

/**
 * Snapshot tokens, stored like Assistant tokens but in a folder of their own, `storage/snapshot-tokens/`,
 * and with their own `lps_` prefix. Neither kind's lookup reads the other's folder, so an Assistant
 * token can never fetch a snapshot and a snapshot token can never call the MCP endpoint.
 *
 * When a token was last used sits in `storage/token-use/<sn_ ID>.json`, beside the Assistant tokens' use.
 */
final readonly class SnapshotTokens
{
    private const string FORMAT = '/\Alps_[A-Za-z0-9_-]{43}\z/';

    private function __construct(
        private string $folder,
        private string $useFolder,
        private AtomicFiles $files,
    ) {}

    public static function of(SiteFiles $site): self
    {
        return new self($site->storage('snapshot-tokens'), $site->storage('token-use'), new AtomicFiles($site->storage('tmp')));
    }

    /** @return array{string, SnapshotToken} the token, `lps_` plus 256 random bits in URL-safe base64, and its record */
    public function create(string $name): array
    {
        $secret = 'lps_' . rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $token = new SnapshotToken(Ids::new('sn'), $name, gmdate('Y-m-d\TH:i:s\Z'), null);
        $this->write(hash('sha256', $secret), $token);

        return [$secret, $token];
    }

    /** The token a request presented, unless it is unknown or revoked. Finding it counts as using it. */
    public function use(string $secret): ?SnapshotToken
    {
        if (preg_match(self::FORMAT, $secret) !== 1) {
            return null;
        }
        $token = $this->read("$this->folder/" . hash('sha256', $secret) . '.json');
        if ($token === null || $token->revokedAt !== null) {
            return null;
        }
        $this->files->replace($this->useFile($token->id), Json::encode(['lastUsedAt' => gmdate('Y-m-d\TH:i:s\Z')]));

        return $token;
    }

    /** @return list<array{id: string, name: string, createdAt: string, lastUsedAt: ?string, revokedAt: ?string}> every token, revoked ones included, oldest first */
    public function list(): array
    {
        $tokens = array_values($this->all());
        usort($tokens, static fn (SnapshotToken $a, SnapshotToken $b): int => [$a->createdAt, $a->id] <=> [$b->createdAt, $b->id]);

        return array_map(fn (SnapshotToken $token): array => $token->toJson($this->lastUsedAt($token->id)), $tokens);
    }

    /**
     * Revokes the token $id for good.
     *
     * @return ?array{id: string, name: string, createdAt: string, lastUsedAt: ?string, revokedAt: ?string} null when there is no such token
     */
    public function revoke(string $id): ?array
    {
        foreach ($this->all() as $hash => $token) {
            if ($token->id === $id) {
                if ($token->revokedAt === null) {
                    $token = new SnapshotToken($token->id, $token->name, $token->createdAt, gmdate('Y-m-d\TH:i:s\Z'));
                    $this->write($hash, $token);
                }

                return $token->toJson($this->lastUsedAt($id));
            }
        }

        return null;
    }

    private function lastUsedAt(string $id): ?string
    {
        $use = json_decode((string) @file_get_contents($this->useFile($id)), true);

        return is_array($use) && is_string($use['lastUsedAt'] ?? null) ? $use['lastUsedAt'] : null;
    }

    /** @return array<string, SnapshotToken> every token by the hash its file is named by */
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

    private function read(string $file): ?SnapshotToken
    {
        $bytes = @file_get_contents($file);
        $record = is_string($bytes) ? json_decode($bytes) : null;
        if (!$record instanceof \stdClass || !is_string($record->id ?? null) || !is_string($record->name ?? null) || !is_string($record->createdAt ?? null)) {
            return null;
        }
        $revokedAt = $record->revokedAt ?? null;

        return $revokedAt === null || is_string($revokedAt) ? new SnapshotToken($record->id, $record->name, $record->createdAt, $revokedAt) : null;
    }

    private function write(string $hash, SnapshotToken $token): void
    {
        $this->files->replace("$this->folder/$hash.json", Json::encode([
            'id' => $token->id,
            'name' => $token->name,
            'createdAt' => $token->createdAt,
            'revokedAt' => $token->revokedAt,
        ]));
    }

    private function useFile(string $id): string
    {
        return "$this->useFolder/$id.json";
    }
}
