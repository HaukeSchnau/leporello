<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Assert;

/**
 * The fixture Site laid out as a webspace and served by PHP's built-in server, one per test.
 * `$this->site` is the docroot, so `leporello()` and `read()` from FixtureSite work on it too.
 * Requests carry the fixture's allowlisted host, with the test server's port.
 */
trait Webspace
{
    use FixtureSite {
        setUp as private setUpFixtureSite;
        tearDown as private tearDownFixtureSite;
    }

    private const string RELEASE = 'test';

    /** Tests edit the Site's code while the server runs. OPcache would serve the old code for up to 2 s. */
    private const array FRESH_CODE = ['-d', 'opcache.revalidate_freq=0'];

    /** The host the fixture's config allows. */
    private const string HOST = 'backstube-moewe.test';

    /** @var list<resource> the server processes, stopped in tearDown */
    private array $servers = [];

    /** Where the test server listens: `127.0.0.1:<port>`. */
    private string $address;

    /** @var array<string, string> what restartServer() last added to the server's environment */
    private array $serverEnv = [];

    protected function setUp(): void
    {
        $this->setUpFixtureSite();

        // A Deploy uploads the release with what `leporello build` wrote.
        Assert::assertSame(0, $this->leporello(['build'])[0]);
        $release = $this->release();
        mkdir("$release/vendor", 0777, true);
        rename("$this->site/site", "$release/site");
        rename("$this->site/build", "$release/build");
        rename("$this->site/assets", "$release/assets");
        copy(dirname(__DIR__) . '/webspace/bootstrap.php', "$release/bootstrap.php");
        // The release's own vendor/ stands in for the one a Deploy uploads.
        file_put_contents("$release/vendor/autoload.php", sprintf("<?php\n\nreturn require %s;\n", var_export(dirname(__DIR__) . '/vendor/autoload.php', true)));
        copy(dirname(__DIR__) . '/webspace/index.php', "$this->site/index.php");
        foreach (['pointers', 'cache', 'media'] as $folder) {
            is_dir("$this->site/$folder") || mkdir("$this->site/$folder");
        }
        touch("$this->site/pointers/00000001-" . self::RELEASE);

        $this->startServer();
    }

    protected function tearDown(): void
    {
        if (!isset($this->site)) {
            // The test skipped in its setUp before it made a Site.
            return;
        }
        foreach ($this->servers as $server) {
            proc_terminate($server);
            proc_close($server);
        }
        @unlink($this->serverLogFile());
        $this->tearDownFixtureSite();
    }

    /** The live release's folder, which holds `site/` and `vendor/`. */
    private function release(): string
    {
        return "$this->site/releases/" . self::RELEASE;
    }

    /**
     * @param array<string, string> $headers
     * @param string $from the loopback address the request comes from, such as `127.0.0.2`
     * @return array{status: int, headers: array<string, string>, body: string} header names in lower case
     */
    private function request(string $method, string $path, array $headers = [], string $body = '', string $from = '127.0.0.1'): array
    {
        $context = stream_context_create(['socket' => ['bindto' => "$from:0"]]);
        $socket = stream_socket_client("tcp://$this->address", $errorCode, $error, 5, STREAM_CLIENT_CONNECT, $context);
        Assert::assertIsResource($socket, "Could not connect to the test server: $error");
        // Long enough for a login, whose password hash is slow on purpose, on a CI machine under full load.
        stream_set_timeout($socket, 60);

        // HTTP/1.0, so the answer is never chunked and the server closes the connection after it.
        $request = "$method $path HTTP/1.0\r\n";
        $port = substr($this->address, strrpos($this->address, ':') + 1);
        foreach (['Host' => self::HOST . ":$port", 'Content-Length' => (string) strlen($body), ...$headers] as $name => $value) {
            $request .= "$name: $value\r\n";
        }
        $sent = hrtime(true);
        fwrite($socket, "$request\r\n$body");
        $response = stream_get_contents($socket);
        $timedOut = stream_get_meta_data($socket)['timed_out'];
        fclose($socket);
        Assert::assertIsString($response);

        [$head, $responseBody] = explode("\r\n\r\n", $response, 2) + [1 => ''];
        $lines = explode("\r\n", $head);
        if (preg_match('/\AHTTP\/1\.[01] \d{3}\b/', $lines[0]) !== 1) {
            Assert::fail(sprintf(
                "%s %s got %d bytes after %.1f s%s: %s\n%s\n%s",
                $method,
                $path,
                strlen($response),
                (hrtime(true) - $sent) / 1e9,
                $timedOut ? ', and the read timed out' : '',
                var_export(substr($lines[0], 0, 200), true),
                $this->serverStates(),
                $this->serverLog(),
            ));
        }
        $responseHeaders = [];
        foreach (array_slice($lines, 1) as $line) {
            [$name, $value] = explode(':', $line, 2) + [1 => ''];
            $responseHeaders[strtolower(trim($name))] = trim($value);
        }

        return ['status' => (int) substr($lines[0], 9, 3), 'headers' => $responseHeaders, 'body' => $responseBody];
    }

