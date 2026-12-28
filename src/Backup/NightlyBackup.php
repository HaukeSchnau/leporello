<?php

declare(strict_types=1);

namespace Leporello\Backup;

use Leporello\AtomicFiles;
use Leporello\ContentError;
use Leporello\Deploy\SiteRequest;
use Leporello\Deploy\Sftp;
use Leporello\Http\SnapshotEndpoint;
use Leporello\Json;
use Leporello\Media\MediaFile;
use Leporello\Media\Upload;
use Leporello\SiteFiles;
use Leporello\TestHooks;

/**
 * `leporello backup`, the job that runs every night in the Site's repository, away from the webspace: it brings
 * the Site home, stores that as one restic snapshot, and forgets what the retention no longer keeps.
 *
 * - Without an address it fetches everything a restore needs over HTTPS (see Fetch), with the backup token from
 *   the file `LEPORELLO_BACKUP_TOKEN_FILE`. The copy stays in `storage/backup/`, so only what is new travels.
 * - With an SFTP address it takes the Snapshot and mirrors all of `media/` anew. Accounts and submissions stay
 *   behind. The snapshot token comes as the file `LEPORELLO_SNAPSHOT_TOKEN_FILE`, the SFTP credentials as a
 *   Deploy takes them.
 *
 * The backup repository is as Restic says.
 *
 * Every night takes the whole Snapshot, the whole Change log included. A redaction rewrites old log
 * entries and purges old bytes on the Site, so the next night's snapshot holds neither, and the
 * seqs its record lists are fetched again with the rest. Earlier snapshots keep the old values until
 * the retention forgets them: 30 days, or 12 months for a month's last snapshot.
 *
 * A version is named by the hash of its bytes, so one whose bytes on the webspace no longer match its
 * name is damaged there, and its bytes are never stored. The newest backup that holds it whole gives
 * its good copy, so the retention never forgets the last one. The backup saves everything
 * else, then fails with the damaged files' names.
 *
 * @phpstan-type Answer array{error?: string, snapshot: string, host: string, time: string, head: int, mirrored: int, damaged: list<array{file: string, goodCopy: ?string}>, kept: int, forgotten: list<string>, fetched?: int, bytes?: int, accounts?: int, submissions?: int, unknown?: list<string>}
 */
