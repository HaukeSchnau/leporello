<?php

declare(strict_types=1);

namespace Leporello\Deploy;

use Leporello\Changes\Migrate;
use Leporello\Http\DeployEndpoint;
use Leporello\Mail\Mailer;
use Leporello\SiteFiles;
use Leporello\Users\Accounts;

/**
 * Brings a client Site's repository, built in CI, onto its webspace over SFTP, or finishes on the server what
 * the command of an Archive unpacked there, from step 2 on:
 *
 * 1. Upload the release to `releases/<id>.part`, then rename it to `releases/<id>`, so no release
 *    is ever visible half uploaded. The release is `site/`, `build/`, `assets/`, `vendor/` and the
 *    package's `bootstrap.php`, plus `.files`, the list of what it holds, which prune reads to
 *    delete it: SFTP has no recursive delete.
 * 2. Preflight: name the release in `candidates/`, so the webspace's index.php hands it the
 *    requests under `/_leporello/deploy/`, and ask it over HTTPS whether it can take over, with a
 *    token keyed by the deploy secret, which every Deploy uploads to `storage/deploy.json`. When it
 *    cannot, the Deploy stops here and the live release keeps serving. A release with a content
 *    format step first keeps a snapshot of the Content in `storage/snapshots/<id>.zip`. The first
 *    Deploy has no release to keep serving and no `.htaccess` that routes the request, so it skips this.
 * 3. Switch by creating a pointer file one higher than the highest, then remove the older ones. The
 *    shim reads the highest on every request, and each release has its own paths, so no request
 *    mixes two releases, whatever OPcache keeps. Then the release migrates the Content through the
 *    same endpoint, if the preflight found a step.
 * 4. Health check: a request with a query string, so it reaches PHP past the HTML cache, must come
 *    from the new release by its `X-Leporello-Release`. It is the release's first PHP request,
 *    which clears the cache the release before rendered. Then `/` must answer without one, too. When
 *    either fails, or the migration did, the
 *    Deploy rolls back. When both pass, the release gets the empty file `.healthy`, the record that
 *    it was live and worked. A live release without one, from before Deploys kept this record, gets
 *    it before the switch if it passes the same check.
 * 5. Keep 3 releases and the snapshots of those: the healthy ones first, then the newest.
 *
 * A rollback, by `leporello rollback` or by a Deploy that failed after its switch, goes back to the
 * newest healthy release older than the live one. It asks that release's preflight first, whose
 * format check names the format it reads. When the Content is newer, the live release migrates it down
 * while it is still live, since only the newer code knows every step, even of a migration cut short.
 * Only when a step cannot be reversed does the live release restore the newest snapshot of that format
 * instead, which drops the edits since. Any other failure stops the rollback, and the live release
 * stays. Then the release before passes its preflight again, and a higher pointer names it. The
 * release the rollback left is healthy no more, but it and its snapshot stay where they are.
 *
 * A Deploy never writes `content/`, `media/`, `storage/` or `cache/`, with one exception: the first
 * Deploy to an empty docroot installs the Site. It uploads the shim, the repository's Content and
 * media, and the first admin's account, made here with a one-time setup secret that never leaves
 * this process. Its health check writes `.htaccess`, and it then has the release run the doctor check.
 * Any Deploy also brings the first admin when the webspace has no account, and the SMTP password
 * when the config names a mailbox and the webspace stores no password for it. Every Deploy brings
 * the deploy secret to `storage/deploy.json`, and the release it deploys writes its snapshot and
 * migrates the Content, both through the deploy endpoints.
 *
 * @phpstan-type Deployed array{release: string, pointer: string, installed: bool, firstAdmin: ?string, firstAdminLink: ?array{url: string, expiresAt: string}, smtpPassword: ?string, preflight: ?array<mixed>, snapshot: ?string, migration: ?array<mixed>, health: array{status: int}, doctor: ?array{lock: string, notOk: list<string>}, kept: list<string>, pruned: list<string>}
 * @phpstan-type Rollback array{release: string, from: string, pointer: string, preflight: array<mixed>, migration: mixed, restored: ?string, replaced: ?string, health: array{status: int}}
 */
