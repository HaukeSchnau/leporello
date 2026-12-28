<?php

declare(strict_types=1);

namespace Leporello\Backup;

use Leporello\AtomicFiles;
use Leporello\Json;
use Leporello\SiteFiles;
use Leporello\TestHooks;
use Leporello\Users\SnapshotTokens;

/**
 * When a backup over HTTPS was last stored, which the nightly job says once restic has it. Kept in
 * `storage/state/backup.json`, so a restored Site starts without one.
 */
final readonly class LastBackup
{
    /** Nightly, with room for a weekend on which the job's machine was off. */
    private const int LATE = 3 * 86400;

    private function __construct(private SiteFiles $site) {}

    public static function of(SiteFiles $site): self
    {
        return new self($site);
    }

    public function record(): void
    {
        (new AtomicFiles($this->site->storage('tmp')))->replace($this->site->storage('state') . '/backup.json', Json::encode(['storedAt' => TestHooks::now()]));
    }

    public function storedAt(): ?string
    {
        $record = json_decode((string) @file_get_contents($this->site->storagePath('state/backup.json')), true);

        return is_array($record) && is_string($record['storedAt'] ?? null) ? $record['storedAt'] : null;
    }

    /** @return ?array{code: string, message: string} the warning that backups stopped, or that none came although there is a token for them */
    public function warning(): ?array
    {
        $storedAt = $this->storedAt();
        $tokens = array_filter(SnapshotTokens::forBackups($this->site)->list(), static fn (array $token): bool => $token['revokedAt'] === null);
        $since = $storedAt ?? array_values($tokens)[0]['createdAt'] ?? null;
        if ($since === null || TestHooks::time() - (new \DateTimeImmutable($since))->getTimestamp() <= self::LATE) {
            return null;
        }
        $day = (new \DateTimeImmutable($since))->setTimezone($this->site->config()->zone)->format('j.n.Y');

        return ['code' => 'backupLate', 'message' => $storedAt === null
            ? "Die Sicherung ist seit dem $day eingerichtet, aber es kam noch keine an. Sag der Person Bescheid, die eure Website technisch betreut."
            : "Die letzte Sicherung ist vom $day. Seitdem kam keine mehr an. Sag der Person Bescheid, die eure Website technisch betreut."];
    }
}
