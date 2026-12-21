<?php

declare(strict_types=1);

namespace Leporello\Backup;

use Leporello\Changes\Publish;
use Leporello\Content\Ids;
use Leporello\Content\Pages;
use Leporello\SiteFiles;

/**
 * A zip of a Site's Content, taken under the Site lock so its Pages and its Change log agree: the
 * Pages, the pending Change sets, the log, the content format and the media records, which `check`
 * needs to resolve `md_` references. Entries are named from the Site's root, such as
 * `content/home/page.json` and `media/md_…/media.json`.
 *
 * It never holds `storage/` (accounts, sessions, tokens, submissions), the HTML cache, temp files or
 * media bytes. Bytes are immutable and named by their hash, so a mirror copies only new ones.
 */
final class Snapshot
{
    private const string OTHER_ENTRIES = '~\A(?:content/\.changes/(?:format\.json|pending/(?:cs|rv|mg)_' . Ids::ULID . '\.json|log/[0-9]{4}/[0-9]{8}\.json)'
        . '|media/md_' . Ids::ULID . '/media\.json)\z~';

    /** Whether $name may be an entry. The endpoint writes by this rule, and `pull` refuses a zip that breaks it. */
    public static function isEntry(string $name): bool
    {
        if (preg_match('~\Acontent/(.+)/page\.json\z~', $name, $match) === 1) {
            return Pages::isPath($match[1]);
        }

        return preg_match(self::OTHER_ENTRIES, $name) === 1;
    }

    /**
     * The zip's bytes. Publish's hold() first finishes a half-applied head, so the log never runs ahead
     * of the Pages. The files are read under the lock and zipped after it is released.
     */
    public static function take(SiteFiles $site, Publish $publish): string
    {
        $entries = $publish->hold(static fn (): array => self::read($site));
        $file = $site->storage('tmp') . '/snapshot-' . bin2hex(random_bytes(8)) . '.zip';
        try {
            $zip = new \ZipArchive();
            if ($zip->open($file, \ZipArchive::CREATE | \ZipArchive::EXCL) !== true) {
                throw new \RuntimeException('Could not create the snapshot zip.');
            }
            foreach ($entries as $name => $bytes) {
                $zip->addFromString($name, $bytes);
            }
            if (!$zip->close()) {
                throw new \RuntimeException('Could not write the snapshot zip.');
            }

            return (string) file_get_contents($file);
        } finally {
            @unlink($file);
        }
    }

    /** @return array<string, string> each entry's bytes by name, sorted by name */
    private static function read(SiteFiles $site): array
    {
        $root = dirname($site->content);
        $files = [
            ...Pages::files($site->content),
            "$site->content/.changes/format.json",
            ...glob("$site->content/.changes/pending/*.json") ?: [],
            ...glob("$site->content/.changes/log/*/*.json") ?: [],
            ...glob("$root/media/md_*/media.json") ?: [],
        ];
        $entries = [];
        foreach ($files as $file) {
            $name = substr($file, strlen($root) + 1);
            // A fresh pending file needs no lock, so one may come or go while we read.
            $bytes = self::isEntry($name) ? @file_get_contents($file) : false;
            if ($bytes !== false) {
                $entries[$name] = $bytes;
            }
        }
        ksort($entries, SORT_STRING);

        return $entries;
    }
}
