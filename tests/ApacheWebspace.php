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
 *
 * With `LEPORELLO_TEST_HOST=suexec`, Apache stands in for a shared host that behaves in four ways a
 * plain one does not: it maps the domain to the webspace with a rewrite rule of its own, which an
 * `[END]` in `.htaccess` stops on the internal redirect, so the visitor gets a 404. `%{DOCUMENT_ROOT}`
 * in rules is the server's own folder, not the webspace. PHP gets only the variables suexec lets
 * through. And after two rewrites, PHP's `REQUEST_URI` is no longer what the visitor asked for. The Apache checks run every test against both hosts.
 */
trait ApacheWebspace
{
    use FpmWebspace;

    /** Directives added to Apache's server config, such as a host's own quirks. They come before the rule by which a suexec host finds the webspace, which ends the rewriting. */
    private string $httpdDirectives = '';

    /** @var array<string, string> added to Apache's environment only, after `$serverEnvironment` */
    private array $httpdEnvironment = [];

    private function startServer(): void
    {
        $httpd = getenv('LEPORELLO_TEST_HTTPD');
        if ($httpd === false || !is_executable($httpd)) {
            Assert::markTestSkipped('Set LEPORELLO_TEST_HTTPD to an Apache httpd binary.');
        }
        $fastCgi = $this->startHostFpm();
        $this->address = FreeAddress::next();
        $run = $this->serverRun();
        file_put_contents("$run/httpd.conf", $this->httpdConf(dirname($httpd, 2), $run, $fastCgi));
        $this->startWebServer([$httpd, '-f', "$run/httpd.conf", '-DFOREGROUND'], $this->httpdEnvironment);
    }

    /** PHP-FPM as the host runs it: behind suexec, PHP starts by dropping the variables suexec would. */
    private function startHostFpm(): string
    {
        if (self::isSuexecHost()) {
            $this->fpmSettings['auto_prepend_file'] = __DIR__ . '/fixtures/hosts/suexec-environment.php';
        }

        return $this->startFpm();
    }

    private static function isSuexecHost(): bool
    {
        return getenv('LEPORELLO_TEST_HOST') === 'suexec';
    }

    private function httpdConf(string $root, string $run, string $fastCgi): string
    {
        $documentRoot = "DocumentRoot $this->site";
        if (self::isSuexecHost()) {
            is_dir("$run/htdocs") || mkdir("$run/htdocs");
            $documentRoot = "DocumentRoot $run/htdocs\nRewriteEngine On\nRewriteRule ^/(.*)$ $this->site/$1 [L]\n<Directory $run/htdocs>\nRequire all granted\n</Directory>";
        }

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
            $this->httpdDirectives
            $documentRoot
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
