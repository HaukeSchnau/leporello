<?php

declare(strict_types=1);

namespace Leporello\Backup;

use Leporello\AtomicFiles;
use Leporello\ContentError;
use Leporello\Deploy\SiteRequest;
use Leporello\Http\BackupEndpoint;
use Leporello\Media\Upload;
use Leporello\SiteFiles;
use Leporello\TestHooks;

/**
 * Brings a complete copy of the live Site into a folder that stays between the nights, over HTTPS:
 *
 *     snapshot.zip     the Content, as a Snapshot holds it
 *     private.sealed   accounts, submissions and settings, closed for the backup key (see PrivateFiles)
 *     files.json       the SHA-256 of each file of media/, which NightlyBackup writes and a restore checks
 *     media/           every file but the records, with the times they have on the webspace
 *
 * As rsync does, it fetches a file whose size or time differs from the webspace's, so a run that was cut short
 * goes on with what is missing. A file that rotted here since the last night is fetched again too.
 *
 * The Snapshot and the list of files are of one moment. A file that a Deploy, a replacement or a redaction
 * takes away or changes while the job fetches makes it ask for a new list, so what it leaves always fits together.
 *
 * What the Site answers is untrusted, since it may have been broken into: only paths that were asked for are
 * written, and each only as a file of `media/`.
 *
 * @phpstan-type Fetched array{snapshot: array<string, string>, hashes: array<string, string>, suspects: list<string>, fetched: int, bytes: int, accounts: int, submissions: int, unknown: list<string>}
 */
final class Fetch
{
    /** How often the Site may change under the job before it gives up. */
    private const int ROUNDS = 5;

    /** How many requests in a row may break off without a single new piece. */
    private const int TRIES = 4;

    /** The most paths in one request, whose body the Site reads whole. */
    private const int PATHS = 2000;

    private readonly AtomicFiles $files;

    private readonly MediaListing $local;

    private int $fetched = 0;

    private int $bytes = 0;

    private function __construct(private readonly SiteFiles $site, private readonly string $token, private readonly string $folder)
    {
        is_dir("$folder/part") || mkdir("$folder/part", 0700);
        is_dir("$folder/media") || mkdir("$folder/media", 0700);
        $this->files = new AtomicFiles("$folder/part");
        $this->local = new MediaListing($folder);
    }

    /**
     * @param string $folder the folder that stays, which this run alone uses
     * @return Fetched the Snapshot's entries, the SHA-256 of each file of media/ here, the versions whose bytes on the webspace are damaged, how much
     *     travelled, how many accounts and submissions are sealed, and what of `storage/` nobody decided about
     */
    public static function run(SiteFiles $site, string $token, string $folder): array
    {
        return (new self($site, $token, $folder))->fetch();
    }

    /** Tells the Site that the backup is kept. */
    public static function reportStored(SiteFiles $site, string $token): void
    {
        [$status] = SiteRequest::send($site, 'POST', BackupEndpoint::PREFIX . 'stored', ["Authorization: Bearer $token"]);
        if ($status !== 200) {
            throw new ContentError("The backup is stored and complete, but the Site answered $status when told so. Its panel will warn that backups stopped if this goes on.");
        }
    }

    /** @return Fetched */
    private function fetch(): array
    {
        // What a run that died left half-fetched.
        $this->files->deleteOldTemps(-1);
        $hashes = $this->hashes();
        for ($round = 1; $round <= self::ROUNDS; $round++) {
            $parts = $this->start();
            [$media, $private, $unknown] = self::listing($parts['listing.json'] ?? '');
            $this->files->replace("$this->folder/snapshot.zip", $parts['snapshot.zip'] ?? '');
            $this->files->replace("$this->folder/private.sealed", $parts['private.sealed'] ?? '');
            $snapshot = Snapshot::entries("$this->folder/snapshot.zip");
            TestHooks::crashPoint('backup-listed');
            foreach (array_diff_key($this->local->files(), $media) as $path => $_) {
                // Erased on the Site, so it leaves this copy too.
                unlink("$this->folder/$path");
                @rmdir(dirname("$this->folder/$path"));
            }
            $hashes = array_intersect_key($hashes, $media);
            $suspects = $this->mirror($media, $hashes);
            if ($suspects !== null) {
                return ['snapshot' => $snapshot, 'hashes' => $hashes, 'suspects' => $suspects, 'fetched' => $this->fetched, 'bytes' => $this->bytes, ...$private, 'unknown' => $unknown];
            }
        }

        throw new ContentError('The files on the Site changed again and again while they were fetched, so nothing was stored. What arrived is kept for the next run.');
    }

