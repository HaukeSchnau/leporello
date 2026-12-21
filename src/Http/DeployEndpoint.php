<?php

declare(strict_types=1);

namespace Leporello\Http;

use Leporello\AtomicFiles;
use Leporello\Backup\Snapshot;
use Leporello\Changes\Migrate;
use Leporello\Changes\Migrations;
use Leporello\Changes\Publish;
use Leporello\Changes\SiteLock;
use Leporello\ContentError;
use Leporello\Deploy\DeployToken;
use Leporello\Deploy\Preflight;
use Leporello\Json;
use Leporello\SiteFiles;

/**
 * What a Deploy asks of the release it deploys, each a POST with the deploy token for that release:
 *
 * - `preflight`, before the switch: the checks and the dry run, 200 when the release can take over, 409 when not.
 * - `snapshot`, before the switch when a format step is pending: the Content as it was, kept in
 *   `storage/snapshots/<release>.zip` for a rollback the migration cannot undo.
 * - `migrate`, after the switch: brings the Content to this release's format, which the first
 *   visitor's request would do too, and says what it did or why it failed.
 *
 * The webspace's index.php hands these paths to the release named in `candidates/` while a Deploy
 * checks it, so the release answers them before it is live. They answer before anything renders,
 * refreshes the cache or migrates, since a candidate must change nothing the live release serves.
 */
final readonly class DeployEndpoint
{
    public const string PREFIX = '/_leporello/deploy/';

    public function __construct(private SiteFiles $site) {}

    /** @return array{int, string, array<string, string>} status, body and headers */
    public function answer(Request $request): array
    {
        $action = substr($request->path, strlen(self::PREFIX));
        if (!in_array($action, ['preflight', 'snapshot', 'migrate'], true)) {
            return self::json(404, ['error' => 'No such deploy step.']);
        }
        if ($request->method !== 'POST') {
            return [405, '', ['Allow' => 'POST', 'Cache-Control' => 'no-store']];
        }
        $release = basename($this->site->code);
        if (!DeployToken::opens($this->site, $release, $request->header(DeployToken::HEADER), time())) {
            return self::json(401, ['error' => "This needs a deploy token for release $release in " . DeployToken::HEADER . ', made within the last minutes.']);
        }

        return match ($action) {
            'preflight' => self::preflight(Preflight::run($this->site)),
            'snapshot' => self::json(200, ['snapshot' => $this->snapshot($release)]),
            'migrate' => $this->migrate($release),
        };
    }

    /**
     * @param array{ok: bool} $report
     * @return array{int, string, array<string, string>}
     */
    private static function preflight(array $report): array
    {
        return self::json($report['ok'] ? 200 : 409, $report);
    }

    /** @return string where the snapshot is, from the docroot */
    private function snapshot(string $release): string
    {
        // A Publish without the cache, so a candidate renders nothing the live release serves.
        $zip = Snapshot::take($this->site, new Publish($this->site->content, $this->site->schema(), SiteLock::of($this->site)));
        $path = "snapshots/$release.zip";
        (new AtomicFiles($this->site->storage('tmp')))->replace($this->site->storage('snapshots') . "/$release.zip", $zip);

        return "storage/$path";
    }

    /** @return array{int, string, array<string, string>} */
    private function migrate(string $release): array
    {
        $webspace = $this->site->webspace;
        if ($webspace === null || SiteFiles::at($webspace)->code !== $this->site->code) {
            return self::json(409, ['error' => "Release $release is not live, so it does not migrate the Content."]);
        }
        try {
            return self::json(200, (new Migrate($this->site->content, Publish::of($this->site, $this->site->schema()), Migrations::shipped()))());
        } catch (ContentError $e) {
            return self::json(500, ['error' => $e->getMessage()]);
        }
    }

    /**
     * @param array<string, mixed> $body
     * @return array{int, string, array<string, string>}
     */
    private static function json(int $status, array $body): array
    {
        return [$status, Json::encode($body), ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store']];
    }
}
