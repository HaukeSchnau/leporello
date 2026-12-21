<?php

declare(strict_types=1);

namespace Leporello\Deploy;

use Leporello\Http\DeployEndpoint;
use Leporello\Mail\Mailer;
use Leporello\SiteFiles;
use Leporello\TestHooks;
use Leporello\Users\Accounts;

/**
 * Brings a client Site's repository, built in CI, onto its webspace over SFTP:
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
 *    which clears the cache the release before rendered. When it fails, a still higher pointer
 *    names the release before again, unless the Content was migrated, which that release cannot read.
 * 5. Keep the newest 3 releases, and the live one, and the snapshots of those.
 *
 * A Deploy never writes `content/`, `media/`, `storage/` or `cache/`, with one exception: the first
 * Deploy to an empty docroot installs the Site. It uploads the shim, the repository's Content and
 * media, and the first admin's account, made here with a one-time setup secret that never leaves
 * this process. Its health check writes `.htaccess`, and it then runs the doctor check as that admin.
 * Any Deploy also brings the first admin when the webspace has no account, and the SMTP password
 * when the config names a mailbox and the webspace stores no password for it. Every Deploy brings
 * the deploy secret to `storage/deploy.json`, and the release it deploys writes its snapshot and
 * migrates the Content, both through the deploy endpoints.
 */
