<?php

declare(strict_types=1);

namespace Leporello\Backup;

use Leporello\Changes\Publish;
use Leporello\ContentError;
use Leporello\Content\Ids;
use Leporello\Content\Pages;
use Leporello\SiteFiles;

/**
 * A zip of a Site's Content, taken under the Site lock so its Pages and its Change log agree: the
 * Pages, the pending Change sets and those set aside, the log, the old URLs of its pruned entries, the content
 * format and the media records, which `check` needs to resolve `md_` references. Entries are named from the Site's root, such as
 * `content/home/page.json` and `media/md_…/media.json`.
 *
 * It never holds `storage/` (accounts, sessions, tokens, submissions), the HTML cache, temp files or
 * media bytes. Bytes are immutable and named by their hash, so a mirror copies only new ones.
 */
final class Snapshot
{
    private const string OTHER_ENTRIES = '~\A(?:content/\.changes/(?:(?:format|pruned-urls)\.json|(?:pending|set-aside)/(?:cs|rv|mg)_' . Ids::ULID . '\.json|log/[0-9]{4}/[0-9]{8}\.json)'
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
     * The entries of a snapshot zip, each one checked against the allowlist, so a zip that names
     * anything else is refused whole.
     *
     * @return array<string, string> the bytes of each entry by name
     * @throws ContentError when the zip is not a snapshot
     */
    public static function entries(string $file): array
    {
        $entries = self::unzip($file);
        foreach (array_keys($entries) as $name) {
            if (!self::isEntry($name)) {
                throw new ContentError(self::quoted($name) . ' is not a snapshot entry, so the snapshot is refused.');
            }
        }
        if (!isset($entries['content/.changes/format.json'])) {
            throw new ContentError('The snapshot has no content format, so it is not a snapshot.');
        }

        return $entries;
    }

    /**
     * What the zip $file holds, under names nobody has checked yet.
     *
     * @return array<string, string> the bytes of each entry by name
     * @throws ContentError when it is no zip that can be read whole
     */
    public static function unzip(string $file): array
    {
        $zip = new \ZipArchive();
        if ($zip->open($file, \ZipArchive::RDONLY) !== true) {
            throw new ContentError('The snapshot is not a zip.');
        }
        try {
            $entries = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if (isset($entries[$name])) {
                    throw new ContentError(self::quoted($name) . ' is in the snapshot twice, so the snapshot is refused.');
                }
                $bytes = $zip->getFromIndex($i);
                $entries[$name] = $bytes === false ? throw new ContentError("The snapshot's $name cannot be read.") : $bytes;
            }
        } finally {
            $zip->close();
        }

        return $entries;
    }

    private static function quoted(string $name): string
    {
        return json_encode($name, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }

    /** The content format of the snapshot zip $file. */
    public static function format(string $file): int
    {
        $format = json_decode(self::entries($file)['content/.changes/format.json'], true);

        return is_array($format) && is_int($format['format'] ?? null) ? $format['format'] : throw new ContentError('The snapshot names no content format.');
    }

    /**
     * The zip's bytes. Publish's hold() first finishes a half-applied head, so the log never runs ahead
     * of the Pages. The files are read under the lock and zipped after it is released.
     */
    public static function take(SiteFiles $site, Publish $publish): string
    {
        return self::zip($site, $publish->hold(static fn (): array => self::read($site)));
    }

    /**
     * A zip of $entries.
     *
     * @param array<string, string> $entries
     */
    public static function zip(SiteFiles $site, array $entries): string
    {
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

            // libzip writes no file for an archive without entries, such as the Content of an empty Site.
            return $entries === [] ? "PK\x05\x06" . str_repeat("\0", 18) : (string) file_get_contents($file);
        } finally {
            @unlink($file);
        }
    }

    /**
     * The files a snapshot holds as the Site has them now. The caller holds the Site lock.
     *
     * @return array<string, string> each entry's bytes by name, sorted by name
     */
    public static function read(SiteFiles $site): array
    {
        $root = dirname($site->content);
        $files = [
            ...Pages::files($site->content),
            "$site->content/.changes/format.json",
            "$site->content/.changes/pruned-urls.json",
            ...glob("$site->content/.changes/pending/*.json") ?: [],
            ...glob("$site->content/.changes/set-aside/*.json") ?: [],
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