final readonly class NightlyBackup
{
    /** Where a damaged version's good copy came from when it was still here from the night before. */
    private const string HERE = 'mirror';

    /**
     * @param ?string $sftpUrl null to fetch over HTTPS
     * @param string $scratch a private folder for this run: the credentials' copies and what comes over SFTP
     * @return Answer the restic snapshot, the newest seq it holds, how many media files it mirrored, the
     *     ones damaged on the webspace, each with the restic snapshot its good copy came from, and the
     *     retention's result; `error` when any is damaged; over HTTPS also what Fetch says
     */
    public static function run(SiteFiles $site, ?string $sftpUrl, string $scratch): array
    {
        if ($site->webspace !== null) {
            throw new ContentError('backup runs in the Site\'s repository, as deploy does, not on a webspace.');
        }

        return $sftpUrl === null ? self::overHttps($site) : self::overSftp($site, $sftpUrl, $scratch);
    }

    /** @return Answer */
    private static function overHttps(SiteFiles $site): array
    {
        $token = self::secret('LEPORELLO_BACKUP_TOKEN_FILE', 'a backup token of the Site. leporello backup-token:create mints one there.');
        $restic = Restic::of($site);
        $folder = $site->storage('backup');
        chmod($folder, 0700);
        $lock = fopen("$folder/lock", 'c');
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            throw new ContentError('Another backup of this Site is running here.');
        }
        $time = new \DateTimeImmutable(TestHooks::now());

        $got = Fetch::run($site, $token, $folder);
        $damaged = self::repair($folder, $got['suspects'], $restic);
        $hashes = $got['hashes'];
        foreach ($damaged as ['file' => $file, 'goodCopy' => $goodCopy]) {
            unset($hashes[$file]);
            if ($goodCopy !== null) {
                $hashes[$file] = (string) hash_file('sha256', "$folder/$file");
            }
        }
        ksort($hashes, SORT_STRING);
        (new AtomicFiles("$folder/part"))->replace("$folder/files.json", Json::encode((object) $hashes));
        self::requireVersions($folder, $got['snapshot'], $damaged);
        $answer = self::store($restic, $folder, $time, $got['snapshot'], count($hashes), $damaged)
            + ['fetched' => $got['fetched'], 'bytes' => $got['bytes'], 'accounts' => $got['accounts'], 'submissions' => $got['submissions'], 'unknown' => $got['unknown']];
        Fetch::reportStored($site, $token);

        return $answer;
    }

    /** @return Answer */
    private static function overSftp(SiteFiles $site, string $sftpUrl, string $scratch): array
    {
        $token = self::secret('LEPORELLO_SNAPSHOT_TOKEN_FILE', 'a snapshot token of the Site. leporello snapshot-token:create mints one there.');
        $restic = Restic::of($site);
        mkdir("$scratch/sftp", 0700);
        $sftp = Sftp::open($sftpUrl, "$scratch/sftp");
        $folder = "$scratch/backup";
        mkdir($folder, 0700);
        $time = new \DateTimeImmutable(TestHooks::now());

        // The Snapshot first: a file uploaded while the mirror runs is then only extra bytes, never a record without its bytes.
        $entries = self::takeSnapshot($site, $token, "$folder/snapshot.zip");
        [$files, $suspects] = self::mirrorMedia($sftp, "$folder/media");
        self::requireVersions($folder, $entries, []);
        $damaged = self::repair($folder, $suspects, $restic);
        $lost = array_filter($damaged, static fn (array $file): bool => $file['goodCopy'] === null);

        return self::store($restic, $folder, $time, $entries, $files - count($lost), $damaged);
    }

    /**
     * @param array<string, string> $entries the Snapshot's
     * @param list<array{file: string, goodCopy: ?string}> $damaged
     * @return Answer
     */
    private static function store(Restic $restic, string $folder, \DateTimeImmutable $time, array $entries, int $mirrored, array $damaged): array
    {
        $id = $restic->store($folder, $time);

        return ($damaged === [] ? [] : ['error' => self::damage($damaged)]) + [
            'snapshot' => $id,
            'host' => $restic->host,
            'time' => $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'head' => self::head($entries),
            'mirrored' => $mirrored,
            'damaged' => $damaged,
            ...$restic->forget(),
        ];
    }

    private static function secret(string $variable, string $what): string
    {
        $file = getenv($variable);
        if ($file === false || $file === '') {
            throw new ContentError("Set $variable to a file with $what");
        }
        $secret = trim((string) @file_get_contents($file));
        if ($secret === '') {
            throw new ContentError("$variable names a file that cannot be read or is empty.");
        }

        return $secret;
    }

    /**
     * Writes the Site's Snapshot to $file and checks it against the allowlist.
     *
     * @return array<string, string> its entries by name
     */
    private static function takeSnapshot(SiteFiles $site, string $token, string $file): array
    {
        [$status, , $zip] = SiteRequest::send($site, 'POST', SnapshotEndpoint::PATH, ["Authorization: Bearer $token"]);
        if ($status !== 200) {
            throw new ContentError(match ($status) {
                0 => 'Could not reach the Site for its snapshot.',
                401 => 'The Site answered 401 to the snapshot request: the snapshot token is unknown or revoked.',
                default => "The Site answered $status to the snapshot request.",
            });
        }
        file_put_contents($file, $zip);

        return Snapshot::entries($file);
    }

    /**
     * Copies the webspace's `media/` into $folder, every file but the records, which the Snapshot holds
     * as they were under the Site lock.
     *
     * @return array{int, list<string>} how many files the mirror holds, and the versions among them that are damaged
     */
    private static function mirrorMedia(Sftp $sftp, string $folder): array
    {
        if ($sftp->list(['media'])['media'] === null) {
            mkdir($folder);
        } else {
            $sftp->run([['get -R', 'media', $folder]]);
        }
        $files = 0;
        $suspects = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (!$file instanceof \SplFileInfo) {
                continue;
            }
            if ($file->getFilename() === 'media.json') {
                unlink($file->getPathname());
                continue;
            }
            $files++;
            if (Upload::isDamaged($file->getPathname())) {
                $suspects[] = 'media' . substr($file->getPathname(), strlen($folder));
            }
        }
        sort($suspects, SORT_STRING);

        return [$files, $suspects];
    }

    /**
     * Refuses a backup without the bytes of a version that a record names.
     *
     * @param array<string, string> $entries the Snapshot's
     * @param list<array{file: string, goodCopy: ?string}> $damaged versions that may be missing, since the job names them
     */
    private static function requireVersions(string $folder, array $entries, array $damaged): void
    {
        foreach ($entries as $name => $bytes) {
            if (str_starts_with($name, 'media/')) {
                $version = dirname($name) . '/' . MediaFile::fromJson($bytes, $name)->file()['name'];
                if (!is_file("$folder/$version") && !in_array($version, array_column($damaged, 'file'), true)) {
                    throw new ContentError("$version is missing on the webspace, though its record names it, so nothing was stored.");
                }
            }
        }
    }

    /**
     * Gives $folder the good copy of each version that is damaged on the webspace: the one still here from the
     * night before, or else the newest in the backups. Without either, the version stays out.
     *
     * @param list<string> $suspects
     * @return list<array{file: string, goodCopy: ?string}>
     */
    private static function repair(string $folder, array $suspects, Restic $restic): array
    {
        $damaged = [];
        foreach ($suspects as $file) {
            $path = "$folder/$file";
            $isGood = static fn (): bool => is_file($path) && !Upload::isDamaged($path);
            is_dir(dirname($path)) || mkdir(dirname($path), 0700, true);
            $damaged[] = ['file' => $file, 'goodCopy' => $isGood() ? self::HERE : $restic->newest($file, $path, $isGood)];
        }

        return $damaged;
    }

    /** @param list<array{file: string, goodCopy: ?string}> $damaged */
    private static function damage(array $damaged): string
    {
        $files = array_map(static fn (array $file): string => $file['file'] . ($file['goodCopy'] === null
            ? ' (no backup holds a good copy: replace the file in the panel)'
            : ' (good copy in this backup' . ($file['goodCopy'] === self::HERE ? ')' : ", from {$file['goodCopy']})")), $damaged);

        return 'Everything else is stored, but these files are damaged on the webspace, so their bytes there were not: ' . implode(', ', $files)
            . '. To repair one with a good copy, run leporello restore in a checkout of the Site, then upload the file to the webspace.';
    }

    /** @param array<string, string> $entries */
    private static function head(array $entries): int
    {
        $head = 0;
        foreach (array_keys($entries) as $name) {
            if (preg_match('~\Acontent/\.changes/log/[0-9]{4}/([0-9]{8})\.json\z~', $name, $match) === 1) {
                $head = max($head, (int) $match[1]);
            }
        }

        return $head;
    }
}