final readonly class Deploy
{
    /** The releases kept on the webspace, the live one among them. */
    private const int KEEP = 3;

    /** In a release's folder: it was live and passed its health check, and no rollback has left it since. */
    private const string HEALTHY = '.healthy';

    private const int HEALTH_TRIES = 10;

    /** Whether this runs on the server, in the release an archive brought. */
    private bool $onServer;

    /**
     * @param string $package the folder of the leporello package that runs, which holds `webspace/`
     * @param string $scratch a private folder for the duration of the Deploy
     */
    public function __construct(
        private SiteFiles $site,
        private Docroot $docroot,
        private string $package,
        private string $scratch,
    ) {
        $this->onServer = $docroot instanceof LocalDocroot;
    }

    /**
     * @return Deployed
     * @throws DeployError when the Deploy stops, with the rollback in its details when it rolled back
     */
    public function __invoke(string $id): array
    {
        try {
            return $this->deploy($id);
        } finally {
            $this->dropSecret();
        }
    }

    /** @return Deployed */
    private function deploy(string $id): array
    {
        $secret = $this->deploySecret();
        $remote = $this->docroot->list(['.', 'pointers', 'releases', 'storage', 'storage/accounts', 'storage/doctor']);
        $root = $remote['.'] ?? throw new DeployError('The docroot does not exist on the SFTP server.');
        $installs = !in_array('index.php', $root, true);
        $admin = preg_grep('/\Aus_\w+\.json\z/', $remote['storage/accounts'] ?? []) === [] ? $this->firstAdmin() : null;
        $smtp = $this->site->config()->smtp !== null && !in_array('smtp.json', $remote['storage'] ?? [], true) ? $this->smtpPassword() : null;
        $pointers = self::pointers($remote['pointers'] ?? []);
        $live = $pointers === [] ? null : substr(end($pointers), 9);
        // The command of an archive can run again: after it was cut short behind the switch, or by mistake.
        $again = $live === $id;
        if ($this->onServer && $live !== null && strcmp($id, $live) < 0) {
            throw new DeployError("Release $live is live and newer than $id, so nothing changed. To go back to an older release, run rollback.");
        }

        if (!$this->onServer) {
            $this->upload($id);
        }
        $smtpPassword = $installs || $admin !== null || $smtp !== null ? $this->install($root, $installs, $admin, $smtp) : null;
        if ($this->docroot instanceof LocalDocroot) {
            // An archive written for a first Deploy, on a webspace that has Content of its own.
            $this->docroot->delete("releases/$id/content");
            $this->docroot->delete("releases/$id/media");
        }
        $this->sendSecret($secret);
        [$preflight, $migrates] = match (true) {
            $live === null => [null, false],
            // Without `.htaccess` no request has reached the release yet, and its first one migrates.
            $again => [null, in_array('.htaccess', $root, true)],
            default => $this->preflight($id, $live, $secret),
        };
        $snapshot = $migrates && $live !== null && !$again ? $this->snapshot($id, $live, $secret) : null;
        $healthy = $this->healthy($remote['releases'] ?? []);
        $stays = $again && in_array($id, $healthy, true);
        if ($live !== null && !$again && !in_array($live, $healthy, true) && $this->healthCheck($live, 1) === 200) {
            $this->markHealthy($live);
            $healthy[] = $live;
        }
        $pointer = $again ? end($pointers) : sprintf('%08d', ($pointers === [] ? 0 : (int) substr(end($pointers), 0, 8)) + 1) . "-$id";
        $this->switch((string) $pointer, $again ? [] : $pointers, $installs, $live === null ? null : $id);
        [$migrated, $migration] = $migrates ? $this->deployStep($id, 'migrate', $secret) : [200, null];
        $status = $migrated === 200 ? $this->healthCheck($id) : 0;
        if ($migrated !== 200 || $status !== 200) {
            $error = is_array($migration) && is_string($migration['error'] ?? null) ? $migration['error'] : "it answered $migrated";
            $failure = $migrated !== 200 ? "Release $id went live, but migrating the Content failed: $error." : "The health check got $status instead of a page from release $id." . $this->rulesHint($id);
            if ($stays) {
                throw new DeployError("$failure It was live and healthy before this command ran again, so it stays live. To go back to the release before, run rollback.");
            }
            // Without a healthy one, the release that was live is the best known.
            $target = self::lastBefore($id, $healthy) ?? ($again ? null : $live);
            if ($target === null) {
                throw new DeployError("$failure No release was live before, so none is now.");
            }
            try {
                $rollback = $this->backTo($target, $id, (string) $pointer, $secret, $healthy);
            } catch (DeployError $e) {
                throw new DeployError("$failure Rolling back to release $target failed too: {$e->getMessage()}", ['migration' => $migration] + $e->details);
            }

            throw new DeployError("$failure The Site is back on release $target.", ['migration' => $migration, 'rollback' => $rollback]);
        }
        $this->markHealthy($id);
        if ($installs && !in_array('.htaccess', $this->docroot->list(['.'])['.'] ?? [], true)) {
            throw new DeployError('The first request wrote no .htaccess, so the web root does not deny Content. Check that the host lets PHP write into the docroot.');
        }
        // On the server, a run cut short before this left no report.
        $checked = !$installs && (!$this->onServer || in_array('report.json', $remote['storage/doctor'] ?? [], true));
        $doctor = $checked ? null : $this->doctor($id, $secret);
        [$kept, $pruned] = $this->prune([...($remote['releases'] ?? []), $id], [...array_diff($healthy, [$id]), $id]);

        return [
            'release' => $id,
            'pointer' => (string) $pointer,
            'installed' => $installs,
            'firstAdmin' => $admin[0] ?? null,
            'firstAdminLink' => $this->onServer ? $this->firstAdminLink($admin[0] ?? null) : null,
            'smtpPassword' => $smtpPassword,
            'preflight' => $preflight,
            'snapshot' => $snapshot,
            'migration' => is_array($migration) ? $migration : null,
            'health' => ['status' => $status],
            'doctor' => $doctor,
            'kept' => $kept,
            'pruned' => $pruned,
        ];
    }

    /**
     * Points the Site back at the newest healthy release older than the live one, as `leporello rollback`.
     *
     * @param ?string $to an older release to go back to instead, which may have no record of its health
     * @return Rollback
     */
    public function rollback(?string $to = null): array
    {
        try {
            return $this->rollBackTo($to);
        } finally {
            $this->dropSecret();
        }
    }

    /** @return Rollback */
    private function rollBackTo(?string $to): array
    {
        $secret = $this->deploySecret();
        $remote = $this->docroot->list(['pointers', 'releases']);
        $pointers = self::pointers($remote['pointers'] ?? []);
        if ($pointers === []) {
            throw new DeployError('No release is live on the webspace, so there is none to roll back from.');
        }
        $pointer = end($pointers);
        $live = substr($pointer, 9);
        $before = array_values(array_filter(self::complete($remote['releases'] ?? []), static fn (string $name): bool => strcmp($name, $live) < 0));
        if ($before === []) {
            throw new DeployError("There is no release before $live on the webspace to roll back to.");
        }
        $held = 'The webspace holds ' . implode(', ', $before) . '.';
        if ($to !== null && !in_array($to, $before, true)) {
            throw new DeployError("$to is no release before $live on the webspace. $held");
        }
        $healthy = $this->healthy($remote['releases'] ?? []);
        $target = $to ?? self::lastBefore($live, $healthy) ?? throw new DeployError("The webspace has no record that a release before $live was live and healthy, so nothing changed. $held Name the one that worked with --to <release>.");
        $this->sendSecret($secret);

        return $this->backTo($target, $live, $pointer, $secret, $healthy);
    }

    /**
     * The releases with the record that they were live and healthy, oldest first.
     *
     * @param list<string> $releases what `releases/` holds
     * @return list<string>
     */
    private function healthy(array $releases): array
    {
        $complete = self::complete($releases);
        $held = $complete === [] ? [] : $this->docroot->list(array_map(static fn (string $name): string => "releases/$name", $complete));

        return array_values(array_filter($complete, static fn (string $name): bool => in_array(self::HEALTHY, $held["releases/$name"] ?? [], true)));
    }

    /** Records that $id is live and passed its health check. */
    private function markHealthy(string $id): void
    {
        $empty = "$this->scratch/empty";
        touch($empty);
        $this->docroot->run([['put', $empty, "releases/$id/" . self::HEALTHY]]);
    }

    /**
     * @param list<string> $releases
     * @return list<list<string>> the commands that take back the record of each release's health
     */
    private static function unmark(array $releases): array
    {
        return array_map(static fn (string $name): array => ['-rm', "releases/$name/" . self::HEALTHY], $releases);
    }

    /**
     * @param list<string> $releases sorted
     * @return ?string the newest of $releases older than $release
     */
    private static function lastBefore(string $release, array $releases): ?string
    {
        $older = array_filter($releases, static fn (string $name): bool => strcmp($name, $release) < 0);

        return $older === [] ? null : end($older);
    }

    /**
     * @param list<string> $releases what `releases/` holds
     * @return list<string> the names of the releases that finished uploading, oldest first
     */
    private static function complete(array $releases): array
    {
        $complete = array_values(array_filter(array_unique($releases), static fn (string $name): bool => preg_match('/\A[0-9A-Za-z][0-9A-Za-z-]*\z/', $name) === 1));
        sort($complete, SORT_STRING);

        return $complete;
    }

    /**
     * Brings the Site from the live release back to $target: the Content first, when $target reads an
     * older format, then the pointer.
     *
     * @param string $pointer the live release's pointer
     * @param list<string> $healthy the releases recorded as healthy, of which those after $target lose the record
     * @return Rollback
     */
    private function backTo(string $target, string $live, string $pointer, string $secret, array $healthy): array
    {
        [$status, $report] = $this->askCandidate($target, $secret);
        $checks = is_array($report) && is_array($report['checks'] ?? null) ? $report['checks'] : null;
        $format = is_array($checks['format'] ?? null) ? $checks['format'] : null;
        [$migration, $restored, $replaced] = [null, null, null];
        if ($format !== null && $format['ok'] === false && is_int($format['release'] ?? null)) {
            // The Content is newer than $target reads. Only the deploy endpoints of the live release
            // take it down, and they reach $live only while $target is no candidate.
            $this->docroot->run([['-rm', "candidates/$target"]]);
            $failed = self::failedChecks($checks, ['format', 'migrations']);
            if ($failed !== []) {
                throw $this->stopRollback("The preflight of release $target failed: " . implode(', ', $failed) . ".", $target, $live, ['preflight' => $report]);
            }
            [$status, $migration] = $this->deployStep($live, 'migrate', $secret, ['to' => $format['release']]);
            if ($status !== 200) {
                // The snapshot drops what was published since, so only a step with no way down is worth that.
                if (!is_array($migration) || ($migration['irreversible'] ?? null) !== true) {
                    throw $this->stopRollback("Release $live could not take the Content back to format {$format['release']}: " . self::why($status, $migration) . '.', $target, $live, ['migration' => $migration]);
                }
                $cause = self::why($status, $migration);
                [$status, $answer] = $this->deployStep($live, 'restore', $secret, ['to' => $format['release']]);
                if ($status !== 200 || !is_array($answer) || !is_string($answer['restored'] ?? null) || !is_string($answer['replaced'] ?? null)) {
                    throw $this->stopRollback("Release $live could not take the Content back to format {$format['release']}: $cause. It could not restore a snapshot from before that step either: " . self::why($status, $answer) . '.', $target, $live, ['migration' => $migration, 'restore' => $answer]);
                }
                [$restored, $replaced] = [$answer['restored'], $answer['replaced']];
            }
            [$status, $report] = $this->askCandidate($target, $secret);
        }
        if ($status !== 200 || !is_array($report) || ($report['ok'] ?? null) !== true) {
            $failed = is_array($report) && is_array($report['checks'] ?? null) ? self::failedChecks($report['checks'], []) : [];
            throw $this->stopRollback($failed === [] ? "The preflight of release $target got $status instead of its report." : "The preflight of release $target failed: " . implode(', ', $failed) . '.', $target, $live, ['preflight' => $report, 'migration' => $migration]);
        }

        $back = sprintf('%08d', (int) substr($pointer, 0, 8) + 1) . "-$target";
        $this->switch($back, [$pointer], false, $target, array_values(array_filter($healthy, static fn (string $name): bool => strcmp($name, $target) > 0)));
        $health = $this->healthCheck($target);
        if ($health !== 200) {
            throw new DeployError("Release $target is live again, but its health check got $health.", ['migration' => $migration, 'restored' => $restored]);
        }
        $this->markHealthy($target);

        return [
            'release' => $target,
            'from' => $live,
            'pointer' => $back,
            'preflight' => $report,
            'migration' => $migration,
            'restored' => $restored,
            'replaced' => $replaced,
            'health' => ['status' => $health],
        ];
    }

    /**
     * Ends a rollback that did not switch: $target is no candidate, and the live release may migrate
     * the Content up again. The request that checks on it makes it do so, if a step down went through.
     *
     * @param array<string, mixed> $details
     */
    private function stopRollback(string $message, string $target, string $live, array $details): DeployError
    {
        $this->docroot->run([['-rm', "candidates/$target"], ['-rm', 'storage/' . Migrate::ROLLBACK_FILE]]);

        $health = $this->healthCheck($live, 1);

        return new DeployError($message . ($health === 200 ? " Release $live keeps serving." : " Release $live is still live, but its health check got $health."), $details);
    }

    /** Why a deploy step failed, without a full stop: its own error, or the status when it gave none. */
    private static function why(int $status, mixed $answer): string
    {
        return is_array($answer) && is_string($answer['error'] ?? null) ? rtrim($answer['error'], '.') : "it answered $status";
    }

    /**
     * @param array<mixed> $checks a preflight's checks
     * @param list<string> $except
     * @return list<string> the names of the checks that did not pass
     */
    private static function failedChecks(array $checks, array $except): array
    {
        $failed = array_filter($checks, static fn (mixed $check, int|string $name): bool => !in_array($name, $except, true) && (!is_array($check) || ($check['ok'] ?? null) !== true), ARRAY_FILTER_USE_BOTH);

        return array_map(strval(...), array_keys($failed));
    }

    /** Uploads the release beside the live one, under a name no request reads until it is complete. */
    private function upload(string $id): void
    {
        $code = $this->site->code;
        $parts = ReleaseFiles::parts($code);
        $files = "$this->scratch/files";
        file_put_contents($files, ReleaseFiles::list($code));
        $part = "releases/$id.part";

        $this->docroot->run([
            ['-mkdir', 'releases'],
            ['mkdir', $part],
            ['put', $files, "$part/.files"],
            ...array_map(static fn (string $folder): array => ['put -r', "$code/$folder", "$part/"], $parts),
            ['put', "$this->package/webspace/bootstrap.php", "$part/bootstrap.php"],
            ['rename', $part, "releases/$id"],
        ]);
    }

    /**
     * What only the first Deploy brings: Content and media from the repository where the webspace
     * has none, the first admin's account where it has no account, and the SMTP password where it
     * stores none.
     *
     * @param list<string> $root what the docroot holds
     * @param array{string, ?string}|null $admin the first admin's address and password; without a password, they get a link later
     * @return ?string where the SMTP password went, if this Deploy brought it
     */
    private function install(array $root, bool $installs, ?array $admin, ?string $smtp): ?string
    {
        $code = $this->site->code;
        $commands = [];
        if ($installs) {
            if ($this->onServer && !in_array('content', $root, true) && !is_dir("$code/content")) {
                throw new DeployError('The docroot has no Content yet, and this archive brings none. Write the archive for a first Deploy with --first.');
            }
            foreach (['content', 'media'] as $folder) {
                if (!in_array($folder, $root, true)) {
                    $commands[] = match (true) {
                        !is_dir("$code/$folder") => ['mkdir', $folder],
                        $this->onServer => ['rename', "releases/" . basename($code) . "/$folder", $folder],
                        default => ['put -r', "$code/$folder", './'],
                    };
                }
            }
            $commands[] = ['-mkdir', 'pointers'];
        }
        $staged = SiteFiles::release("$this->scratch/webspace", $code);
        if ($admin !== null && $admin[1] !== null) {
            $accounts = Accounts::of($staged);
            $accounts->createFirstAdmin($accounts->mintSetupSecret(), $admin[0], $admin[1]);
            $storage = "$this->scratch/webspace/storage";
            $commands = [...$commands, ['-mkdir', 'storage'], ['-chmod', '700', 'storage'], ['-mkdir', 'storage/accounts']];
            foreach (ReleaseFiles::below($storage, ['accounts']) as $path) {
                if (!str_ends_with($path, '/')) {
                    $commands[] = ['put', "$storage/$path", "storage/$path"];
                }
            }
        }
        $stored = $smtp === null ? null : Mailer::storePassword($staged, $smtp);
        if ($stored !== null) {
            // OpenSSH creates the file with the local mode, 0600; the chmod covers servers that ignore it.
            $commands = [...$commands, ['-mkdir', 'storage'], ['-chmod', '700', 'storage'], ['put', "$this->scratch/webspace/$stored", $stored], ['chmod', '600', $stored]];
        }
        $this->docroot->run($commands);

        return $stored;
    }

    /** On the server, the secret was made for this run alone, so nothing is left that opens the deploy endpoints. */
    private function dropSecret(): void
    {
        if ($this->onServer) {
            $this->docroot->run([['-rm', 'storage/' . DeployToken::SECRET_FILE]]);
        }
    }

    /** Uploads the deploy secret, readable by the Site's user alone. */
    private function sendSecret(string $secret): void
    {
        $file = "$this->scratch/deploy.json";
        touch($file);
        chmod($file, 0600);
        file_put_contents($file, json_encode(['secret' => $secret], JSON_THROW_ON_ERROR));
        $this->docroot->run([['-mkdir', 'storage'], ['-chmod', '700', 'storage'], ['put', $file, 'storage/' . DeployToken::SECRET_FILE], ['chmod', '600', 'storage/' . DeployToken::SECRET_FILE]]);
    }

    /**
     * Asks release $id whether it can take over, while $live keeps serving.
     *
     * @return array{array<mixed>, bool} the preflight's report, which passed, and whether it found a content format step to migrate
     */
    private function preflight(string $id, string $live, string $secret): array
    {
        [$status, $report] = $this->askCandidate($id, $secret);
        if ($status === 200 && is_array($report) && ($report['ok'] ?? null) === true) {
            $migrations = is_array($report['checks'] ?? null) && is_array($report['checks']['migrations'] ?? null) ? $report['checks']['migrations'] : [];

            return [$report, ($migrations['steps'] ?? []) !== []];
        }
        $this->docroot->run([['-rm', "candidates/$id"]]);
        if (!is_array($report) || !is_array($report['checks'] ?? null)) {
            throw new DeployError("The preflight of release $id got $status instead of its report. Release $live keeps serving.");
        }

        throw new DeployError("The preflight of release $id failed: " . implode(', ', self::failedChecks($report['checks'], [])) . ". Release $live keeps serving.", ['preflight' => $report]);
    }

    /**
     * Names release $id in `candidates/`, so the deploy endpoints reach it, and asks its preflight.
     *
     * @return array{int, mixed} the status and the report
     */
    private function askCandidate(string $id, string $secret): array
    {
        $empty = "$this->scratch/empty";
        touch($empty);
        $this->docroot->run([['-mkdir', 'candidates'], ['put', $empty, "candidates/$id"]]);

        return $this->deployStep($id, 'preflight', $secret);
    }

    /** @return string where release $id kept the Content before its format step, from the docroot */
    private function snapshot(string $id, string $live, string $secret): string
    {
        [$status, $answer] = $this->deployStep($id, 'snapshot', $secret);
        if ($status !== 200 || !is_array($answer) || !is_string($answer['snapshot'] ?? null)) {
            $this->docroot->run([['-rm', "candidates/$id"]]);
            throw new DeployError("Release $id took no snapshot before its format step: it answered $status. Release $live keeps serving.");
        }

        return $answer['snapshot'];
    }

    /**
     * @param array<string, mixed>|null $body sent as JSON
     * @return array{int, mixed} the status and the decoded answer
     */
    private function deployStep(string $id, string $step, string $secret, ?array $body = null): array
    {
        $headers = [DeployToken::HEADER . ': ' . DeployToken::mint($secret, $id, time())];
        [$status, , $answer] = $body === null
            ? $this->send('POST', DeployEndpoint::PREFIX . $step, $headers)
            : $this->send('POST', DeployEndpoint::PREFIX . $step, [...$headers, 'Content-Type: application/json'], json_encode($body, JSON_THROW_ON_ERROR));

        return [$status, json_decode($answer, true)];
    }

    /**
     * Makes $pointer the highest pointer, then removes $old and the candidate. The shim goes up only
     * after the first pointer, so it never runs without one.
     *
     * @param list<string> $old
     * @param list<string> $left the releases a rollback leaves, which are healthy no more
     */
    private function switch(string $pointer, array $old, bool $installs, ?string $candidate, array $left = []): void
    {
        $empty = "$this->scratch/empty";
        touch($empty);
        $this->docroot->run([
            // First, so a rollback cut short never leaves one recorded that the Site has left.
            ...self::unmark($left),
            ['put', $empty, "pointers/$pointer"],
            ...($installs ? [['put', "$this->package/webspace/index.php", 'index.php']] : []),
            ...array_map(static fn (string $name): array => ['rm', "pointers/$name"], $old),
            ...($candidate === null ? [] : [['-rm', "candidates/$candidate"]]),
        ]);
    }

    /**
     * @param list<string> $headers
     * @return array{int, array<string, string>, string} as SiteRequest::send() answers
     */
    private function send(string $method, string $path, array $headers = [], string $body = ''): array
    {
        return SiteRequest::send($this->site, $method, $path, $headers, $body, $this->onServer);
    }

    /** @return int the status of the last try: 200 once the release $id answered */
    private function healthCheck(string $id, int $tries = self::HEALTH_TRIES): int
    {
        $status = 0;
        for ($try = 1; $try <= $tries; $try++) {
            [$status, $headers] = $this->send('GET', '/?release=' . rawurlencode($id));
            if ($status === 200 && ($headers['x-leporello-release'] ?? null) === $id) {
                // A visitor sends no query string, and the HTML cache's rules see only such a request.
                [$status] = $this->send('GET', '/');
                if ($status === 200) {
                    return 200;
                }
            } elseif ($status === 200) {
                $status = 409;
            }
            if ($try < $tries) {
                usleep(500_000);
            }
        }

        return $status;
    }

    /**
     * What to add to a failed health check when the release answers at `/index.php` but the request for
     * `/` never reached it: only the host's rewriting stands between the two.
     */
    private function rulesHint(string $id): string
    {
        $answers = function (string $path) use ($id): bool {
            [, $headers] = $this->send('GET', "$path?release=" . rawurlencode($id));

            return ($headers['x-leporello-release'] ?? null) === $id;
        };

        return !$answers('/') && $answers('/index.php')
            ? ' The release does answer at /index.php, so the upload and PHP work, and the host\'s rewrite rules are the problem: a request for / does not reach index.php. Check that the host applies the rewrite rules in .htaccess.'
            : '';
    }

    /**
     * Has the live release run the doctor check, which chooses the Site lock's mode and learns what the
     * host can do.
     *
     * @return array{lock: string, notOk: list<string>}
     */
    private function doctor(string $id, string $secret): array
    {
        [$status, $report] = $this->deployStep($id, 'doctor', $secret);
        if ($status !== 200 || !is_array($report) || !is_array($report['checks'] ?? null)) {
            throw new DeployError("The doctor check did not run: the Site answered $status.");
        }
        $notOk = array_keys(array_filter($report['checks'], static fn (mixed $check): bool => is_array($check) && ($check['ok'] ?? null) !== true));

        return ['lock' => is_string($report['lock'] ?? null) ? $report['lock'] : '', 'notOk' => array_map(strval(...), $notOk)];
    }

    /**
     * Deletes every release but 3, and uploads that never finished. A healthy release is kept before
     * any other, so failed ones never push out what a rollback goes back to.
     *
     * @param list<string> $releases what `releases/` holds
     * @param list<string> $healthy oldest first, the live one last
     * @return array{list<string>, list<string>} the releases kept and the ones deleted
     */
    private function prune(array $releases, array $healthy): array
    {
        $releases = array_values(array_unique($releases));
        sort($releases, SORT_STRING);
        $kept = array_slice([...array_reverse($healthy), ...array_reverse(array_diff(self::complete($releases), $healthy))], 0, self::KEEP);
        sort($kept, SORT_STRING);
        $doomed = array_values(array_diff($releases, $kept));
        if ($doomed === []) {
            return [$kept, []];
        }

        $this->docroot->run(array_map(fn (string $name): array => ['-get', "releases/$name/.files", "$this->scratch/$name.files"], $doomed));
        $commands = [];
        foreach ($doomed as $name) {
            $commands[] = ['-rm', "storage/snapshots/$name.zip"];
            $listed = @file($this->scratch . "/$name.files", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if ($listed === false) {
                // Not a release a Deploy uploaded, or one whose list never arrived: left alone.
                continue;
            }
            $folders = array_filter($listed, static fn (string $path): bool => str_ends_with($path, '/'));
            rsort($folders, SORT_STRING);
            $commands = [
                ...$commands,
                ...array_map(static fn (string $path): array => ['-rm', "releases/$name/$path"], array_diff($listed, $folders)),
                ...array_map(static fn (string $path): array => ['-rmdir', "releases/$name/" . rtrim($path, '/')], $folders),
                ['-rm', "releases/$name/.files"],
                ...self::unmark([$name]),
                ['-rmdir', "releases/$name"],
            ];
        }
        $this->docroot->run($commands);
        $left = $this->docroot->list(['releases'])['releases'] ?? [];

        return [$kept, array_values(array_diff($doomed, $left))];
    }

    /** @return array{string, ?string} the first admin's address and password, from CI; on the server, they choose the password themselves */
    private function firstAdmin(): array
    {
        $email = (string) getenv('LEPORELLO_ADMIN_EMAIL');
        if ($this->onServer) {
            return $email !== '' ? [$email, null] : throw new DeployError('The webspace has no account yet, so this Deploy makes the first admin. Write the archive with --first, or set LEPORELLO_ADMIN_EMAIL to their address.');
        }
        $file = (string) getenv('LEPORELLO_ADMIN_PASSWORD_FILE');
        if ($email === '' || $file === '') {
            throw new DeployError('The webspace has no account yet, so this Deploy creates the first admin. Set LEPORELLO_ADMIN_EMAIL to their address and LEPORELLO_ADMIN_PASSWORD_FILE to a file with their password.');
        }
        $password = @file_get_contents($file);
        if ($password === false) {
            throw new DeployError('LEPORELLO_ADMIN_PASSWORD_FILE names a file that cannot be read.');
        }

        return [$email, rtrim($password, "\r\n")];
    }

    /**
     * A link by which the first admin chooses their password, until somebody has one. A console keeps
     * what it ran and printed, so no password goes through it, and the link works once.
     *
     * @return ?array{url: string, expiresAt: string}
     */
    private function firstAdminLink(?string $email): ?array
    {
        $accounts = Accounts::of($this->site);
        $byStatus = array_column($accounts->list(), null, 'status');
        $link = match (true) {
            isset($byStatus['active']) => null,
            isset($byStatus['invited']) => $accounts->newLink($byStatus['invited']->account->id, Accounts::CONSOLE_SECONDS)[1] ?? null,
            $email !== null => $accounts->invite($email, 'admin', seconds: Accounts::CONSOLE_SECONDS)[1],
            default => null,
        };

        return $link !== null ? ['url' => "{$this->site->config()->origin()}/panel/#/willkommen/$link->token", 'expiresAt' => $link->expiresAt] : null;
    }

    /** The deploy secret from the file the CI environment names. On the server, one for this run. */
    private function deploySecret(): string
    {
        if ($this->onServer) {
            return bin2hex(random_bytes(32));
        }
        $file = getenv('LEPORELLO_DEPLOY_SECRET_FILE');
        if ($file === false || $file === '') {
            throw new DeployError('Set LEPORELLO_DEPLOY_SECRET_FILE to a file with the Site\'s deploy secret, at least 32 random characters. Every Deploy checks its release with a token keyed by it.');
        }
        $secret = @file_get_contents($file);
        if ($secret === false || strlen(rtrim($secret, "\r\n")) < 32) {
            throw new DeployError('LEPORELLO_DEPLOY_SECRET_FILE names a file that cannot be read or holds fewer than 32 characters.');
        }

        return rtrim($secret, "\r\n");
    }

    /** The SMTP password from the file the CI environment names, since the config never holds it. */
    private function smtpPassword(): string
    {
        $file = getenv('LEPORELLO_SMTP_PASSWORD_FILE');
        if ($file === false || $file === '') {
            throw new DeployError('The config names a mailbox and the webspace stores no password for it. Set LEPORELLO_SMTP_PASSWORD_FILE to a file with the password.');
        }
        $password = @file_get_contents($file);
        if ($password === false || rtrim($password, "\r\n") === '') {
            throw new DeployError('LEPORELLO_SMTP_PASSWORD_FILE names a file that cannot be read or is empty.');
        }

        return rtrim($password, "\r\n");
    }

    /**
     * Pointer names, oldest first. Anything else in `pointers/` is ignored, as the shim would.
     *
     * @param list<string> $names
     * @return list<string>
     */
    private static function pointers(array $names): array
    {
        $pointers = array_values(array_filter($names, static fn (string $name): bool => preg_match('/\A\d{8}-./', $name) === 1));
        sort($pointers, SORT_STRING);

        return $pointers;
    }
}
