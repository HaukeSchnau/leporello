<?php

declare(strict_types=1);

namespace Leporello\Backup;

use Leporello\AtomicFiles;
use Leporello\Changes\ChangeSet;
use Leporello\ContentError;
use Leporello\Http\SnapshotEndpoint;
use Leporello\Media\ImagePipeline;
use Leporello\Media\Library;
use Leporello\Media\MediaFile;
use Leporello\Media\Upload;
use Leporello\Media\Uses;
use Leporello\SiteFiles;

/**
 * `leporello pull <url>`: makes a Site's repository hold the live Site's Content, for development.
 * It fetches the Snapshot, mirrors the media bytes from the Site's public media URLs, and then
 * replaces the Pages, pending Change sets, log, format and media records with the Site's.
 *
 * Every name in the zip and in each media record is untrusted. The whole Snapshot is checked, and
 * every byte fetched, before the Content changes, so a refused pull leaves the Content as it was.
 * Media bytes are only ever added, as in the library itself, except that a version whose bytes at home
 * do not hash to its name is damaged and is fetched again.
 *
 * Only each file's current version comes home, with its widths: `check` and rendering need nothing
 * else, and the backup's media mirror keeps every older version. Reverting a replaced file locally
 * would need the old bytes, which a developer copies from the backup when it comes up.
 */
