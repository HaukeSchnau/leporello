<?php

declare(strict_types=1);

namespace Leporello\Deploy;

/**
 * A webspace's docroot over SFTP, through OpenSSH's `sftp` in batch mode, so a host needs nothing
 * but an SFTP account. Each run() is one session that starts in the docroot and stops at the first
 * command that fails, unless the command starts with `-`.
 *
 * The credentials come from files CI hands over, never from the command line or the environment's
 * values: `LEPORELLO_SFTP_KEY_FILE` or `LEPORELLO_SFTP_PASSWORD_FILE`, and the server's host key in
 * `LEPORELLO_SFTP_KNOWN_HOSTS_FILE`, which ssh checks strictly. A password reaches ssh through
 * `SSH_ASKPASS`, a script that reads its file, so it is in no process's arguments or environment.
 */
final readonly class Sftp
{
    /**
     * @param list<string> $command `sftp` with its options
     * @param string $destination `user@host`
     * @param array<string, string> $env the process's environment
     * @param string $root the docroot, as `cd` takes it
     */
    private function __construct(
        private array $command,
        private string $destination,
        private array $env,
        private string $root,
    ) {}

    /**
     * @param string $url `sftp://user@host[:port]/path`, the path absolute, or below the login folder after `/~/`
     * @param string $scratch a private folder for the duration of the Deploy, which gets copies of the credentials
     */
    public static function open(string $url, string $scratch): self
    {
        $parts = parse_url($url);
        if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== 'sftp' || !isset($parts['user'], $parts['host']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new DeployError("$url is no SFTP target. Name it as sftp://user@host/path/to/docroot, or sftp://user@host/~/docroot below the login folder. A password goes in LEPORELLO_SFTP_PASSWORD_FILE, never in the URL.");
        }
        $path = rawurldecode($parts['path'] ?? '/');
        $root = match (true) {
            $path === '/~' || $path === '/~/' => '.',
            str_starts_with($path, '/~/') => substr($path, 3),
            default => $path,
        };

        $env = getenv();
        unset($env['SSH_AUTH_SOCK']);
        $options = ['-F', '/dev/null', '-o', 'ConnectTimeout=30', '-o', 'StrictHostKeyChecking=yes', '-o', 'GlobalKnownHostsFile=/dev/null', '-o', 'UserKnownHostsFile=' . self::copy('LEPORELLO_SFTP_KNOWN_HOSTS_FILE', "$scratch/known_hosts")];
        if (self::file('LEPORELLO_SFTP_KEY_FILE') !== null) {
            $options = [...$options, '-i', self::copy('LEPORELLO_SFTP_KEY_FILE', "$scratch/key"), '-o', 'IdentitiesOnly=yes', '-o', 'PasswordAuthentication=no', '-o', 'KbdInteractiveAuthentication=no'];
        } elseif (self::file('LEPORELLO_SFTP_PASSWORD_FILE') !== null) {
            $password = self::copy('LEPORELLO_SFTP_PASSWORD_FILE', "$scratch/password");
            file_put_contents($password, rtrim((string) file_get_contents($password), "\r\n"));
            $askpass = "$scratch/askpass";
            file_put_contents($askpass, "#!/bin/sh\nexec cat " . escapeshellarg($password) . "\n");
            chmod($askpass, 0700);
            $env = ['SSH_ASKPASS' => $askpass, 'SSH_ASKPASS_REQUIRE' => 'force'] + $env;
            // `-b` turns BatchMode on, which forbids asking for a password. ssh takes an option's first value, so this comes first.
            $options = [...$options, '-o', 'BatchMode=no', '-o', 'PubkeyAuthentication=no', '-o', 'PreferredAuthentications=password,keyboard-interactive', '-o', 'NumberOfPasswordPrompts=1'];
        } else {
            throw new DeployError('Set LEPORELLO_SFTP_KEY_FILE to a file with the SFTP private key, or LEPORELLO_SFTP_PASSWORD_FILE to a file with the SFTP password.');
        }
        if (isset($parts['port'])) {
            $options = [...$options, '-P', (string) $parts['port']];
        }

        return new self(['sftp', ...$options], "{$parts['user']}@{$parts['host']}", $env, $root);
    }

    /**
     * Runs $commands in one session in the docroot.
     *
     * @param list<string> $commands sftp commands, with paths through quote()
     * @return string what sftp printed, each command echoed on a line of its own after `sftp> `
     * @throws DeployError when a command without a leading `-` failed, or the session did not start
     */
    public function run(array $commands): string
    {
        // Files, not pipes: sftp prints each command it gets, and a pipe holds 64 KB, or 8 KB for a user with
        // many of them open. Deleting a release takes a command for each file, so sftp would wait for us to
        // read while we wait for it to take the next command.
        [$input, $errors] = [tmpfile(), tmpfile()];
        if ($input === false || $errors === false) {
            throw new DeployError('Could not create a temp file for the sftp commands.');
        }
        fwrite($input, implode("\n", ['cd ' . self::quote($this->root), ...$commands]) . "\n");
        rewind($input);
        $process = proc_open([...$this->command, '-b', '-', $this->destination], [0 => $input, 1 => ['pipe', 'w'], 2 => $errors], $pipes, null, $this->env);
        if (!is_resource($process)) {
            throw new DeployError('Could not start sftp. A Deploy needs OpenSSH\'s sftp on the PATH.');
        }
        $stdout = (string) stream_get_contents($pipes[1]);
        if (proc_close($process) !== 0) {
            rewind($errors);
            throw new DeployError(self::failure((string) stream_get_contents($errors)));
        }

        return $stdout;
    }

    /**
     * The entries of each folder, without `.` and `..`, sorted.
     *
     * @param list<string> $folders paths below the docroot, `.` for the docroot
     * @return array<string, list<string>|null> by folder, null where it does not exist
     */
    public function list(array $folders): array
    {
        $stdout = $this->run(array_map(static fn (string $folder): string => '-ls -1a ' . self::quote($folder), $folders));
        $listed = array_fill_keys($folders, null);
        $at = -1;
        foreach (explode("\n", $stdout) as $line) {
            if (str_starts_with($line, 'sftp> ')) {
                $at += str_starts_with($line, 'sftp> -ls ') ? 1 : 0;
                continue;
            }
            $folder = $folders[$at] ?? null;
            if ($folder === null || $line === '') {
                continue;
            }
            $name = str_starts_with($line, "$folder/") ? substr($line, strlen($folder) + 1) : $line;
            $listed[$folder] ??= [];
            if (!in_array($name, ['.', '..'], true)) {
                $listed[$folder][] = $name;
            }
        }
        foreach ($listed as &$names) {
            if ($names !== null) {
                sort($names, SORT_STRING);
            }
        }

        return $listed;
    }

    /**
     * A path as one argument of an sftp command: every character but letters, digits and `._/-`
     * escaped with a backslash, which also keeps a glob character literal.
     */
    public static function quote(string $path): string
    {
        return (string) preg_replace('~[^A-Za-z0-9._/-]~', '\\\\$0', $path);
    }

    /** The path in the environment variable $name, or null when it is not set. */
    private static function file(string $name): ?string
    {
        $path = getenv($name);

        return $path === false || $path === '' ? null : $path;
    }

    /** Copies the file $name names to $to, readable by this user alone, as ssh requires of a key. */
    private static function copy(string $name, string $to): string
    {
        $from = self::file($name) ?? throw new DeployError("Set $name to a file. CI hands it over as a secret file.");
        $bytes = @file_get_contents($from);
        if ($bytes === false) {
            throw new DeployError("$name names a file that cannot be read.");
        }
        if (!touch($to) || !chmod($to, 0600) || file_put_contents($to, $bytes) === false) {
            throw new \RuntimeException("Could not copy $name.");
        }

        return $to;
    }

    private static function failure(string $stderr): string
    {
        $lines = array_values(array_filter(array_map(trim(...), explode("\n", $stderr)), static fn (string $line): bool => $line !== '' && !str_starts_with($line, 'Connection closed')));
        $last = $lines === [] ? 'sftp failed without a message.' : implode(' ', array_slice($lines, -3));
        if (str_contains($stderr, 'Host key verification failed') || str_contains($stderr, 'REMOTE HOST IDENTIFICATION HAS CHANGED')) {
            return "$last The SFTP server's host key is not the one in LEPORELLO_SFTP_KNOWN_HOSTS_FILE, so nothing was sent.";
        }

        return "SFTP: $last";
    }
}
