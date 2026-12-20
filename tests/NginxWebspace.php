<?php

declare(strict_types=1);

namespace Leporello\Tests;

use PHPUnit\Framework\Assert;

/**
 * The webspace from FpmWebspace, served by nginx, which ignores `.htaccess`. Its config does what
 * the cache rule in `.htaccess` does, without the wake-up: an anonymous, cookie-free GET without a
 * query string gets the cached file if there is one, and every other request goes to PHP. No file
 * is served by its own name.
 *
 * `LEPORELLO_TEST_NGINX` names the nginx binary, whose `conf/` sits next to its `bin/`. Without it
 * the test is skipped, and the check that runs it fails on skips.
 */
trait NginxWebspace
{
    use FpmWebspace;

    private function startServer(): void
    {
        $nginx = getenv('LEPORELLO_TEST_NGINX');
        if ($nginx === false || !is_executable($nginx)) {
            Assert::markTestSkipped('Set LEPORELLO_TEST_NGINX to an nginx binary.');
        }
        $fastCgi = $this->startFpm();
        $this->address = self::freeAddress();
        $run = $this->serverRun();
        file_put_contents("$run/nginx.conf", $this->nginxConf(dirname($nginx, 2), $run, $fastCgi));
        $this->startWebServer([$nginx, '-p', $run, '-e', "$run/error.log", '-c', "$run/nginx.conf"]);
    }

    private function nginxConf(string $root, string $run, string $fastCgi): string
    {
        return <<<CONF
            daemon off;
            worker_processes 2;
            pid $run/nginx.pid;
            error_log $run/error.log warn;
            events {
                worker_connections 64;
            }
            http {
                log_format served '\$request_method \$request_uri \$status \$request_filename';
                access_log $run/access.log served;
                client_body_temp_path $run/body;
                fastcgi_temp_path $run/fastcgi;
                proxy_temp_path $run/proxy;
                scgi_temp_path $run/scgi;
                uwsgi_temp_path $run/uwsgi;
                types {
                    text/html html;
                }
                map "\$request_method:\$args:\$http_cookie:\$http_authorization" \$leporello_cache {
                    "GET:::" /cache\${uri}index.html;
                    default /.no-cache;
                }
                server {
                    listen $this->address;
                    root $this->site;
                    location / {
                        add_header Cache-Control no-cache;
                        try_files \$leporello_cache /index.php\$is_args\$args;
                    }
                    location = /index.php {
                        include $root/conf/fastcgi_params;
                        fastcgi_param SCRIPT_FILENAME \$document_root/index.php;
                        fastcgi_pass $fastCgi;
                    }
                }
            }

            CONF;
    }
}
