<?php

declare(strict_types=1);

namespace Leporello\Http;

use Leporello\AtomicFiles;

/**
 * The webspace's `.htaccess`, which Leporello owns and rewrites from this template. Its rules run
 * in order: refuse hosts the Site does not allow, serve the HTML cache, and send every other
 * request to PHP. No file is ever served by its own name, so the web root is default-deny.
 */
final readonly class Htaccess
{
    /** @param list<string> $hosts the host names the Schema allows */
    public function __construct(private array $hosts) {}

    public function bytes(): string
    {
        $hosts = implode('|', array_map(static fn (string $host): string => str_replace('.', '\.', $host), $this->hosts));
        $cacheConditions = implode("\n", $this->cacheConditions());
        $phpFlags = implode(',', ['END', ...$this->phpEnvironment()]);

        // No <IfModule mod_rewrite.c>: without mod_rewrite, Apache answers 500 instead of serving files.
        return <<<HTACCESS
            # Written by Leporello from its template. Edits here are overwritten.
            RewriteEngine On
            RewriteBase /

            # Refuse hosts the Site does not answer on.
            RewriteCond %{HTTP_HOST} !^(?:$hosts)(?::[0-9]+)?$ [NC]
            RewriteRule ^ - [R=421,L]

            # mod_dir runs after these rules and would redirect a folder to its slash, which reveals
            # that the folder exists. So a folder without its slash is not found.
            RewriteCond %{REQUEST_FILENAME} -d
            RewriteCond %{REQUEST_URI} !/$
            RewriteRule ^ - [R=404,L]

            # The HTML cache: anonymous, cookie-free GETs without a query string.
            $cacheConditions
            RewriteCond %{DOCUMENT_ROOT}/cache%{REQUEST_URI}index.html -f
            RewriteRule ^ cache%{REQUEST_URI}index.html [END]

            # Everything else goes to PHP, which answers only for Pages.
            RewriteRule ^ index.php [$phpFlags]

            AddType "text/html; charset=utf-8" .html
            <IfModule mod_headers.c>
            	<FilesMatch "\\.html$">
            		Header set Cache-Control "no-cache"
            	</FilesMatch>
            </IfModule>

            HTACCESS;
    }

    public function isWrittenTo(string $docroot): bool
    {
        return @file_get_contents("$docroot/.htaccess") === $this->bytes();
    }

    /** Replaces the docroot's `.htaccess` by temp file and `rename`. The caller holds the Site lock. */
    public function writeTo(string $docroot, AtomicFiles $files): void
    {
        $files->replace("$docroot/.htaccess", $this->bytes());
    }

    /**
     * Variables for PHP, as `E=` flags. Apache prefixes them with `REDIRECT_` after the rewrite.
     *
     * @return list<string>
     */
    private function phpEnvironment(): array
    {
        // PHP-FPM never sees the Authorization header otherwise, and PHP must know what Apache knew.
        return ['E=HTTP_AUTHORIZATION:%{HTTP:Authorization}'];
    }

    /** @return list<string> the conditions every cache hit must meet */
    private function cacheConditions(): array
    {
        return [
            'RewriteCond %{REQUEST_METHOD} =GET',
            'RewriteCond %{QUERY_STRING} =""',
            'RewriteCond %{HTTP:Cookie} =""',
            'RewriteCond %{HTTP:Authorization} =""',
        ];
    }
}
