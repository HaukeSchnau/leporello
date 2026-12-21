<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Assert;

/**
 * The webspace from FpmWebspace, served by Apache with mod_rewrite, as shared hosts run it.
 * Leporello's `.htaccess` is the only rule set in front of the docroot: the server config grants
 * the docroot with `AllowOverride All` and denies nothing itself.
 *
 * `LEPORELLO_TEST_HTTPD` names the httpd binary, whose `modules/` sit next to its `bin/`. Without
 * it the test is skipped, and the Apache check fails on skips.
 */
trait ApacheWebspace
{
    use FpmWebspace;

    /** Directives added to the end of Apache's server config, such as a host's own quirks. */
    private string $httpdDirectives = '';

    /** @var array<string, string> added to Apache's environment only, after `$serverEnvironment` */
    private array $httpdEnvironment = [];

    private function startServer(): void
    {
        $httpd = getenv('LEPORELLO_TEST_HTTPD');
        if ($httpd === false || !is_executable($httpd)) {
            Assert::markTestSkipped('Set LEPORELLO_TEST_HTTPD to an Apache httpd binary.');
        }
        $fastCgi = $this->startFpm();
        $this->address = self::freeAddress();
        $run = $this->serverRun();
        file_put_contents("$run/httpd.conf", $this->httpdConf(dirname($httpd, 2), $run, $fastCgi));
        $this->startWebServer([$httpd, '-f', "$run/httpd.conf", '-DFOREGROUND'], $this->httpdEnvironment);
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
            $this->httpdDirectives

            CONF;
    }
}
