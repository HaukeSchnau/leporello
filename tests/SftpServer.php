<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Assert;

/**
 * A real OpenSSH server on loopback that serves SFTP as the user who runs the tests, as a host's
 * SFTP account does. It accepts one key and one password, and lets in no shell: every session is
 * `internal-sftp`.
 *
 * `LEPORELLO_TEST_SSHD` names the sshd binary, whose `ssh-keygen` sits next to it, and
 * `LEPORELLO_TEST_NSS_WRAPPER` the nss_wrapper library. The build sandbox's passwd entry has no
 * shell and no password, so sshd reads a passwd file of the test's own through nss_wrapper, with a
 * shell and the password's crypt hash. Without them the test is skipped, and the Apache check fails
 * on skips.
 */
trait SftpServer
{
    /** The password the server accepts, next to the key. */
    private const string SFTP_PASSWORD = 'sftp-Passwort-der-Backstube';

    /** sshd's keys, config, log and the files a Deploy reads its credentials from. */
    private string $sftpRun;

    private string $sftpAddress;

    /** @var resource|null */
    private $sftpServer = null;

    /** @param bool $shell whether the account also runs commands, as on a host with SSH, rather than SFTP alone */
    private function startSftp(bool $shell = false): void
    {
        $sshd = getenv('LEPORELLO_TEST_SSHD');
        $nssWrapper = getenv('LEPORELLO_TEST_NSS_WRAPPER');
        if ($sshd === false || !is_executable($sshd) || $nssWrapper === false || !is_file($nssWrapper)) {
            Assert::markTestSkipped('Set LEPORELLO_TEST_SSHD to an sshd binary and LEPORELLO_TEST_NSS_WRAPPER to libnss_wrapper.so.');
        }
        $sshd = (string) realpath($sshd);
        $run = $this->sftpRun = sys_get_temp_dir() . '/leporello-sftp-' . bin2hex(random_bytes(6));
        mkdir($run);
        foreach (['host_key', 'client_key', 'other_key'] as $key) {
            self::sftpCommand([dirname($sshd) . '/ssh-keygen', '-q', '-t', 'ed25519', '-N', '', '-C', '', '-f', "$run/$key"]);
        }
        copy("$run/client_key.pub", "$run/authorized_keys");

        $user = (string) (posix_getpwuid(posix_geteuid())['name'] ?? 'nixbld');
        $passwd = sprintf("%s:%s:%d:%d:SFTP account:%s:%s\n", $user, crypt(self::SFTP_PASSWORD, '$6$' . bin2hex(random_bytes(8)) . '$'), posix_geteuid(), posix_getegid(), $run, '/bin/sh');
        file_put_contents("$run/passwd", $passwd);
        file_put_contents("$run/group", sprintf("users:x:%d:\n", posix_getegid()));

        $this->sftpAddress = FreeAddress::next();
        [$host, $port] = explode(':', $this->sftpAddress);
        file_put_contents("$run/sshd_config", <<<CONF
            ListenAddress $this->sftpAddress
            HostKey $run/host_key
            PidFile $run/sshd.pid
            AuthorizedKeysFile $run/authorized_keys
            PasswordAuthentication yes
            KbdInteractiveAuthentication no
            UsePAM no
            StrictModes no
            # A failed login must not lock the next test out of loopback.
            PerSourcePenalties no
            LogLevel VERBOSE
            Subsystem sftp internal-sftp

            CONF . ($shell ? '' : "ForceCommand internal-sftp\n"));
        $hostKey = explode(' ', trim((string) file_get_contents("$run/host_key.pub")));
        file_put_contents("$run/known_hosts", "[$host]:$port $hostKey[0] $hostKey[1]\n");
        file_put_contents("$run/password", self::SFTP_PASSWORD . "\n");

        $server = proc_open(
            [$sshd, '-D', '-e', '-f', "$run/sshd_config"],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', "$run/sshd.log", 'a'], 2 => ['file', "$run/sshd.log", 'a']],
            $pipes,
            null,
            ['LD_PRELOAD' => $nssWrapper, 'NSS_WRAPPER_PASSWD' => "$run/passwd", 'NSS_WRAPPER_GROUP' => "$run/group"] + getenv(),
        );
        Assert::assertIsResource($server);
        $this->sftpServer = $server;
        $deadline = microtime(true) + 10;
        while (($socket = @stream_socket_client("tcp://$this->sftpAddress", $errorCode, $error, 1)) === false) {
            Assert::assertTrue(proc_get_status($server)['running'] && microtime(true) < $deadline, "sshd did not start:\n" . $this->sftpLog());
            usleep(20_000);
        }
        fclose($socket);
    }

    private function stopSftp(): void
    {
        if ($this->sftpServer !== null) {
            proc_terminate($this->sftpServer);
            proc_close($this->sftpServer);
            $this->sftpServer = null;
        }
        if (isset($this->sftpRun) && is_dir($this->sftpRun)) {
            self::removeTree($this->sftpRun);
        }
    }

    /** The URL a Deploy uploads to: the docroot on this server, by its absolute path. */
    private function sftpTarget(): string
    {
        $user = (string) (posix_getpwuid(posix_geteuid())['name'] ?? 'nixbld');

        return "sftp://$user@$this->sftpAddress$this->site";
    }

    /**
     * Runs $command in the account's shell over SSH, as an agent does on a host with SSH.
     *
     * @return array{int, string, string} exit code, stdout and stderr
     */
    private function ssh(string $command): array
    {
        [$host, $port] = explode(':', $this->sftpAddress);
        $user = (string) (posix_getpwuid(posix_geteuid())['name'] ?? 'nixbld');
        $env = getenv();
        unset($env['SSH_AUTH_SOCK']);
        $process = proc_open(
            ['ssh', '-F', '/dev/null', '-o', 'BatchMode=yes', '-o', 'StrictHostKeyChecking=yes', '-o', 'GlobalKnownHostsFile=/dev/null', '-o', "UserKnownHostsFile=$this->sftpRun/known_hosts", '-o', 'IdentitiesOnly=yes', '-i', "$this->sftpRun/client_key", '-p', $port, "$user@$host", $command],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $env,
        );
        Assert::assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);

        return [proc_close($process), $stdout, $stderr];
    }

    private function sftpLog(): string
    {
        return (string) @file_get_contents("$this->sftpRun/sshd.log");
    }

    /** @param list<string> $command */
    private static function sftpCommand(array $command): void
    {
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        Assert::assertIsResource($process);
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        Assert::assertSame(0, proc_close($process), implode(' ', $command) . ":\n$output");
    }
}