final readonly class Deploy
{
    /** The releases kept on the webspace, the live one aside. */
    private const int KEEP = 3;

    private const int HEALTH_TRIES = 10;

    /**
     * @param string $package the folder of the leporello package that runs, which holds `webspace/`
     * @param string $scratch a private folder for the duration of the Deploy
     */
    public function __construct(
        private SiteFiles $site,
        private Sftp $sftp,
        private string $package,
        private string $scratch,
    ) {}

    /**
     * @return array{release: string, pointer: string, installed: bool, firstAdmin: ?string, smtpPassword: ?string, preflight: ?array<mixed>, snapshot: ?string, migration: ?array<mixed>, health: array{status: int}, doctor: ?array{lock: string, notOk: list<string>}, kept: list<string>, pruned: list<string>}
     */
    public function __invoke(string $id): array
    {
        $secret = $this->deploySecret();
        $remote = $this->sftp->list(['.', 'pointers', 'releases', 'storage', 'storage/accounts']);
        $root = $remote['.'] ?? throw new DeployError('The docroot does not exist on the SFTP server.');
        $installs = !in_array('index.php', $root, true);
        $admin = preg_grep('/\Aus_\w+\.json\z/', $remote['storage/accounts'] ?? []) === [] ? $this->firstAdmin() : null;
        $smtp = $this->site->config()->smtp !== null && !in_array('smtp.json', $remote['storage'] ?? [], true) ? $this->smtpPassword() : null;
        $pointers = self::pointers($remote['pointers'] ?? []);
        $live = $pointers === [] ? null : substr(end($pointers), 9);

        $this->upload($id);
        $smtpPassword = $installs || $admin !== null || $smtp !== null ? $this->install($root, $installs, $admin, $smtp) : null;
        $this->sendSecret($secret);
        [$preflight, $migrates] = $live === null ? [null, false] : $this->preflight($id, $live, $secret);
        $snapshot = $migrates && $live !== null ? $this->snapshot($id, $live, $secret) : null;
        $pointer = sprintf('%08d', ($pointers === [] ? 0 : (int) substr(end($pointers), 0, 8)) + 1) . "-$id";
        $this->switch($pointer, $pointers, $installs, $live === null ? null : $id);
        $migration = $migrates ? $this->migrate($id, $secret) : null;

        $status = $this->healthCheck($id);
        if ($status !== 200) {
            if ($live !== null && $migration === null) {
                $this->switch(sprintf('%08d', (int) substr($pointer, 0, 8) + 1) . "-$live", [$pointer], false, null);
            }
            throw new DeployError("The health check got $status instead of a page from release $id. " . match (true) {
                $live === null => 'No release was live before, so none is now.',
                $migration !== null => "Release $id stays live, because release $live cannot read the Content it migrated.",
                default => "The Site is back on release $live.",
            });
        }
        $doctor = null;
        if ($installs) {
            if (!in_array('.htaccess', $this->sftp->list(['.'])['.'] ?? [], true)) {
                throw new DeployError('The first request wrote no .htaccess, so the web root does not deny Content. Check that the host lets PHP write into the docroot.');
            }
            $doctor = $admin === null ? null : $this->doctor($admin);
        }
        [$kept, $pruned] = $this->prune($id, [...($remote['releases'] ?? []), $id]);

        return [
            'release' => $id,
            'pointer' => $pointer,
            'installed' => $installs,
            'firstAdmin' => $admin[0] ?? null,
            'smtpPassword' => $smtpPassword,
            'preflight' => $preflight,
            'snapshot' => $snapshot,
            'migration' => $migration,
            'health' => ['status' => $status],
            'doctor' => $doctor,
            'kept' => $kept,
            'pruned' => $pruned,
        ];
    }

    /** Uploads the release beside the live one, under a name no request reads until it is complete. */
    private function upload(string $id): void
    {
        $code = $this->site->code;
        $parts = array_values(array_filter(['site', 'build', 'assets', 'vendor'], static fn (string $part): bool => is_dir("$code/$part")));
        $files = "$this->scratch/files";
        file_put_contents($files, implode("\n", [...self::listing($code, $parts), 'bootstrap.php']) . "\n");
        $part = "releases/$id.part";

        $this->sftp->run([
            '-mkdir releases',
            'mkdir ' . Sftp::quote($part),
            'put ' . Sftp::quote($files) . ' ' . Sftp::quote("$part/.files"),
            ...array_map(static fn (string $folder): string => 'put -r ' . Sftp::quote("$code/$folder") . ' ' . Sftp::quote("$part/"), $parts),
            'put ' . Sftp::quote("$this->package/webspace/bootstrap.php") . ' ' . Sftp::quote("$part/bootstrap.php"),
            'rename ' . Sftp::quote($part) . ' ' . Sftp::quote("releases/$id"),
        ]);
    }

    /**
     * What only the first Deploy brings: Content and media from the repository where the webspace
     * has none, the first admin's account where it has no account, and the SMTP password where it
     * stores none.
     *
     * @param list<string> $root what the docroot holds
     * @param array{string, string}|null $admin the first admin's address and password
     * @return ?string where the SMTP password went, if this Deploy brought it
     */
    private function install(array $root, bool $installs, ?array $admin, ?string $smtp): ?string
    {
        $code = $this->site->code;
        $commands = [];
        if ($installs) {
            foreach (['content', 'media'] as $folder) {
                if (!in_array($folder, $root, true)) {
                    $commands[] = is_dir("$code/$folder") ? 'put -r ' . Sftp::quote("$code/$folder") . ' ./' : "mkdir $folder";
                }
            }
            $commands[] = '-mkdir pointers';
        }
        $staged = SiteFiles::release("$this->scratch/webspace", $code);
        if ($admin !== null) {
            $accounts = Accounts::of($staged);
            $accounts->createFirstAdmin($accounts->mintSetupSecret(), ...$admin);
            $storage = "$this->scratch/webspace/storage";
            $commands = [...$commands, '-mkdir storage', '-mkdir storage/accounts'];
            foreach (self::listing($storage, ['accounts']) as $path) {
                $commands[] = str_ends_with($path, '/') ? '' : 'put ' . Sftp::quote("$storage/$path") . ' ' . Sftp::quote("storage/$path");
            }
        }
        $stored = $smtp === null ? null : Mailer::storePassword($staged, $smtp);
        if ($stored !== null) {
            // OpenSSH creates the file with the local mode, 0600; the chmod covers servers that ignore it.
            $commands = [...$commands, '-mkdir storage', 'put ' . Sftp::quote("$this->scratch/webspace/$stored") . ' ' . Sftp::quote($stored), 'chmod 600 ' . Sftp::quote($stored)];
        }
        $this->sftp->run(array_values(array_unique(array_filter($commands))));

        return $stored;
    }

    /** Uploads the deploy secret, readable by the Site's user alone. */
    private function sendSecret(string $secret): void
    {
        $file = "$this->scratch/deploy.json";
        touch($file);
        chmod($file, 0600);
        file_put_contents($file, json_encode(['secret' => $secret], JSON_THROW_ON_ERROR));
        $this->sftp->run(['-mkdir storage', 'put ' . Sftp::quote($file) . ' ' . Sftp::quote('storage/' . DeployToken::SECRET_FILE), 'chmod 600 ' . Sftp::quote('storage/' . DeployToken::SECRET_FILE)]);
    }

    /**
     * Asks release $id whether it can take over, while $live keeps serving.
     *
     * @return array{array<mixed>, bool} the preflight's report, which passed, and whether it found a content format step to migrate
     */
    private function preflight(string $id, string $live, string $secret): array
    {
        $empty = "$this->scratch/empty";
        touch($empty);
        $this->sftp->run(['-mkdir candidates', 'put ' . Sftp::quote($empty) . ' ' . Sftp::quote("candidates/$id")]);
        [$status, , $body] = $this->deployStep($id, 'preflight', $secret);
        $report = json_decode($body, true);
        if ($status === 200 && is_array($report) && ($report['ok'] ?? null) === true) {
            $migrations = is_array($report['checks'] ?? null) && is_array($report['checks']['migrations'] ?? null) ? $report['checks']['migrations'] : [];

            return [$report, ($migrations['steps'] ?? []) !== []];
        }
        $this->sftp->run(['-rm ' . Sftp::quote("candidates/$id")]);
        if (!is_array($report) || !is_array($report['checks'] ?? null)) {
            throw new DeployError("The preflight of release $id got $status instead of its report. Release $live keeps serving.");
        }
        $failed = array_keys(array_filter($report['checks'], static fn (mixed $check): bool => !is_array($check) || ($check['ok'] ?? null) !== true));

        throw new DeployError("The preflight of release $id failed: " . implode(', ', array_map(strval(...), $failed)) . ". Release $live keeps serving.", ['preflight' => $report]);
    }

    /** @return string where release $id kept the Content before its format step, from the docroot */
    private function snapshot(string $id, string $live, string $secret): string
    {
        [$status, , $body] = $this->deployStep($id, 'snapshot', $secret);
        $answer = json_decode($body, true);
        if ($status !== 200 || !is_array($answer) || !is_string($answer['snapshot'] ?? null)) {
            $this->sftp->run(['-rm ' . Sftp::quote("candidates/$id")]);
            throw new DeployError("Release $id took no snapshot before its format step: it answered $status. Release $live keeps serving.");
        }

        return $answer['snapshot'];
    }

    /**
     * Has the live release $id bring the Content to its format.
     *
     * @return array<mixed> what it did
     */
    private function migrate(string $id, string $secret): array
    {
        [$status, , $body] = $this->deployStep($id, 'migrate', $secret);
        $answer = json_decode($body, true);
        if ($status !== 200 || !is_array($answer)) {
            $error = is_array($answer) && is_string($answer['error'] ?? null) ? $answer['error'] : "it answered $status";
            throw new DeployError("Release $id is live, but migrating the Content failed: $error. Visitors get the cached pages until the Content is at the release's format, and the panel cannot publish.", ['migration' => $answer]);
        }

        return $answer;
    }

    /** @return array{int, array<string, string>, string} */
    private function deployStep(string $id, string $step, string $secret): array
    {
        return $this->request('POST', DeployEndpoint::PREFIX . $step, [DeployToken::HEADER . ': ' . DeployToken::mint($secret, $id, time())]);
    }

    /**
     * Makes $pointer the highest pointer, then removes $old and the candidate. The shim goes up only
     * after the first pointer, so it never runs without one.
     *
     * @param list<string> $old
     */
    private function switch(string $pointer, array $old, bool $installs, ?string $candidate): void
    {
        $empty = "$this->scratch/empty";
        touch($empty);
        $this->sftp->run([
            'put ' . Sftp::quote($empty) . ' ' . Sftp::quote("pointers/$pointer"),
            ...($installs ? ['put ' . Sftp::quote("$this->package/webspace/index.php") . ' index.php'] : []),
            ...array_map(static fn (string $name): string => 'rm ' . Sftp::quote("pointers/$name"), $old),
            ...($candidate === null ? [] : ['-rm ' . Sftp::quote("candidates/$candidate")]),
        ]);
    }

    /** @return int the status of the last try: 200 once the release $id answered */
    private function healthCheck(string $id): int
    {
        $status = 0;
        for ($try = 1; $try <= self::HEALTH_TRIES; $try++) {
            [$status, $headers] = $this->request('GET', '/?release=' . rawurlencode($id));
            if ($status === 200 && ($headers['x-leporello-release'] ?? null) === $id) {
                return 200;
            }
            $status = $status === 200 ? 409 : $status;
            usleep(500_000);
        }

        return $status;
    }

    /**
     * Logs in as the first admin and runs the doctor check, which chooses the Site lock's mode and
     * learns what the host can do. The session ends afterwards.
     *
     * @param array{string, string} $admin
     * @return array{lock: string, notOk: list<string>}
     */
    private function doctor(array $admin): array
    {
        [$status, $headers, $body] = $this->request('POST', '/panel/api/login', ['Content-Type: application/json'], json_encode(['email' => $admin[0], 'password' => $admin[1]], JSON_THROW_ON_ERROR));
        $session = json_decode($body, true);
        if ($status !== 200 || !is_array($session) || !is_string($session['csrf'] ?? null) || preg_match('/\A(leporello_session=[^;]+)/', $headers['set-cookie'] ?? '', $cookie) !== 1) {
            throw new DeployError("The first admin could not log in to run the doctor check: the Site answered $status.");
        }
        $asAdmin = ["Cookie: $cookie[1]", "X-Leporello-Csrf: {$session['csrf']}", 'Content-Type: application/json'];
        [$status, , $body] = $this->request('POST', '/panel/api/doctor', $asAdmin, '{}');
        $this->request('POST', '/panel/api/logout', $asAdmin, '{}');
        $report = json_decode($body, true);
        if ($status !== 200 || !is_array($report) || !is_array($report['checks'] ?? null)) {
            throw new DeployError("The doctor check did not run: the Site answered $status.");
        }
        $notOk = array_keys(array_filter($report['checks'], static fn (mixed $check): bool => is_array($check) && ($check['ok'] ?? null) !== true));

        return ['lock' => is_string($report['lock'] ?? null) ? $report['lock'] : '', 'notOk' => array_map(strval(...), $notOk)];
    }

    /**
     * Deletes every release but the newest 3 and the live one, and uploads that never finished.
     *
     * @param list<string> $releases what `releases/` holds
     * @return array{list<string>, list<string>} the releases kept and the ones deleted
     */
    private function prune(string $live, array $releases): array
    {
        $releases = array_values(array_unique($releases));
        sort($releases, SORT_STRING);
        $complete = array_values(array_filter($releases, static fn (string $name): bool => !str_ends_with($name, '.part')));
        $kept = array_values(array_unique([...array_slice($complete, -self::KEEP), $live]));
        sort($kept, SORT_STRING);
        $doomed = array_values(array_diff($releases, $kept));
        if ($doomed === []) {
            return [$kept, []];
        }

        $this->sftp->run(array_map(fn (string $name): string => '-get ' . Sftp::quote("releases/$name/.files") . ' ' . Sftp::quote("$this->scratch/$name.files"), $doomed));
        $commands = [];
        foreach ($doomed as $name) {
            $commands[] = '-rm ' . Sftp::quote("storage/snapshots/$name.zip");
            $listed = @file($this->scratch . "/$name.files", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if ($listed === false) {
                // Not a release a Deploy uploaded, or one whose list never arrived: left alone.
                continue;
            }
            $folders = array_filter($listed, static fn (string $path): bool => str_ends_with($path, '/'));
            rsort($folders, SORT_STRING);
            $commands = [
                ...$commands,
                ...array_map(static fn (string $path): string => '-rm ' . Sftp::quote("releases/$name/$path"), array_diff($listed, $folders)),
                ...array_map(static fn (string $path): string => '-rmdir ' . Sftp::quote("releases/$name/" . rtrim($path, '/')), $folders),
                '-rm ' . Sftp::quote("releases/$name/.files"),
                '-rmdir ' . Sftp::quote("releases/$name"),
            ];
        }
        $this->sftp->run($commands);
        $left = $this->sftp->list(['releases'])['releases'] ?? [];

        return [$kept, array_values(array_diff($doomed, $left))];
    }

    /** @return array{string, string} the first admin's address and password, from CI */
    private function firstAdmin(): array
    {
        $email = getenv('LEPORELLO_ADMIN_EMAIL');
        $file = getenv('LEPORELLO_ADMIN_PASSWORD_FILE');
        if ($email === false || $email === '' || $file === false || $file === '') {
            throw new DeployError('The webspace has no account yet, so this Deploy creates the first admin. Set LEPORELLO_ADMIN_EMAIL to their address and LEPORELLO_ADMIN_PASSWORD_FILE to a file with their password.');
        }
        $password = @file_get_contents($file);
        if ($password === false) {
            throw new DeployError('LEPORELLO_ADMIN_PASSWORD_FILE names a file that cannot be read.');
        }

        return [$email, rtrim($password, "\r\n")];
    }

    /** The deploy secret from the file the CI environment names. */
    private function deploySecret(): string
    {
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
     * A request to the Site at its origin, the canonical host over HTTPS.
     *
     * @param list<string> $headers
     * @return array{int, array<string, string>, string} status, headers by lower-case name, body
     */
    private function request(string $method, string $path, array $headers = [], string $body = ''): array
    {
        $config = $this->site->config();
        $host = $config->hosts[0];
        $address = TestHooks::siteAddress();
        $context = stream_context_create(['http' => [
            'method' => $method,
            'header' => [...$headers, "Host: $host", 'Content-Length: ' . strlen($body)],
            'content' => $body,
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => 30,
        ]]);
        $stream = @fopen($address === null ? $config->origin() . $path : "http://$address$path", 'r', false, $context);
        if ($stream === false) {
            return [0, [], ''];
        }
        $head = stream_get_meta_data($stream)['wrapper_data'] ?? [];
        $answer = (string) stream_get_contents($stream);
        fclose($stream);
        $status = 0;
        $named = [];
        foreach (is_array($head) ? $head : [] as $line) {
            if (!is_string($line)) {
                continue;
            }
            if (preg_match('~\AHTTP/\S+ (\d{3})~', $line, $match) === 1) {
                $status = (int) $match[1];
            } elseif (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $named[strtolower(trim($name))] = trim($value);
            }
        }

        return [$status, $named, $answer];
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

    /**
     * Every folder (with a trailing slash) and regular file below $parts of $root, relative to it.
     * sftp skips symbolic links on upload, so they are left out here too.
     *
     * @param list<string> $parts
     * @return list<string>
     */
    private static function listing(string $root, array $parts): array
    {
        $paths = [];
        foreach ($parts as $part) {
            $paths[] = "$part/";
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator("$root/$part", \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
            foreach ($iterator as $entry) {
                if (!$entry instanceof \SplFileInfo || $entry->isLink() || str_contains($entry->getFilename(), "\n")) {
                    continue;
                }
                $relative = substr($entry->getPathname(), strlen($root) + 1);
                if ($entry->isDir()) {
                    $paths[] = "$relative/";
                } elseif ($entry->isFile()) {
                    $paths[] = $relative;
                }
            }
        }

        return $paths;
    }
}
