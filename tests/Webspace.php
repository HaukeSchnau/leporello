<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Assert;

/**
 * The fixture Site laid out as a webspace and served by PHP's built-in server, one per test.
 * `$this->site` is the docroot, so `leporello()` and `read()` from FixtureSite work on it too.
 */
trait Webspace
{
    use FixtureSite {
        setUp as private setUpFixtureSite;
        tearDown as private tearDownFixtureSite;
    }

    private const string RELEASE = 'test';

    /** @var resource|null */
    private $server = null;

    private string $host;

    protected function setUp(): void
    {
        $this->setUpFixtureSite();

        // A Deploy uploads the release with what `leporello build` wrote.
        Assert::assertSame(0, $this->leporello(['build'])[0]);
        $release = $this->release();
        mkdir("$release/vendor", 0777, true);
        rename("$this->site/site", "$release/site");
        rename("$this->site/build", "$release/build");
        copy(dirname(__DIR__) . '/webspace/bootstrap.php', "$release/bootstrap.php");
        // The release's own vendor/ stands in for the one a Deploy uploads.
        file_put_contents("$release/vendor/autoload.php", sprintf("<?php\n\nreturn require %s;\n", var_export(dirname(__DIR__) . '/vendor/autoload.php', true)));
        copy(dirname(__DIR__) . '/webspace/index.php', "$this->site/index.php");
        foreach (['pointers', 'cache', 'media'] as $folder) {
            mkdir("$this->site/$folder");
        }
        touch("$this->site/pointers/00000001-" . self::RELEASE);

        $this->startServer();
    }

    protected function tearDown(): void
    {
        if ($this->server !== null) {
            proc_terminate($this->server);
            proc_close($this->server);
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
     * @return array{status: int, headers: array<string, string>, body: string} header names in lower case
     */
    private function request(string $method, string $path, array $headers = [], string $body = ''): array
    {
        $socket = stream_socket_client("tcp://$this->host", $errorCode, $error, 5);
        Assert::assertIsResource($socket, "Could not connect to the test server: $error");
        stream_set_timeout($socket, 10);

        // HTTP/1.0, so the answer is never chunked and the server closes the connection after it.
        $request = "$method $path HTTP/1.0\r\n";
        foreach (['Host' => $this->host, 'Content-Length' => (string) strlen($body), ...$headers] as $name => $value) {
            $request .= "$name: $value\r\n";
        }
        fwrite($socket, "$request\r\n$body");
        $response = stream_get_contents($socket);
        fclose($socket);
        Assert::assertIsString($response);

        [$head, $responseBody] = explode("\r\n\r\n", $response, 2) + [1 => ''];
        $lines = explode("\r\n", $head);
        Assert::assertMatchesRegularExpression('/\AHTTP\/1\.[01] \d{3}\b/', $lines[0]);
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

    private function serverLogFile(): string
    {
        return "$this->site.server.log";
    }

    private function startServer(): void
    {
        // Ask the kernel for a free port; the server takes it over right after.
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        Assert::assertIsResource($probe);
        $this->host = (string) stream_socket_get_name($probe, false);
        fclose($probe);

        $log = $this->serverLogFile();
        $server = proc_open(
            [PHP_BINARY, '-S', $this->host, '-t', $this->site, "$this->site/index.php"],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
            $pipes,
        );
        Assert::assertIsResource($server);
        $this->server = $server;

        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline) {
            $socket = @stream_socket_client("tcp://$this->host", $errorCode, $error, 1);
            if ($socket !== false) {
                fclose($socket);

                return;
            }
            Assert::assertTrue(proc_get_status($server)['running'], "The test server exited:\n" . $this->serverLog());
            usleep(20_000);
        }
        Assert::fail("The test server did not start:\n" . $this->serverLog());
    }
}
