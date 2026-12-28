<?php

declare(strict_types=1);

namespace Leporello\Http;

use Leporello\AtomicFiles;
use Leporello\Backup\Restore;
use Leporello\Backup\Snapshot;
use Leporello\Backup\Snapshots;
use Leporello\Changes\ChangeSet;
use Leporello\Changes\IrreversibleMigration;
use Leporello\Changes\Migrate;
use Leporello\Changes\Migrations;
use Leporello\Changes\Publish;
use Leporello\Changes\SiteLock;
use Leporello\Deploy\DeployToken;
use Leporello\Deploy\Preflight;
use Leporello\Doctor;
use Leporello\Json;
use Leporello\SiteFiles;

/**
 * What a Deploy asks of the release it deploys, each a POST with the deploy token for that release:
 *
 * - `preflight`, before the switch: the checks and the dry run, 200 when the release can take over, 409 when not.
 * - `snapshot`, before the switch when a format step is pending: the Content as it was, kept in
 *   `storage/snapshots/<release>.zip` for a rollback the migration cannot undo.
 * - `migrate`, after the switch: brings the Content to this release's format, which the first
 *   visitor's request would do too, and says what it did or why it failed. With `{"to": <format>}`,
 *   a rollback has the live release take the Content down to the format of the release before. A
 *   500 says `"irreversible": true` when a step has no way down, and then nothing was written.
 * - `restore`, for a rollback past a step that cannot be reversed: `{"to": <format>}` puts the newest
 *   `storage/snapshots/<release>.zip` back that a release of that format reads, and keeps the
 *   Content it replaces in `storage/snapshots/<this release>.replaced.zip`.
 * - `doctor`, after the first Deploy: the doctor check, which an admin runs in the panel later.
 *
 * Once a rollback has taken the Content below the live release's format, that release no longer
 * migrates it up itself (see Migrate::ROLLBACK_FILE).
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
        if (!in_array($action, ['preflight', 'snapshot', 'migrate', 'restore', 'doctor'], true)) {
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
            'migrate' => $this->migrate($release, $request->body),
            'restore' => $this->restore($release, $request->body),
            'doctor' => $this->doctor($release, $request),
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
        // Without the cache, so a candidate renders nothing the live release serves. Written under the
        // lock too, so a redaction that waits for it deletes this copy with the others.
        $this->withoutCache()->hold(function () use ($release): void {
            (new AtomicFiles($this->site->storage('tmp')))->replace($this->site->storage('snapshots') . "/$release.zip", Snapshot::zip($this->site, Snapshot::read($this->site)));
            (new Snapshots($this->site->content))->supersede($release, ChangeSet::siteFormat("{$this->site->content}/.changes"));
        });

        return "storage/snapshots/$release.zip";
    }

    /** @return array{int, string, array<string, string>} */
    private function migrate(string $release, ?string $body): array
    {
        if (!$this->isLive()) {
            return self::json(409, ['error' => "Release $release is not live, so it does not migrate the Content."]);
        }
        $to = self::field($body, 'to');
        if ($to !== null && !is_int($to)) {
            return self::json(400, ['error' => 'to is the content format to migrate to.']);
        }
        try {
            return self::json(200, $to === null
                ? (new Migrate($this->site->content, Publish::of($this->site, $this->site->schema()), Migrations::shipped()))()
                : (new Migrate($this->site->content, $this->withoutCache(), Migrations::shipped()))->rollBack($this->site, $to));
        } catch (IrreversibleMigration $e) {
            return self::json(500, ['error' => $e->getMessage(), 'irreversible' => true]);
        } catch (\Throwable $e) {
            return self::failed('migrating the Content', $e);
        }
    }

    /** @return array{int, string, array<string, string>} */
    private function restore(string $release, ?string $body): array
    {
        if (!$this->isLive()) {
            return self::json(409, ['error' => "Release $release is not live, so it does not restore the Content."]);
        }
        $to = self::field($body, 'to');
        if (!is_int($to)) {
            return self::json(400, ['error' => 'to is the content format the restored snapshot may have at most.']);
        }
        try {
            $snapshot = (new Snapshots($this->site->content))->newest($release, $to);
            if ($snapshot === null) {
                return self::json(404, ['error' => "No snapshot in storage/snapshots/ is at format $to or older."]);
            }
            $replaced = $this->site->storage('snapshots') . "/$release.replaced.zip";
            Migrate::holdBack($this->site);
            $answer = Restore::snapshot($this->site, $this->withoutCache(), $snapshot, $replaced);
        } catch (\Throwable $e) {
            return self::failed('restoring the snapshot', $e);
        }

        return self::json(200, ['restored' => 'storage/snapshots/' . basename($snapshot), 'replaced' => "storage/snapshots/$release.replaced.zip"] + $answer);
    }

    /** @return array{int, string, array<string, string>} */
    private function doctor(string $release, Request $request): array
    {
        if (!$this->isLive()) {
            return self::json(409, ['error' => "Release $release is not live, so it does not check the host."]);
        }

        return self::json(200, Doctor::run($this->site, $request));
    }

    /**
     * What failed goes to the Deploy, whose token opened this endpoint, and in full to the error log.
     *
     * @return array{int, string, array<string, string>}
     */
    private static function failed(string $what, \Throwable $e): array
    {
        error_log("Leporello: $what for a Deploy failed: $e");

        return self::json(500, ['error' => $e->getMessage()]);
    }

    private function isLive(): bool
    {
        return $this->site->webspace !== null && $this->site->isLive();
    }

    /**
     * A Publish without the cache and the search index, for taking the Content below this release's
     * format: this release cannot render Content at a format it does not read. The release the
     * rollback goes to clears the cache on its first request.
     */
    private function withoutCache(): Publish
    {
        return new Publish($this->site->content, $this->site->schema(), SiteLock::of($this->site));
    }

    /** A field of the request's JSON object, or null when the body has none. */
    private static function field(?string $body, string $name): mixed
    {
        $decoded = $body === null || $body === '' ? null : json_decode($body, true);

        return is_array($decoded) ? $decoded[$name] ?? null : null;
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
