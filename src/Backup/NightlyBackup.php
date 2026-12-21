<?php

declare(strict_types=1);

namespace Leporello\Backup;

use Leporello\ContentError;
use Leporello\Deploy\SiteRequest;
use Leporello\Deploy\Sftp;
use Leporello\Http\SnapshotEndpoint;
use Leporello\Media\MediaFile;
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
 * @phpstan-type Answer array{snapshot: string, host: string, time: string, head: int, mirrored: int, kept: int, forgotten: list<string>}
 */
final readonly class NightlyBackup
{
    /**
     * @param string $scratch a private folder for this run: the credentials' copies and what restic stores
     * @return Answer the restic snapshot, the newest seq it holds, how many media files it mirrored, and the retention's result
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
        $mirrored = self::mirrorMedia($sftp, "$folder/media", $entries);
        $id = $restic->store($folder, $time);

        return [
            'snapshot' => $id,
            'host' => $restic->host,
            'time' => $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'head' => self::head($entries),
            'mirrored' => $mirrored,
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
     * as they were under the Site lock.
     *
     * @param array<string, string> $entries the Snapshot's
     * @return int how many files the mirror holds
     */
    private static function mirrorMedia(Sftp $sftp, string $folder, array $entries): int
    {
        if ($sftp->list(['media'])['media'] === null) {
            mkdir($folder);
        } else {
            $sftp->run(['get -R media ' . Sftp::quote($folder)]);
        }
        $files = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->getFilename() === 'media.json') {
                unlink($file->getPathname());
            } else {
                $files++;
            }
        }
        foreach ($entries as $name => $bytes) {
            if (str_starts_with($name, 'media/')) {
                $version = MediaFile::fromJson($bytes, $name)->file()['name'];
                if (!is_file(dirname("$folder/" . substr($name, strlen('media/'))) . "/$version")) {
                    throw new ContentError(dirname($name) . "/$version is missing on the webspace, though its record names it, so nothing was stored.");
                }
            }
        }

        return $files;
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
