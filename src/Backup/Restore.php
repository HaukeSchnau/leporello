<?php

declare(strict_types=1);

namespace Leporello\Backup;

use Leporello\AtomicFiles;
use Leporello\Changes\Publish;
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

    private static function folder(string $path): void
    {
        if (!is_dir($path) && !mkdir($path, 0777, true) && !is_dir($path)) {
            throw new \RuntimeException("Could not create $path.");
        }
    }
}