    /**
     * @param array<string, string> $headers
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function get(string $path, array $headers = []): array
    {
        return $this->request('GET', $path, $headers);
    }

    /** What the server wrote: its access log and every error PHP logged. */
    private function serverLog(): string
    {
        return (string) file_get_contents($this->serverLogFile());
    }

    /**
     * Whether each server process still runs, or how it ended. A dying process closes its sockets
     * before it can be reaped, so this gives each one up to a second to finish dying.
     */
    private function serverStates(): string
    {
        $states = [];
        foreach ($this->servers as $server) {
            $deadline = microtime(true) + 1;
            while (($status = proc_get_status($server))['running'] && microtime(true) < $deadline) {
                usleep(10_000);
            }
            $states[] = sprintf('%s (pid %d) %s', basename(explode(' ', $status['command'])[0]), $status['pid'], match (true) {
                $status['running'] => 'is running',
                $status['signaled'] => "was killed by signal {$status['termsig']}",
                default => "exited with {$status['exitcode']}",
            });
        }

        return implode("\n", $states);
    }

    private function serverLogFile(): string
    {
        return "$this->site.server.log";
    }

    private function startServer(): void
    {
        $this->address = self::freeAddress();
        $log = $this->serverLogFile();
        $this->spawn([PHP_BINARY, ...self::FRESH_CODE, '-S', $this->address, '-t', $this->site, "$this->site/index.php"], $log);
        $this->awaitServer();
    }

    /**
     * Stops the server and serves the Site from a fresh one, with $env added to its environment, as a
     * Deploy's switch to another release does, and with $php's options, such as a host's memory_limit.
     *
     * @param array<string, string> $env
     * @param list<string> $php
     */
    private function restartServer(array $env, array $php = []): void
    {
        foreach ($this->servers as $server) {
            proc_terminate($server);
            proc_close($server);
        }
        $this->servers = [];
        $this->serverEnv = $env;
        $this->address = self::freeAddress();
        $this->spawn([PHP_BINARY, ...self::FRESH_CODE, ...$php, '-S', $this->address, '-t', $this->site, "$this->site/index.php"], $this->serverLogFile(), $env);
        $this->awaitServer();
    }

    /** Asks the kernel for a free port; the server takes it over right after. */
    private static function freeAddress(): string
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        Assert::assertIsResource($probe);
        $address = (string) stream_socket_get_name($probe, false);
        fclose($probe);

        return $address;
    }

    /**
     * @param list<string> $command
     * @param array<string, string> $env added to this process's environment
     */
    private function spawn(array $command, string $log, array $env = []): void
    {
        $server = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, null, $env === [] ? null : $env + getenv());
        Assert::assertIsResource($server);
        $this->servers[] = $server;
    }

    private function awaitServer(): void
    {
        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline) {
            $socket = @stream_socket_client("tcp://$this->address", $errorCode, $error, 1);
            if ($socket !== false) {
                fclose($socket);

                return;
            }
            foreach ($this->servers as $server) {
                Assert::assertTrue(proc_get_status($server)['running'], "A test server exited:\n" . $this->serverLog());
            }
            usleep(20_000);
        }
        Assert::fail("The test server did not start:\n" . $this->serverLog());
    }
}
