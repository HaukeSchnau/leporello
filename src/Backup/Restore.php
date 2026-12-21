<?php

declare(strict_types=1);

namespace Leporello\Backup;

use Leporello\AtomicFiles;
use Leporello\Changes\Publish;
use Leporello\ContentError;
use Leporello\Content\Ids;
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
 * stay one file. The format goes last, so a restore cut short leaves the Content at the newer format,
 * where the rollback that runs again starts over. Safe to repeat.
 */
final readonly class Restore
{
    /**
     * @param string $snapshot the snapshot zip
     * @param string $replaced where to keep the Content the restore replaces
     * @return array{format: int, pages: int, pending: int, log: int, media: int} what the Content holds now
     */
    public static function snapshot(SiteFiles $site, Publish $publish, string $snapshot, string $replaced): array
    {
        $entries = Snapshot::entries($snapshot);

        return $publish->hold(static function () use ($site, $entries, $replaced): array {
            $root = dirname($site->content);
            $files = new AtomicFiles("$site->content/.changes/tmp");
            $current = Snapshot::read($site);
            if (!is_file($replaced)) {
                (new AtomicFiles($site->storage('tmp')))->replace($replaced, Snapshot::zip($site, $current));
            }
            $format = 'content/.changes/format.json';
            foreach ($entries as $name => $bytes) {
                if ($name !== $format && ($current[$name] ?? null) !== $bytes) {
                    self::folder(dirname("$root/$name"));
                    $files->replace("$root/$name", $bytes);
                }
            }
            foreach (array_keys(array_diff_key($current, $entries)) as $name) {
                if (!unlink("$root/$name")) {
                    throw new \RuntimeException("Could not delete $name.");
                }
                // A Page created or moved since leaves no folder behind, unless other Pages live below it.
                $folder = str_ends_with($name, '/page.json') ? dirname("$root/$name") : $site->content;
                while ($folder !== $site->content && @rmdir($folder)) {
                    $folder = dirname($folder);
                }
            }
            $files->replace("$root/$format", $entries[$format]);
            // The where-used index counts seqs of the log it was built from, which is not this one.
            (new Uses($site->content, $files))->forget();

            $count = static fn (string $pattern): int => count(preg_grep($pattern, array_keys($entries)) ?: []);
            $decoded = json_decode($entries[$format], true);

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
     * Brings one of the Site's restic snapshots back, as `leporello restore` does: the media bytes of
     * its mirror first, which are only ever added, then its Snapshot through snapshot(), which keeps
     * the Content it replaces in `storage/snapshots/restic-<ID>.replaced.zip`. Safe to repeat.
     *
     * @param string $snapshot `latest` or a restic snapshot's ID
     * @param string $scratch an empty private folder, which restic restores into
     * @return array{snapshot: string, time: string, restored: array{format: int, pages: int, pending: int, log: int, media: int}, copied: int, replaced: string}
     */
    public static function fromBackup(SiteFiles $site, Publish $publish, Restic $restic, string $snapshot, string $scratch): array
    {
        $found = $restic->restore($snapshot, $scratch);
        // A broken snapshot stops the restore before it adds a single byte.
        Snapshot::entries("$scratch/snapshot.zip");
        $mirror = self::mirrored("$scratch/media");
        $media = dirname($site->content) . '/media';
        $files = new AtomicFiles($site->storage('tmp'));
        $copied = 0;
        foreach ($mirror as $name) {
            if (!is_file("$media/$name")) {
                self::folder(dirname("$media/$name"));
                $files->create("$media/$name", (string) file_get_contents("$scratch/media/$name"));
                $copied++;
            }
        }
        $replaced = "restic-{$found['id']}.replaced.zip";
        $restored = self::snapshot($site, $publish, "$scratch/snapshot.zip", $site->storage('snapshots') . "/$replaced");

        return ['snapshot' => $found['id'], 'time' => $found['time'], 'restored' => $restored, 'copied' => $copied, 'replaced' => "storage/snapshots/$replaced"];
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
