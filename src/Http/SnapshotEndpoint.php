<?php

declare(strict_types=1);

namespace Leporello\Http;

use Leporello\Backup\Snapshot;
use Leporello\Changes\Publish;
use Leporello\SiteFiles;
use Leporello\Users\SnapshotTokens;

/** `POST /_leporello/snapshot` with a snapshot token in the `Authorization` header answers the Site's Snapshot. */
final readonly class SnapshotEndpoint
{
    public const string PATH = '/_leporello/snapshot';

    public function __construct(private SiteFiles $site) {}

    /** @return array{int, string, array<string, string>} status, body and headers */
    public function answer(Request $request): array
    {
        if ($request->method !== 'POST') {
            return [405, '', ['Allow' => 'POST', 'Cache-Control' => 'no-store']];
        }
        if ($request->query !== '') {
            // The URL lands in access logs and proxies, so a token there would leak. The endpoint takes no query at all.
            return self::refused(400, 'Send the snapshot token in the Authorization header, never in the URL.');
        }
        if (SnapshotTokens::of($this->site)->use($request->credential()[1]) === null) {
            return self::refused(401, 'This needs a valid snapshot token in the Authorization header.', ['WWW-Authenticate' => 'Bearer realm="leporello"']);
        }

        return [200, Snapshot::take($this->site, Publish::of($this->site, $this->site->schema())), [
            'Content-Type' => 'application/zip',
            'Content-Disposition' => 'attachment; filename="snapshot.zip"',
            'Cache-Control' => 'no-store',
        ]];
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
