<?php

declare(strict_types=1);

namespace Leporello\Http;

use Leporello\AtomicFiles;
use Leporello\Doctor;

/**
 * The webspace's `.htaccess`, which Leporello owns and rewrites from this template. Its rules run
 * in order: refuse hosts the Site does not allow, serve media files and the search index, serve the
 * HTML cache, and send every other request to PHP. Only a media file or a file of the search index
 * is served by its own name, and only under a name Leporello chose with an allowlisted extension,
 * so the web root is default-deny and nothing in `media/` or `search/` ever runs.
 */
final readonly class Htaccess
{
    /**
     * @param list<string> $hosts the host names the config allows
     * @param int|null $wakeUp the next wake-up as a Unix time, or null with nothing ahead
     * @param \DateTimeZone $apacheZone the zone of Apache's local time, which `%{TIME}` gives
     */
    public function __construct(
        private array $hosts,
        private ?int $wakeUp = null,
        private \DateTimeZone $apacheZone = new \DateTimeZone('UTC'),
    ) {}

    public function bytes(): string
    {
        $hosts = implode('|', array_map(static fn (string $host): string => str_replace('.', '\.', $host), $this->hosts));
        $cacheConditions = implode("\n", $this->cacheConditions());
        $phpFlags = implode(',', ['END', ...$this->phpEnvironment()]);
        $timeProbe = Doctor::TIME_PROBE_FILE;
        $timeProbePath = ltrim(Doctor::PROBES, '/') . 'time';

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

            # A media file of the library, or one of the widths written beside an image, by the name it
            # was stored under, while its record exists.
            RewriteCond %{DOCUMENT_ROOT}/media/$1/media.json -f
            RewriteCond %{REQUEST_FILENAME} -f
            RewriteRule ^media/(md_[0-9A-HJKMNP-TV-Z]{26})/[0-9a-f]{16}(?:-[1-9][0-9]{0,3})?\\.(?:jpg|png|webp|pdf)$ - [END]

            # The search index: each language's manifest, and the gzip files of its versions.
            RewriteCond %{REQUEST_FILENAME} -f
            RewriteRule ^search/[a-z]+(?:-[a-z]+)*/(?:manifest\\.json|[0-9a-f]{16}/(?:t/[0-9a-f]+|[mf]/[0-9]+)\\.gz)$ - [END]

            # The doctor check's %{TIME} probe. Its deadline has long passed, so a host that honours
            # %{TIME}, as the wake-up needs, hands the probe to PHP.
            RewriteCond %{TIME} <20000101000000
            RewriteRule ^$timeProbePath$ $timeProbe [END]

            # The HTML cache: anonymous, cookie-free GETs without a query string.
            $cacheConditions
            RewriteCond %{DOCUMENT_ROOT}/cache%{REQUEST_URI}index.html -f
            RewriteRule ^ cache%{REQUEST_URI}index.html [END]

            # Everything else goes to PHP, which answers only for Pages.
            RewriteRule ^ index.php [$phpFlags]

            AddType "text/html; charset=utf-8" .html
            AddType image/jpeg .jpg
            AddType image/png .png
            AddType image/webp .webp
            AddType application/pdf .pdf
            AddType application/json .json
            AddType application/gzip .gz
            # The search client inflates the index itself, so no host may have the browser inflate it first.
            RemoveEncoding .gz
            <IfModule mod_headers.c>
            	Header set X-Content-Type-Options "nosniff"
            	<FilesMatch "\\.(?:html|json)$">
            		Header set Cache-Control "no-cache"
            	</FilesMatch>
            	<FilesMatch "\\.pdf$">
            		Header set Content-Disposition "attachment"
            	</FilesMatch>
            	# A version of the search index is named by a hash of its files, so its files never change.
            	<If "%{REQUEST_URI} =~ m#^/search/[^/]+/[0-9a-f]{16}/#">
            		Header set Cache-Control "public, max-age=31536000, immutable"
            	</If>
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
        // PHP-FPM never sees the Authorization header otherwise, and PHP must know what Apache knew,
        // including its clock, from which PHP learns Apache's zone.
        return ['E=HTTP_AUTHORIZATION:%{HTTP:Authorization}', 'E=LEP_TIME:%{TIME}'];
    }

    /** @return list<string> the conditions every cache hit must meet */
    private function cacheConditions(): array
    {
        $conditions = [
            'RewriteCond %{REQUEST_METHOD} =GET',
            'RewriteCond %{QUERY_STRING} =""',
            'RewriteCond %{HTTP:Cookie} =""',
            'RewriteCond %{HTTP:Authorization} =""',
        ];
        if ($this->wakeUp === null) {
            return $conditions;
        }
        $wakeUp = new \DateTimeImmutable("@$this->wakeUp");
        $zone = $this->apacheZone->getName();

        // `<` compares as text, which is right because both sides have 14 digits. `-lt` compares
        // with atoi(), which overflows on 14 digits, so the cache would serve past every deadline.
        return [
            ...$conditions,
            '# wake-up at ' . $wakeUp->format('Y-m-d H:i:s') . " UTC, written in zone $zone",
            'RewriteCond %{TIME} <' . $wakeUp->setTimezone($this->apacheZone)->format('YmdHis'),
        ];
    }
}
