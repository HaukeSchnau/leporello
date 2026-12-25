<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Assert;

/**
 * The webspace from Webspace, served by a real web server in front of PHP-FPM, as hosts run it.
 * ApacheWebspace and NginxWebspace start the server. Both write the access log in one format, so
 * lastServed() reads either.
 *
 * PHP-FPM comes from the PHP that runs the tests.
 */
trait FpmWebspace
{
    use Webspace;

    /** How many access log lines lastServed() has seen. */
    private int $logged = 0;

    /** @var array<string, string> added to the environment of the web server, PHP-FPM and its workers */
    private array $serverEnvironment = [];

    /** @var array<string, string> PHP settings of the host, such as `memory_limit` */
    private array $fpmSettings = [];

    /** Starts PHP-FPM and returns the loopback address it listens on. */
    private function startFpm(): string
    {
        $fpm = dirname(PHP_BINARY) . '/php-fpm';
        Assert::assertTrue(is_executable($fpm), 'PHP-FPM must sit next to the PHP that runs the tests.');

        $run = $this->serverRun();
        mkdir($run);
        // FastCGI over loopback TCP: a socket path under the test's temp folder can pass the 108-byte limit.
        $fastCgi = FreeAddress::next();
        // PHP-FPM clears its workers' environment and sets only the variables named here.
        $workerEnvironment = implode("\n", array_map(static fn (string $name, string $value): string => "env[$name] = $value", array_keys($this->serverEnvironment), $this->serverEnvironment));
        $settings = implode("\n", array_map(static fn (string $name, string $value): string => "php_admin_value[$name] = $value", array_keys($this->fpmSettings), $this->fpmSettings));
        file_put_contents("$run/fpm.conf", <<<CONF
            [global]
            error_log = $run/fpm.log
            daemonize = no
            [www]
            listen = $fastCgi
            pm = static
            pm.max_children = 4
            catch_workers_output = yes
            decorate_workers_output = no
            php_admin_value[error_log] = $run/fpm.log
            php_admin_flag[log_errors] = on
            ; Without it, opcache runs a template for two seconds after a test changed it, when the file was older than that before.
            php_admin_value[opcache.revalidate_freq] = 0
            $workerEnvironment
            $settings

            CONF);
        $this->spawn([$fpm, '--nodaemonize', '--fpm-config', "$run/fpm.conf"], "$run/fpm.out", $this->serverEnvironment);
        $this->address = $fastCgi;
        $this->awaitServer();

        return $fastCgi;
    }

    /**
     * Starts the web server in front of PHP-FPM, listening on $this->address, and deploys.
     *
     * @param list<string> $command
     * @param array<string, string> $environment added for the web server only
     */
    private function startWebServer(array $command, array $environment = []): void
    {
        $this->spawn($command, $this->serverRun() . '/server.out', $environment + $this->serverEnvironment);
        $this->awaitServer();

        // The webspace starts without `.htaccess`, as after a first upload. Its first PHP request,
        // which a Deploy's health check makes, writes it. A query string keeps the cache empty.
        Assert::assertSame(200, $this->get('/?deployed')['status'], $this->serverLog());
        Assert::assertFileExists("$this->site/.htaccess");
        $this->logged = count($this->accessLog());
    }

    protected function tearDown(): void
    {
        foreach ($this->servers as $server) {
            proc_terminate($server);
            proc_close($server);
        }
        $this->servers = [];
        if (is_dir($this->serverRun())) {
            self::removeTree($this->serverRun());
        }
        $this->tearDownFixtureSite();
    }

    /** The access log, then every error the web server and PHP logged. */
    private function serverLog(): string
    {
        $log = '';
        foreach (['access.log', 'error.log', 'fpm.log', 'server.out', 'fpm.out'] as $file) {
            $path = $this->serverRun() . "/$file";
            $log .= "== $file\n" . (is_file($path) ? file_get_contents($path) : '');
        }

        return $log;
    }

    /**
     * What the server served for each request so far, in order: `<method> <path> <status> <file>`,
     * the file relative to the docroot. A request PHP answered names `index.php`; a cache hit names
     * the file under `cache/`.
     *
     * @return list<string>
     */
    private function accessLog(): array
    {
        $lines = file($this->serverRun() . '/access.log', FILE_IGNORE_NEW_LINES) ?: [];

        return array_map(fn (string $line): string => preg_replace('~^(\S+ \S+ \d+ )(?:proxy:fcgi://[^/]+)?' . preg_quote("$this->site/", '~') . '~', '$1', $line) ?? $line, $lines);
    }

    /**
     * The file the server served for the last request.
     *
     * @phpstan-impure
     */
    private function lastServed(): string
    {
        // The server logs a request after it sent the answer, so the line can trail the response.
        $deadline = microtime(true) + 2;
        do {
            $log = $this->accessLog();
            $last = end($log);
            if ($last !== false && count($log) > $this->logged) {
                $this->logged = count($log);

                return substr($last, strrpos($last, ' ') + 1);
            }
            usleep(10_000);
        } while (microtime(true) < $deadline);
        Assert::fail("The server logged no line for the last request:\n" . $this->serverLog());
    }

    /** The server's config, logs and pid files, outside the docroot. */
    private function serverRun(): string
    {
        return "$this->site.server";
    }
}