    /**
     * Makes `media/` here the webspace's.
     *
     * @param array<string, array{int, int}> $media
     * @param array<string, string> $hashes the SHA-256 of each file here as the last run left it, and then as this one does
     * @return ?list<string> the versions whose bytes on the webspace are not what their name says, or null when a file changed there meanwhile
     */
    private function mirror(array $media, array &$hashes): ?array
    {
        $here = $this->local->files();
        $missing = [];
        foreach ($media as $path => $stat) {
            $hash = ($here[$path] ?? null) === $stat ? (string) hash_file('sha256', "$this->folder/$path") : null;
            if ($hash === null || $hash !== ($hashes[$path] ?? $hash) || self::isOther($path, $hash)) {
                $missing[] = $path;
            } else {
                $hashes[$path] = $hash;
            }
        }
        $suspects = [];
        $part = "$this->folder/part/file";
        @unlink($part);
        [$from, $failures] = [0, 0];
        while ($missing !== []) {
            $pieces = 0;
            try {
                $asked = array_slice($missing, 0, self::PATHS);
                $done = 0;
                foreach (Pieces::read($this->ask('files', ['files' => array_map(static fn (string $path, int $i): array => [$path, $i === 0 ? $from : 0], $asked, array_keys($asked))])) as $piece) {
                    $path = $asked[$done] ?? null;
                    if ($path === null || $piece === $path) {
                        return null;
                    }
                    if (is_string($piece) || $piece['file'] !== $path || $piece['from'] !== $from) {
                        throw new CutShort('The answer holds another file than the one asked for.');
                    }
                    if ([$piece['size'], $piece['modified']] !== $media[$path] || ($piece['bytes'] === '' && $from < $piece['size'])) {
                        return null;
                    }
                    if (file_put_contents($part, $piece['bytes'], FILE_APPEND) !== strlen($piece['bytes'])) {
                        throw new \RuntimeException("Could not write $part.");
                    }
                    $pieces++;
                    $this->bytes += strlen($piece['bytes']);
                    $from += strlen($piece['bytes']);
                    if ($from < $piece['size']) {
                        continue;
                    }
                    $hash = $this->place($part, $path, $piece['modified']);
                    if ($hash === null) {
                        $suspects[] = $path;
                    } else {
                        $hashes[$path] = $hash;
                    }
                    $this->fetched++;
                    $from = 0;
                    $done++;
                    array_shift($missing);
                }
                if ($pieces === 0) {
                    throw new CutShort('The answer holds no file.');
                }
            } catch (CutShort $e) {
                $failures = $pieces > 0 ? 1 : $failures + 1;
                if ($failures >= self::TRIES) {
                    throw new ContentError("The Site's files did not arrive: {$e->getMessage()} Nothing was stored. Missing: " . count($missing) . '. The next run goes on there.');
                }
                sleep($failures);
            }
        }

        return $suspects;
    }

    /**
     * Gives the finished $part its name here, unless it is a version whose bytes are not what the name says.
     *
     * @return ?string its SHA-256, or null for damaged bytes, which are deleted
     */
    private function place(string $part, string $path, int $modified): ?string
    {
        $hash = (string) hash_file('sha256', $part);
        if (self::isOther($path, $hash)) {
            unlink($part);

            return null;
        }
        touch($part, $modified);
        is_dir(dirname("$this->folder/$path")) || mkdir(dirname("$this->folder/$path"), 0700);
        // Without fsync: the next run hashes each file, so one that a crash left empty is fetched again.
        if (!rename($part, "$this->folder/$path")) {
            throw new \RuntimeException("Could not write $this->folder/$path.");
        }

        return $hash;
    }

