<?php

declare(strict_types=1);

namespace Leporello\Http;

use Leporello\Backup\BackupKey;
use Leporello\Backup\LastBackup;
use Leporello\Backup\MediaListing;
use Leporello\Backup\Pieces;
use Leporello\Backup\PrivateFiles;
use Leporello\Backup\Snapshot;
use Leporello\Changes\Publish;
use Leporello\ContentError;
use Leporello\Json;
use Leporello\SiteFiles;
use Leporello\TestHooks;
use Leporello\Users\SnapshotToken;
use Leporello\Users\SnapshotTokens;

/**
 * What the nightly job asks a Site for a complete backup over HTTPS, each a POST with a backup token:
 *
 * - `start` answers three files in Pieces: `snapshot.zip`, `private.sealed`, which only the backup key
 *   opens (see PrivateFiles), and `listing.json`, which names every file of `media/` with its size and time.
 *   The Snapshot and the listing are of one moment under the Site lock.
 * - `files` with `{"files": [[<path>, <from>], …]}` answers those files of `media/`, each from that byte on,
 *   and stops after SECONDS. The job asks again for the rest, so no request runs into a host's limit.
 * - `stored` says that the backup is kept, for the panel (see LastBackup).
 *
 * Whoever has the token reads every draft, the whole history and every file, old versions too, so it is refused
 * without TLS and on every host but the canonical one, where a wrong setting could bare it. It can't change
 * the Site. Wrong tokens aren't counted: nobody guesses 256 bits, and a counter that locks would let a stranger
 * stop the backups.
 */
final readonly class BackupEndpoint
{
    public const string PREFIX = '/_leporello/backup/';

    /** How long one answer sends files, well within the 30 s that hosts commonly give a request. */
    private const int SECONDS = 15;

    public function __construct(private SiteFiles $site) {}

    /** @return array{int, string|\Closure(): void, array<string, string>} status, body or what prints it, and headers */
    public function answer(Request $request): array
    {
        $action = substr($request->path, strlen(self::PREFIX));
        if (!in_array($action, ['start', 'files', 'stored'], true)) {
            return self::refused(404, 'No such step of a backup.');
        }
        if ($request->method !== 'POST') {
            return [405, '', ['Allow' => 'POST', 'Cache-Control' => 'no-store']];
        }
        if (!$request->https) {
            return self::refused(403, 'A backup needs HTTPS. If a proxy ends TLS in front of the Site, name it in trustedProxies. A token that was sent without TLS may have been read: revoke it.');
        }
        $canonical = $this->site->config()->hosts[0];
        if ((string) preg_replace('/:\d+\z/', '', strtolower($request->header('Host'))) !== $canonical) {
            return self::refused(421, "A backup is fetched from $canonical alone.");
        }
        if ($request->query !== '') {
            return self::refused(400, 'Send the backup token in the Authorization header, never in the URL.');
        }
        $token = SnapshotTokens::forBackups($this->site)->use($request->credential()[1]);
        if ($token === null) {
            return self::refused(401, 'This needs a valid backup token in the Authorization header.', ['WWW-Authenticate' => 'Bearer realm="leporello"']);
        }

        return match ($action) {
            'start' => $this->start($token),
            'files' => $this->files($request->body),
            'stored' => $this->stored(),
        };
    }

    /** @return array{int, string|\Closure(): void, array<string, string>} */
    private function start(SnapshotToken $token): array
    {
        [$content, $media] = Publish::of($this->site, $this->site->schema())->hold(fn (): array => [Snapshot::read($this->site), MediaListing::of($this->site)->files()]);
        [$private, $unknown] = PrivateFiles::read($this->site);
        try {
            $sealed = BackupKey::seal(Snapshot::zip($this->site, $private), (string) $token->publicKey);
        } catch (ContentError $e) {
            return self::refused(501, $e->getMessage());
        }
        $files = [
            'snapshot.zip' => Snapshot::zip($this->site, $content),
            'private.sealed' => $sealed,
            'listing.json' => json_encode(['media' => (object) $media, 'private' => PrivateFiles::count($private), 'unknown' => $unknown], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
        ];

        return self::pieces(static function () use ($files): void {
            foreach ($files as $name => $bytes) {
                Pieces::sendWhole($name, $bytes);
            }
        });
    }

    /** @return array{int, string|\Closure(): void, array<string, string>} */
    private function files(?string $body): array
    {
        $asked = json_decode((string) $body, true);
        $asked = is_array($asked) ? $asked['files'] ?? null : null;
        $files = [];
        foreach (is_array($asked) ? $asked : [null] as $file) {
            if (!is_array($file) || !is_string($file[0] ?? null) || !is_int($file[1] ?? null) || $file[1] < 0) {
                return self::refused(400, 'files is a list of [path, from].');
            }
            $files[] = [$file[0], $file[1]];
        }
        $listing = MediaListing::of($this->site);

        return self::pieces(static function () use ($files, $listing): void {
            $until = hrtime(true) + self::SECONDS * 1_000_000_000;
            foreach ($files as [$file, $from]) {
                $handle = $listing->open($file);
                if ($handle === null) {
                    Pieces::sendGone($file);
                    continue;
                }
                // Of the file that is open, since another may take its name meanwhile.
                ['size' => $size, 'mtime' => $modified] = (array) fstat($handle) + ['size' => 0, 'mtime' => 0];
                fseek($handle, $from);
                do {
                    $bytes = (string) stream_get_contents($handle, Pieces::SIZE);
                    Pieces::send($file, $size, $modified, $from, $bytes);
                    TestHooks::crashPoint('piece-sent');
                    $from += strlen($bytes);
                    if (hrtime(true) > $until) {
                        return;
                    }
                } while ($from < $size && $bytes !== '');
                fclose($handle);
            }
        });
    }

    /** @return array{int, string, array<string, string>} */
    private function stored(): array
    {
        LastBackup::of($this->site)->record();

        return [200, Json::encode(['stored' => true]), ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store']];
    }

    /**
     * @param \Closure(): void $send
     * @return array{int, \Closure(): void, array<string, string>}
     */
    private static function pieces(\Closure $send): array
    {
        return [200, static function () use ($send): void {
            Pieces::begin();
            $send();
            Pieces::end();
        }, ['Content-Type' => 'application/octet-stream', 'Cache-Control' => 'no-store', 'X-Content-Type-Options' => 'nosniff']];
    }

    /**
     * @param array<string, string> $headers
     * @return array{int, string, array<string, string>}
     */
    private static function refused(int $status, string $reason, array $headers = []): array
    {
        return [$status, "$reason\n", ['Content-Type' => 'text/plain; charset=utf-8', 'Cache-Control' => 'no-store', ...$headers]];
    }
}
