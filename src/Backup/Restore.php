<?php

declare(strict_types=1);

namespace Leporello\Backup;

use Leporello\AtomicFiles;
use Leporello\Changes\Publish;
use Leporello\ContentError;
use Leporello\Content\Ids;
use Leporello\Media\Library;
use Leporello\Media\Upload;
use Leporello\Media\Uses;
use Leporello\SiteFiles;

/**
 * Puts a snapshot back on the webspace: the Pages, the pending Change sets, the log, the format and
 * the media records become the snapshot's. Media bytes stay, as they do in the library. A rollback
 * past a content format step that cannot be reversed restores the snapshot its Deploy took.
 *
 * Before it writes, it keeps what it replaces in a zip of its own, which it writes only once, so a
 * restore run again keeps the Content from before the first run. It writes in place under the Site
 * lock rather than swapping `content/`, since every process locks `content/.changes/lock`, which must
 * stay one file. A write that fails puts the Content back as it was. The format goes last, so a
 * restore the process dies in leaves the Content at the newer format, where the rollback that runs
 * again starts over. Safe to repeat.
 */
final readonly class Restore
{
    private const string FORMAT = 'content/.changes/format.json';

    /**
     * @param string $snapshot the snapshot zip
     * @param string $replaced where to keep the Content the restore replaces
     * @return array{format: int, pages: int, pending: int, log: int, media: int} what the Content holds now
     */
    public static function snapshot(SiteFiles $site, Publish $publish, string $snapshot, string $replaced): array
    {
        $entries = Snapshot::entries($snapshot);

        return $publish->hold(static function () use ($site, $entries, $replaced): array {
            $files = new AtomicFiles("$site->content/.changes/tmp");
            $current = Snapshot::read($site);
            $isFirstRun = !is_file($replaced);
            if ($isFirstRun) {
                (new AtomicFiles($site->storage('tmp')))->replace($replaced, Snapshot::zip($site, $current));
            }
            try {
                self::replace($site, $files, $current, $entries);
            } catch (\Throwable $e) {
                try {
                    self::replace($site, $files, $entries, $current);
                } catch (\Throwable $again) {
                    throw new \RuntimeException("{$e->getMessage()} Putting the Content back failed too: {$again->getMessage()}", previous: $e);
                }
                if ($isFirstRun) {
                    // Nothing was replaced, and the next restore keeps the Content as it is by then.
                    unlink($replaced);
                }
                throw $e;
            }
            // The where-used index counts seqs of the log it was built from, which is not this one.
            (new Uses($site->content, $files))->forget();
            Library::of($site)->settleAll();

            $count = static fn (string $pattern): int => count(preg_grep($pattern, array_keys($entries)) ?: []);
            $decoded = json_decode($entries[self::FORMAT], true);

            return [
                'format' => is_array($decoded) && is_int($decoded['format'] ?? null) ? $decoded['format'] : 1,
                'pages' => $count('~/page\.json\z~'),
                'pending' => $count('~\Acontent/\.changes/pending/~'),
                'log' => $count('~\Acontent/\.changes/log/~'),
                'media' => $count('~\Amedia/~'),
            ];
        });
    }

    /**
     * Makes the Content $new where it is $old, or partly $new already, and its format last. Only files
     * that differ are written.
     *
     * @param array<string, string> $old bytes by entry name
     * @param array<string, string> $new
     */
    private static function replace(SiteFiles $site, AtomicFiles $files, array $old, array $new): void
    {
        $root = dirname($site->content);
        $write = static function (string $name, string $bytes) use ($root, $files): void {
            if (@file_get_contents("$root/$name") !== $bytes) {
                self::folder(dirname("$root/$name"));
                $files->replace("$root/$name", $bytes);
            }
        };
        foreach (array_diff_key($new, [self::FORMAT => true]) as $name => $bytes) {
            $write($name, $bytes);
        }
        foreach (array_keys(array_diff_key($old, $new)) as $name) {
            if (!@unlink("$root/$name") && is_file("$root/$name")) {
                throw new \RuntimeException("Could not delete $name.");
            }
            // A Page created or moved since leaves no folder behind, unless other Pages live below it.
            $folder = str_ends_with($name, '/page.json') ? dirname("$root/$name") : $site->content;
            while ($folder !== $site->content && @rmdir($folder)) {
                $folder = dirname($folder);
            }
        }
        if (isset($new[self::FORMAT])) {
            $write(self::FORMAT, $new[self::FORMAT]);
        }
    }

    /**
     * Brings one of the Site's restic snapshots back, as `leporello restore` does: the media bytes of
     * its mirror first, then its Snapshot through snapshot(), which keeps the Content it replaces in
     * `storage/snapshots/restic-<ID>.replaced.zip`. A media file that is missing or has other bytes
     * than the mirror gets the mirror's; one the mirror lacks stays. Safe to repeat.
     *
     * A version whose bytes in the mirror do not hash to its name was damaged when the backup ran, and a file
     * whose bytes are not those `files.json` names was damaged since. Either is named in `damaged` and never written.
     *
     * Accounts and submissions don't go into the repository: they come out as an archive for the webspace
     * (see privateFiles()), when the backup has them and the private key is there.
     *
     * @param string $snapshot `latest` or a restic snapshot's ID
     * @param ?string $privateKey the private backup key, or null to leave accounts and submissions sealed
     * @param string $scratch an empty private folder, which restic restores into
     * @return array{snapshot: string, time: string, restored: array{format: int, pages: int, pending: int, log: int, media: int}, copied: int, damaged: list<string>, replaced: string, private?: array<string, string|int>} the media files written, and those damaged in the backup
     */
    public static function fromBackup(SiteFiles $site, Publish $publish, Restic $restic, string $snapshot, ?string $privateKey, string $scratch): array
    {
        $found = $restic->restore($snapshot, $scratch);
        // A broken snapshot or the wrong key stops the restore before it adds a single byte.
        Snapshot::entries("$scratch/snapshot.zip");
        $private = is_file("$scratch/private.sealed") ? self::privateFiles($site, "$scratch/private.sealed", $found['id'], $privateKey, $scratch) : null;
        $hashes = json_decode((string) @file_get_contents("$scratch/files.json"), true);
        $mirror = self::mirrored("$scratch/media");
        $media = dirname($site->content) . '/media';
        $files = new AtomicFiles($site->storage('tmp'));
        [$copied, $damaged] = [0, []];
        foreach ($mirror as $name) {
            $hash = hash_file('sha256', "$scratch/media/$name");
            if (Upload::isDamaged("$scratch/media/$name") || (is_array($hashes) && ($hashes["media/$name"] ?? null) !== $hash)) {
                $damaged[] = "media/$name";
            } elseif (!is_file("$media/$name") || hash_file('sha256', "$media/$name") !== $hash) {
                self::folder(dirname("$media/$name"));
                $files->replaceWithCopy("$media/$name", "$scratch/media/$name");
                $copied++;
            }
        }
        $replaced = "restic-{$found['id']}.replaced.zip";
        $restored = self::snapshot($site, $publish, "$scratch/snapshot.zip", $site->storage('snapshots') . "/$replaced");

        return ['snapshot' => $found['id'], 'time' => $found['time'], 'restored' => $restored, 'copied' => $copied, 'damaged' => $damaged, 'replaced' => "storage/snapshots/$replaced"] + ($private === null ? [] : ['private' => $private]);
    }

    /**
     * Opens accounts and submissions into `storage/restored/<snapshot>.tar.gz`, which unpacks in a docroot to
     * the `storage/` they came from, each file readable by its owner alone. They stay out of this repository's
     * own `storage/`, which may hold a developer's test accounts.
     *
     * @return array<string, string|int> the archive with what it holds, or why there is none
     */
    private static function privateFiles(SiteFiles $site, string $sealed, string $snapshot, ?string $privateKey, string $scratch): array
    {
        if ($privateKey === null) {
            return ['sealed' => 'The backup holds accounts and submissions too. Set LEPORELLO_BACKUP_KEY_FILE to the file with the private backup key to restore them.'];
        }
        file_put_contents("$scratch/private.zip", BackupKey::open((string) file_get_contents($sealed), $privateKey));
        $files = PrivateFiles::entries("$scratch/private.zip");
        foreach ($files as $path => $bytes) {
            is_dir(dirname("$scratch/private/storage/$path")) || mkdir(dirname("$scratch/private/storage/$path"), 0700, true);
            file_put_contents("$scratch/private/storage/$path", $bytes);
            chmod("$scratch/private/storage/$path", 0600);
        }
        is_dir("$scratch/private/storage") || mkdir("$scratch/private/storage", 0700, true);
        $archive = $site->storage('restored') . "/$snapshot.tar.gz";
        touch($archive);
        chmod($archive, 0600);
        $tar = proc_open(['tar', '-czf', $archive, '-C', "$scratch/private", 'storage'], [1 => STDERR, 2 => STDERR], $pipes, null, ['COPYFILE_DISABLE' => '1'] + getenv());
        if (!is_resource($tar) || proc_close($tar) !== 0) {
            throw new ContentError('tar could not write the archive of accounts and submissions.');
        }

        return ['archive' => "storage/restored/$snapshot.tar.gz", ...PrivateFiles::count($files), 'do' => 'Unpack it in the docroot as the docroot\'s owner, with tar -xzpf, before or after the Deploy, and then delete it here and there: it holds password hashes, second factors and what visitors sent.'];
    }

    /**
     * The files of a media mirror, each a file of a media file's folder, never its record.
     *
     * @return list<string> paths below the mirror
     */
    private static function mirrored(string $mirror): array
    {
        $names = [];
        foreach (array_diff(@scandir($mirror) ?: [], ['.', '..']) as $id) {
            if (!Ids::isMedia($id) || !is_dir("$mirror/$id")) {
                throw new ContentError("media/$id in the backup is no media file's folder, so nothing was restored.");
            }
            foreach (array_diff(@scandir("$mirror/$id") ?: [], ['.', '..']) as $file) {
                if (preg_match('/\A[0-9A-Za-z][0-9A-Za-z._-]*\z/', $file) !== 1 || $file === 'media.json' || !is_file("$mirror/$id/$file")) {
                    throw new ContentError("media/$id/$file in the backup is no media file's bytes, so nothing was restored.");
                }
                $names[] = "$id/$file";
            }
        }

        return $names;
    }

    private static function folder(string $path): void
    {
        if (!is_dir($path) && !mkdir($path, 0777, true) && !is_dir($path)) {
            throw new \RuntimeException("Could not create $path.");
        }
    }
}