final readonly class Pull
{
    private string $media;

    private AtomicFiles $files;

    private function __construct(private SiteFiles $site, private string $url, private string $token)
    {
        $this->media = dirname($site->content) . '/media';
        $this->files = new AtomicFiles($site->storage('tmp'));
    }

    /** @param string $url the Site's address, such as `https://backstube-moewe.de` */
    public static function of(SiteFiles $site, string $url, string $token): self
    {
        if ($site->webspace !== null) {
            throw new ContentError('pull writes into a Site\'s repository, not into a webspace.');
        }
        if ($token === '') {
            throw new ContentError('Set LEPORELLO_SNAPSHOT_TOKEN to a snapshot token of the Site. leporello snapshot-token:create mints one there.');
        }
        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new ContentError("$url is not a Site's address, such as https://example.de.");
        }
        $loopback = in_array(strtolower($parts['host']), ['localhost', '127.0.0.1', '[::1]'], true);
        if (strtolower($parts['scheme']) !== 'https' && !($loopback && strtolower($parts['scheme']) === 'http')) {
            throw new ContentError('pull needs https, so the snapshot token never travels in the clear. Plain http works only for localhost.');
        }

        return new self($site, rtrim($url, '/'), $token);
    }

    /** @return array{pages: int, pending: int, log: int, media: int, fetched: int} how many of each came home, and how many media files were fetched */
    public function __invoke(): array
    {
        $entries = array_filter($this->entries(), self::isForHome(...), ARRAY_FILTER_USE_BOTH);
        $records = [];
        foreach ($entries as $name => $bytes) {
            if (str_starts_with($name, 'media/')) {
                $records[basename(dirname($name))] = MediaFile::fromJson($bytes, $name)->file();
            }
        }
        $fetched = 0;
        foreach ($records as $id => $version) {
            $fetched += $this->mirror($id, $version);
        }
        $this->replaceContent($entries);
        $this->replaceRecords(array_keys($records), $entries);
        // The where-used index counts seqs of the log it was built from, which is not the pulled one.
        (new Uses($this->site->content, $this->files))->forget();
        Library::of($this->site)->settleAll();

        $count = static fn (string $pattern): int => count(preg_grep($pattern, array_keys($entries)) ?: []);

        return [
            'pages' => $count('~/page\.json\z~'),
            'pending' => $count('~\Acontent/\.changes/pending/~'),
            'log' => $count('~\Acontent/\.changes/log/~'),
            'media' => count($records),
            'fetched' => $fetched,
        ];
    }

    /**
     * Whether an entry is of use in a repository. The files of an upload that waits for the rest are not: they
     * have no record yet, so their bytes don't come along, and only the person who sent them can put them online.
     */
    private static function isForHome(string $bytes, string $name): bool
    {
        if (!str_starts_with($name, 'content/.changes/pending/cs_')) {
            return true;
        }
        try {
            $set = ChangeSet::fromJson($bytes, $name, '');
        } catch (ContentError) {
            return true;
        }

        return $set->status !== 'editing' || !$set->addsFiles();
    }

    /** @return array<string, string> the Snapshot's entries by name, each one checked against the allowlist */
    private function entries(): array
    {
        [$status, $stream] = self::request('POST', $this->url . SnapshotEndpoint::PATH, ["Authorization: Bearer $this->token"]);
        if ($status !== 200) {
            throw new ContentError("The Site answered $status to the snapshot request" . ($status === 401 ? ': the snapshot token is unknown or revoked.' : '.'));
        }
        $file = $this->site->storage('tmp') . '/pull-' . bin2hex(random_bytes(8)) . '.zip';
        file_put_contents($file, $stream);
        try {
            return Snapshot::entries($file);
        } finally {
            unlink($file);
        }
    }

    /**
     * Fetches the bytes of the version and its widths that are not at home yet, and the version again
     * when its bytes at home are damaged. The version's bytes must hash to its name. A width the Site never wrote is skipped, as a page skips it.
     *
     * @param array{name: string, type: string, size: int, width?: int, height?: int} $version its name checked by MediaFile
     * @return int how many files were fetched
     */
    private function mirror(string $id, array $version): int
    {
        $fetched = $this->fetch($id, [$version['name']], true);
        if (isset($version['width']) && $version['type'] !== 'image/gif') {
            $fetched += $this->fetch($id, ImagePipeline::names($version, webp: true), false);
            if (glob("$this->media/$id/" . pathinfo($version['name'], PATHINFO_FILENAME) . '-*.webp') === []) {
                // The webspace's PHP can't write WebP, so it has every width as JPEG or PNG.
                $fetched += $this->fetch($id, ImagePipeline::names($version, webp: false), false);
            }
        }

        return $fetched;
    }

    /**
     * @param list<string> $names files in the media file's folder
     * @param bool $isVersion whether they are versions, and no widths
     * @return int how many were fetched
     */
    private function fetch(string $id, array $names, bool $isVersion): int
    {
        $fetched = 0;
        foreach ($names as $name) {
            $path = "$this->media/$id/$name";
            if (is_file($path) && (!$isVersion || !Upload::isDamaged($path))) {
                continue;
            }
            [$status, $stream] = self::request('GET', $this->url . "/media/$id/$name", []);
            if ($status === 404 && !$isVersion) {
                continue;
            }
            if ($status !== 200) {
                throw new ContentError("The Site answered $status for media/$id/$name.");
            }
            $temp = (string) $this->files->receive($stream);
            if ($isVersion && !Upload::names($name, (string) hash_file('sha256', $temp))) {
                unlink($temp);
                throw new ContentError("The bytes the Site sent for media/$id/$name are not the version that name stands for.");
            }
            self::folder("$this->media/$id");
            $this->files->move($temp, $path);
            $fetched++;
        }

        return $fetched;
    }

    /**
     * Writes the Snapshot's Content beside `content/`, then swaps it in by two renames.
     *
     * @param array<string, string> $entries
     */
    private function replaceContent(array $entries): void
    {
        $stage = $this->site->storage('tmp') . '/pull-' . bin2hex(random_bytes(8));
        foreach ($entries as $name => $bytes) {
            if (str_starts_with($name, 'content/')) {
                self::folder(dirname("$stage/$name"));
                file_put_contents("$stage/$name", $bytes);
            }
        }
        touch("$stage/content/.changes/lock");
        if (is_dir($this->site->content) && !rename($this->site->content, "$stage/old")) {
            throw new \RuntimeException('Could not move the old content/ aside.');
        }
        if (!rename("$stage/content", $this->site->content)) {
            throw new \RuntimeException('Could not move the pulled content/ into place.');
        }
        self::removeTree($stage);
    }

    /**
     * Makes the library's records the Snapshot's: a file the Site no longer has leaves the library, and
     * its bytes stay.
     *
     * @param list<string> $ids
     * @param array<string, string> $entries
     */
    private function replaceRecords(array $ids, array $entries): void
    {
        foreach (glob("$this->media/md_*/media.json") ?: [] as $record) {
            if (!in_array(basename(dirname($record)), $ids, true)) {
                unlink($record);
            }
        }
        foreach ($ids as $id) {
            self::folder("$this->media/$id");
            $this->files->replace("$this->media/$id/media.json", $entries["media/$id/media.json"]);
        }
    }

    /**
     * One request that follows no redirect, so the token goes nowhere but the Site's address.
     *
     * @param list<string> $headers
     * @return array{int, resource} the status and the body, which may be a film
     */
    private static function request(string $method, string $url, array $headers): array
    {
        $context = stream_context_create(['http' => [
            'method' => $method,
            'header' => $headers,
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => 60,
        ]]);
        $stream = @fopen($url, 'r', false, $context);
        if ($stream === false) {
            throw new ContentError("Could not reach $url.");
        }
        $head = stream_get_meta_data($stream)['wrapper_data'] ?? [];
        $status = is_array($head) && is_string($head[0] ?? null) && preg_match('~\AHTTP/\S+ (\d{3})~', $head[0], $match) === 1 ? (int) $match[1] : 0;

        return [$status, $stream];
    }

    private static function folder(string $path): void
    {
        if (!is_dir($path) && !mkdir($path, 0777, true) && !is_dir($path)) {
            throw new \RuntimeException("Could not create $path.");
        }
    }

    private static function removeTree(string $path): void
    {
        if (is_link($path) || !is_dir($path)) {
            unlink($path);

            return;
        }
        foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $entry) {
            self::removeTree("$path/$entry");
        }
        rmdir($path);
    }
}
