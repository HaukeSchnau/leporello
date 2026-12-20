<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Assert;

/**
 * The webspace from Webspace, served by Apache with mod_rewrite and PHP-FPM, as shared hosts run
 * it. Leporello's `.htaccess` is the only rule set in front of the docroot: the server config grants
 * the docroot with `AllowOverride All` and denies nothing itself.
 *
 * `LEPORELLO_TEST_HTTPD` names the httpd binary, whose `modules/` sit next to its `bin/`. PHP-FPM
 * comes from the PHP that runs the tests. Without httpd the test is skipped, and the Apache check
 * fails on skips.
 */
trait ApacheWebspace
{
    use Webspace;

    /** How many access log lines lastServed() has seen. */
    private int $logged = 0;

    /** @var array<string, string> added to the environment of Apache, PHP-FPM and its workers */
    private array $serverEnvironment = [];

    private function startServer(): void
    {
        $httpd = getenv('LEPORELLO_TEST_HTTPD');
        if ($httpd === false || !is_executable($httpd)) {
            Assert::markTestSkipped('Set LEPORELLO_TEST_HTTPD to an Apache httpd binary.');
        }
        $fpm = dirname(PHP_BINARY) . '/php-fpm';
        Assert::assertTrue(is_executable($fpm), 'PHP-FPM must sit next to the PHP that runs the tests.');

        $run = $this->apacheRun();
        mkdir($run);
        // FastCGI over loopback TCP: a socket path under the test's temp folder can pass the 108-byte limit.
        $fastCgi = self::freeAddress();
        // PHP-FPM clears its workers' environment and sets only the variables named here.
        $workerEnvironment = implode("\n", array_map(static fn (string $name, string $value): string => "env[$name] = $value", array_keys($this->serverEnvironment), $this->serverEnvironment));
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
            $workerEnvironment

            CONF);
        $this->spawn([$fpm, '--nodaemonize', '--fpm-config', "$run/fpm.conf"], "$run/fpm.out", $this->serverEnvironment);
        $this->address = $fastCgi;
        $this->awaitServer();

        $this->address = self::freeAddress();
        file_put_contents("$run/httpd.conf", $this->httpdConf(dirname($httpd, 2), $run, $fastCgi));
        $this->spawn([$httpd, '-f', "$run/httpd.conf", '-DFOREGROUND'], "$run/httpd.out", $this->serverEnvironment);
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
        if (is_dir($this->apacheRun())) {
            self::removeTree($this->apacheRun());
        }
        $this->tearDownFixtureSite();
    }

    /** The access log, then every error Apache and PHP logged. */
    private function serverLog(): string
    {
        $log = '';
        foreach (['access.log', 'error.log', 'fpm.log', 'httpd.out', 'fpm.out'] as $file) {
            $path = $this->apacheRun() . "/$file";
            $log .= "== $file\n" . (is_file($path) ? file_get_contents($path) : '');
        }

        return $log;
    }

    /**
     * What Apache served for each request so far, in order: `<method> <path> <status> <file>`, the
     * file relative to the docroot. A request PHP answered names `index.php`; a cache hit names
     * the file under `cache/`.
     *
     * @return list<string>
     */
    private function accessLog(): array
    {
        $lines = file($this->apacheRun() . '/access.log', FILE_IGNORE_NEW_LINES) ?: [];

        return array_map(fn (string $line): string => preg_replace('~^(\S+ \S+ \d+ )(?:proxy:fcgi://[^/]+)?' . preg_quote("$this->site/", '~') . '~', '$1', $line) ?? $line, $lines);
    }

    /**
     * The file Apache served for the last request.
     *
     * @phpstan-impure
     */
    private function lastServed(): string
    {
        // Apache logs a request after it sent the answer, so the line can trail the response.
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
        Assert::fail("Apache logged no line for the last request:\n" . $this->serverLog());
    }

    private function apacheRun(): string
    {
        return "$this->site.apache";
    }

    private function httpdConf(string $root, string $run, string $fastCgi): string
    {
        return <<<CONF
            ServerRoot $root
            ServerName localhost
            Listen $this->address
            LoadModule mpm_event_module modules/mod_mpm_event.so
            LoadModule unixd_module modules/mod_unixd.so
            LoadModule authz_core_module modules/mod_authz_core.so
            LoadModule dir_module modules/mod_dir.so
            LoadModule mime_module modules/mod_mime.so
            LoadModule headers_module modules/mod_headers.so
            LoadModule log_config_module modules/mod_log_config.so
            LoadModule rewrite_module modules/mod_rewrite.so
            LoadModule proxy_module modules/mod_proxy.so
            LoadModule proxy_fcgi_module modules/mod_proxy_fcgi.so
            PidFile $run/httpd.pid
            ErrorLog $run/error.log
            LogLevel warn
            LogFormat "%m %U%q %>s %f" served
            CustomLog $run/access.log served
            TypesConfig /dev/null
            DirectoryIndex index.php
            DocumentRoot $this->site
            <Directory />
                AllowOverride None
                Require all denied
            </Directory>
            <Directory $this->site>
                AllowOverride All
                Require all granted
            </Directory>
            <FilesMatch "\\.php\$">
                SetHandler "proxy:fcgi://$fastCgi"
            </FilesMatch>

            CONF;
    }
}