    /** Whether $path is a version and $hash not its bytes'. */
    private static function isOther(string $path, string $hash): bool
    {
        return preg_match(Upload::STORED_NAME, basename($path)) === 1 && !Upload::names(basename($path), $hash);
    }

    /** @return array<string, string> what `start` answers, by name */
    private function start(): array
    {
        for ($failures = 1; ; $failures++) {
            try {
                $parts = [];
                foreach (Pieces::read($this->ask('start')) as $piece) {
                    if (is_string($piece) || $piece['from'] !== strlen($parts[$piece['file']] ?? '')) {
                        throw new CutShort('The answer is not made of pieces of files.');
                    }
                    $parts[$piece['file']] = ($parts[$piece['file']] ?? '') . $piece['bytes'];
                }

                return $parts;
            } catch (CutShort $e) {
                if ($failures >= self::TRIES) {
                    throw new ContentError("The Site's Content did not arrive: {$e->getMessage()} Nothing was stored.");
                }
                sleep($failures);
            }
        }
    }

    /**
     * @param array<string, mixed> $body
     * @return resource
     * @throws CutShort when the Site can't be reached, or can't answer now
     * @throws ContentError when it refuses
     */
    private function ask(string $step, array $body = [])
    {
        [$status, , $stream] = SiteRequest::open($this->site, 'POST', BackupEndpoint::PREFIX . $step, ["Authorization: Bearer $this->token", 'Content-Type: application/json'], json_encode((object) $body, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), 120);
        if ($stream === null) {
            throw new CutShort('The Site could not be reached.');
        }
        if ($status === 200) {
            return $stream;
        }
        $reason = trim((string) stream_get_contents($stream, 500));
        if ($status >= 500 && $status !== 501) {
            throw new CutShort("The Site answered $status.");
        }

        throw new ContentError(match ($status) {
            401 => 'The Site answered 401 to the backup: the backup token is unknown or revoked.',
            404 => 'The Site answered 404 to the backup: its release does not know a backup over HTTPS yet. Deploy a newer one first.',
            default => "The Site answered $status to the backup: $reason",
        });
    }

    /**
     * @return array{array<string, array{int, int}>, array{accounts: int, submissions: int}, list<string>}
     */
    private static function listing(string $json): array
    {
        $listing = json_decode($json, true);
        $listing = is_array($listing) ? $listing : [];
        [$media, $private] = [$listing['media'] ?? null, $listing['private'] ?? null];
        if (!is_array($media) || !is_array($private) || !is_int($private['accounts'] ?? null) || !is_int($private['submissions'] ?? null)) {
            throw new ContentError('The Site\'s list of files cannot be read, so nothing was stored.');
        }
        $files = [];
        foreach ($media as $path => $stat) {
            if (!MediaListing::isPath((string) $path) || !is_array($stat) || !is_int($stat[0] ?? null) || !is_int($stat[1] ?? null)) {
                throw new ContentError(json_encode((string) $path, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . ' in the Site\'s list is no file of media/, so nothing was stored.');
            }
            $files[(string) $path] = [$stat[0], $stat[1]];
        }

        return [$files, ['accounts' => $private['accounts'], 'submissions' => $private['submissions']], array_values(array_filter(is_array($listing['unknown'] ?? null) ? $listing['unknown'] : [], is_string(...)))];
    }

    /** @return array<string, string> */
    private function hashes(): array
    {
        $hashes = json_decode((string) @file_get_contents("$this->folder/files.json"), true);

        return array_filter(is_array($hashes) ? $hashes : [], static fn (mixed $hash, mixed $path): bool => is_string($hash) && is_string($path), ARRAY_FILTER_USE_BOTH);
    }
}
