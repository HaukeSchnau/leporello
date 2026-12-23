<?php

declare(strict_types=1);

namespace Leporello\Backup;

use Leporello\ContentError;
use Leporello\Deploy\SiteRequest;
use Leporello\Deploy\Sftp;
use Leporello\Http\SnapshotEndpoint;
use Leporello\Media\MediaFile;
use Leporello\Media\Upload;
use Leporello\SiteFiles;
use Leporello\TestHooks;

/**
 * `leporello backup <sftp-url>`, the job a Site's CI runs every night from the Site's repository: it
 * takes the Site's Snapshot through the snapshot endpoint, mirrors the webspace's `media/` over SFTP,
 * stores both as one restic snapshot, and forgets what the retention no longer keeps.
 *
 * The snapshot token comes as a file, `LEPORELLO_SNAPSHOT_TOKEN_FILE`, the SFTP credentials as a
 * Deploy takes them, and the backup repository as Restic says.
 *
 * Every night takes the whole Snapshot, the whole Change log included. A redaction rewrites old log
 * entries and purges old bytes on the Site, so the next night's snapshot holds neither, and the
 * seqs its record lists are fetched again with the rest. Earlier snapshots keep the old values until
 * the retention forgets them: 30 days, or 12 months for a month's last snapshot.
 *
 * A version is named by the hash of its bytes, so one whose bytes on the webspace no longer match its
 * name is damaged there, and its bytes are never stored. The newest backup that holds it whole gives
 * the mirror its good copy, so the retention never forgets the last one. The backup saves everything
 * else, then fails with the damaged files' names.
 *
 * @phpstan-type Answer array{error?: string, snapshot: string, host: string, time: string, head: int, mirrored: int, damaged: list<array{file: string, goodCopy: ?string}>, kept: int, forgotten: list<string>}
 */
final readonly class NightlyBackup
{
    /**
     * @param string $scratch a private folder for this run: the credentials' copies and what restic stores
     * @return Answer the restic snapshot, the newest seq it holds, how many media files it mirrored, the
     *     ones damaged on the webspace, each with the restic snapshot its good copy came from, and the
     *     retention's result; `error` when any is damaged
     */
    public static function run(SiteFiles $site, string $sftpUrl, string $scratch): array
    {
        if ($site->webspace !== null) {
            throw new ContentError('backup runs in the Site\'s repository, as deploy does, not on a webspace.');
        }
        $token = self::snapshotToken();
        $restic = Restic::of($site);
        mkdir("$scratch/sftp", 0700);
        $sftp = Sftp::open($sftpUrl, "$scratch/sftp");
        $folder = "$scratch/backup";
        mkdir($folder, 0700);
        $time = new \DateTimeImmutable(TestHooks::now());

        // The Snapshot first: a file uploaded while the mirror runs is then only extra bytes, never a record without its bytes.
        $entries = self::takeSnapshot($site, $token, "$folder/snapshot.zip");
        [$mirrored, $damaged] = self::mirrorMedia($sftp, "$folder/media", $entries, $restic);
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

    private static function snapshotToken(): string
    {
        $file = getenv('LEPORELLO_SNAPSHOT_TOKEN_FILE');
        if ($file === false || $file === '') {
            throw new ContentError('Set LEPORELLO_SNAPSHOT_TOKEN_FILE to a file with a snapshot token of the Site. leporello snapshot-token:create mints one there.');
        }
        $token = trim((string) @file_get_contents($file));
        if ($token === '') {
            throw new ContentError('LEPORELLO_SNAPSHOT_TOKEN_FILE names a file that cannot be read or is empty.');
        }

        return $token;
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
     * as they were under the Site lock, and with the good copy of a damaged version from an earlier
     * backup, or without the version when there is none.
     *
     * @param array<string, string> $entries the Snapshot's
     * @return array{int, list<array{file: string, goodCopy: ?string}>} how many files the mirror holds, and the damaged ones
     */
    private static function mirrorMedia(Sftp $sftp, string $folder, array $entries, Restic $restic): array
    {
        if ($sftp->list(['media'])['media'] === null) {
            mkdir($folder);
        } else {
            $sftp->run(['get -R media ' . Sftp::quote($folder)]);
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
        foreach ($entries as $name => $bytes) {
            if (str_starts_with($name, 'media/')) {
                $version = MediaFile::fromJson($bytes, $name)->file()['name'];
                if (!is_file(dirname("$folder/" . substr($name, strlen('media/'))) . "/$version")) {
                    throw new ContentError(dirname($name) . "/$version is missing on the webspace, though its record names it, so nothing was stored.");
                }
            }
        }
        $damaged = [];
        foreach ($suspects as $file) {
            $path = dirname($folder) . "/$file";
            [$goodCopy, $bytes] = $restic->newest($file, static fn (string $bytes): bool => Upload::names(basename($file), hash('sha256', $bytes))) ?? [null, null];
            unlink($path);
            if ($bytes === null) {
                $files--;
            } else {
                file_put_contents($path, $bytes);
            }
            $damaged[] = ['file' => $file, 'goodCopy' => $goodCopy];
        }

        return [$files, $damaged];
    }

    /** @param list<array{file: string, goodCopy: ?string}> $damaged */
    private static function damage(array $damaged): string
    {
        $files = array_map(static fn (array $file): string => $file['file'] . ($file['goodCopy'] === null
            ? ' (no backup holds a good copy: replace the file in the panel)'
            : " (good copy in this backup, from {$file['goodCopy']})"), $damaged);

        return 'Everything else is stored, but these files are damaged on the webspace, so their bytes there were not: ' . implode(', ', $files)
            . '. To repair one with a good copy, run leporello restore in a checkout of the Site, then upload the file over SFTP.';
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
