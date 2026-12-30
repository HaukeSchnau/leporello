<?php

declare(strict_types=1);

namespace Leporello\Backup;

use Leporello\ContentError;
use Leporello\SiteFiles;

/**
 * One Site's snapshots in the backup repository, through the `restic` command on the PATH.
 *
 * The repository and its password come from files CI hands over, `RESTIC_REPOSITORY_FILE` and
 * `RESTIC_PASSWORD_FILE`, which restic reads itself; whatever else a backend needs, such as its
 * credentials, restic takes from the environment as usual. The repository's location may hold
 * credentials, so an error names it only as "the backup repository".
 *
 * Each snapshot is tagged `leporello` and filed under the Site's canonical host, which keeps the
 * Sites that share a repository apart. Its tree is `snapshot.zip` and `media/`, and `private.sealed` and
 * `files.json` when it came over HTTPS (see Fetch). The folder may be another one each night, so retention
 * groups by host alone, never by the paths.
 */
final readonly class Restic
{
    public const string TAG = 'leporello';

    /** The retention the spec sets: 30 daily and 12 monthly snapshots. */
    private const array KEEP = ['--keep-daily', '30', '--keep-monthly', '12'];

    /** Another Site's nightly job may hold the shared repository's lock, a prune even exclusively. */
    private const array WAIT_FOR_LOCK = ['--retry-lock', '30m'];

    /**
     * @param array<string, string> $env
     * @param string $repository the repository's location, which an error never prints
     */
    private function __construct(public string $host, private array $env, private string $repository) {}

    public static function of(SiteFiles $site): self
    {
        $repository = '';
        foreach (['RESTIC_REPOSITORY_FILE' => 'the backup repository\'s location, as restic -r takes it', 'RESTIC_PASSWORD_FILE' => 'the backup repository\'s password'] as $name => $what) {
            $path = getenv($name);
            if ($path === false || $path === '') {
                throw new ContentError("Set $name to a file with $what. CI hands it over as a secret file.");
            }
            $bytes = @file_get_contents($path);
            if ($bytes === false || trim($bytes) === '') {
                throw new ContentError("$name names a file that cannot be read or is empty.");
            }
            if ($name === 'RESTIC_REPOSITORY_FILE') {
                $repository = trim($bytes);
            }
        }
        $env = getenv();
        // The files decide, so a value left in the environment cannot point restic elsewhere.
        unset($env['RESTIC_REPOSITORY'], $env['RESTIC_PASSWORD'], $env['RESTIC_PASSWORD_COMMAND']);
        $env['TZ'] = 'UTC';

        return new self($site->config()->hosts[0], $env, $repository);
    }

    /**
     * Stores what $folder holds of a backup as one snapshot taken at $time.
     *
     * @return string the snapshot's short ID
     */
    public function store(string $folder, \DateTimeImmutable $time): string
    {
        $output = $this->run(['backup', '--json', '--host', $this->host, '--tag', self::TAG, '--time', $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'), ...array_filter(['snapshot.zip', 'private.sealed', 'files.json', 'media'], static fn (string $name): bool => file_exists("$folder/$name"))], $folder);
        foreach (array_reverse(explode("\n", trim($output))) as $line) {
            $message = json_decode($line, true);
            if (is_array($message) && ($message['message_type'] ?? null) === 'summary' && is_string($message['snapshot_id'] ?? null)) {
                return substr($message['snapshot_id'], 0, 8);
            }
        }

        throw new ContentError('restic stored the backup without naming its snapshot.');
    }

    /**
     * Forgets the Site's snapshots that the retention no longer keeps, then prunes the data only they used.
     *
     * @return array{kept: int, forgotten: list<string>} how many are kept, and the short IDs of those forgotten
     */
    public function forget(): array
    {
        $groups = json_decode($this->run(['forget', '--json', ...$this->filter(), '--group-by', 'host', ...self::KEEP]), true);
        [$kept, $forgotten] = [0, []];
        foreach (is_array($groups) ? $groups : [] as $group) {
            $kept += is_array($group) && is_array($group['keep'] ?? null) ? count($group['keep']) : 0;
            foreach (is_array($group) && is_array($group['remove'] ?? null) ? $group['remove'] : [] as $snapshot) {
                if (is_array($snapshot) && is_string($snapshot['short_id'] ?? null)) {
                    $forgotten[] = $snapshot['short_id'];
                }
            }
        }
        if ($forgotten !== []) {
            $this->run(['prune', '--quiet']);
        }

        return ['kept' => $kept, 'forgotten' => $forgotten];
    }

    /**
     * Restores one of the Site's snapshots into $folder, which is empty.
     *
     * @param string $snapshot `latest`, or a snapshot's ID
     * @return array{id: string, time: string} its short ID and when it was taken
     */
    public function restore(string $snapshot, string $folder): array
    {
        if ($snapshot !== 'latest' && preg_match('/\A[0-9a-f]{8,64}\z/', $snapshot) !== 1) {
            throw new ContentError("$snapshot is no snapshot: name one by its ID, as leporello backup printed it, or restore the latest.");
        }
        // restic takes no ID beside the options that keep to this Site's snapshots.
        $all = $this->snapshots();
        $named = $snapshot === 'latest' ? array_slice($all, 0, 1) : array_values(array_filter($all, static fn (array $one): bool => str_starts_with($one['id'], $snapshot)));
        if (count($named) > 1) {
            throw new ContentError("$snapshot is the start of more than one snapshot's ID: name more of it.");
        }
        $found = $named[0] ?? null;
        if ($found === null) {
            throw new ContentError($snapshot === 'latest' ? "The backup repository holds no snapshot of $this->host." : "The backup repository holds no snapshot $snapshot of $this->host.");
        }
        $this->run(['restore', $found['id'], '--target', $folder]);

        return ['id' => substr($found['id'], 0, 8), 'time' => gmdate('Y-m-d\TH:i:s\Z', $found['time'])];
    }

    /**
     * Writes the newest copy of one stored file that $isGood accepts to $path, or leaves nothing there
     * when no snapshot holds one.
     *
     * @param string $file its path in the snapshot, such as `media/md_…/….jpg`
     * @param \Closure(): bool $isGood whether the copy now at $path is
     * @return ?string the snapshot's short ID
     */
    public function newest(string $file, string $path, \Closure $isGood): ?string
    {
        // One line per snapshot with the file in it, or nothing.
        $matches = json_decode($this->run(['find', '--json', ...$this->filter(), "/$file"]), true);
        $holding = array_map(static fn (mixed $match): mixed => is_array($match) ? $match['snapshot'] ?? null : null, is_array($matches) ? $matches : []);
        foreach ($holding === [] ? [] : $this->snapshots() as ['id' => $id]) {
            if (in_array($id, $holding, true)) {
                $this->run(['dump', $id, "/$file"], into: $path);
                if ($isGood()) {
                    return substr($id, 0, 8);
                }
            }
        }
        @unlink($path);

        return null;
    }

    /**
     * The Site's snapshots, the newest first. restic's own `--latest` counts per folder backed up, and
     * each night's is another.
     *
     * @return list<array{id: string, time: int}> each one's full ID and Unix time
     */
    private function snapshots(): array
    {
        $snapshots = json_decode($this->run(['snapshots', '--json', ...$this->filter()]), true);
        $found = [];
        foreach (is_array($snapshots) ? $snapshots : [] as $snapshot) {
            if (is_array($snapshot) && is_string($snapshot['id'] ?? null) && is_string($snapshot['time'] ?? null)) {
                $found[] = ['id' => $snapshot['id'], 'time' => (new \DateTimeImmutable($snapshot['time']))->getTimestamp()];
            }
        }
        usort($found, static fn (array $a, array $b): int => $b['time'] <=> $a['time']);

        return $found;
    }

    /** @return list<string> the options that select this Site's snapshots */
    private function filter(): array
    {
        return ['--host', $this->host, '--tag', self::TAG];
    }

    /**
     * @param list<string> $arguments
     * @param ?string $into a file that takes what restic prints on stdout, for one that may be too large for memory
     * @return string what restic printed on stdout, unless a file took it
     */
    private function run(array $arguments, ?string $cwd = null, ?string $into = null): string
    {
        $process = @proc_open(['restic', ...self::WAIT_FOR_LOCK, ...$arguments], [0 => ['file', '/dev/null', 'r'], 1 => $into === null ? ['pipe', 'w'] : ['file', $into, 'w'], 2 => ['pipe', 'w']], $pipes, $cwd, $this->env);
        if (!is_resource($process)) {
            throw new ContentError('Could not start restic. The backup needs restic on the PATH.');
        }
        $stdout = $into === null ? (string) stream_get_contents($pipes[1]) : '';
        $stderr = (string) stream_get_contents($pipes[2]);
        $exitCode = proc_close($process);
        if ($exitCode !== 0) {
            $lines = array_values(array_filter(array_map(trim(...), explode("\n", $stderr)), static fn (string $line): bool => $line !== ''));
            $message = str_replace($this->repository, 'the backup repository', implode(' ', array_slice($lines, -3)));

            throw new ContentError("restic {$arguments[0]} failed on the backup repository: " . ($message === '' ? "exit code $exitCode." : $message));
        }

        return $stdout;
    }
}
