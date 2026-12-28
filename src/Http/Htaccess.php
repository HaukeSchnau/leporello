<?php

declare(strict_types=1);

namespace Leporello\Http;

use Leporello\AtomicFiles;
use Leporello\Doctor;
use Leporello\Media\Upload;
use Leporello\Render\Feed;

/**
 * The webspace's `.htaccess`, which Leporello owns and rewrites from this template. Its rules run
 * in order: refuse hosts the Site does not allow, serve media files and the search index, serve the
 * HTML cache, and send every other request to PHP. Only a media file or a file of the search index
 * is served by its own name, a media file while its version is the current one, and only under a name Leporello chose with an allowlisted extension,
 * so the web root is default-deny and nothing in `media/` or `search/` ever runs.
 *
 * Four things keep the rules working on shared hosts that map the domain to the webspace with
 * rewrite rules of their own and run PHP through suexec:
 *
 * - They end with `[L]`, never `[END]`, which would stop the host's rules too, so the visitor would get a
 *   404. After `[L]` the rules run again on the rewritten path, so some rules are for that second pass.
 * - They never read `%{DOCUMENT_ROOT}`, which may name another folder there.
 * - What PHP must know is set on the second pass, under names that start with `HTTP_`: suexec passes no
 *   others, and it drops the `REDIRECT_` copies of what the first pass set.
 * - A request reaches `index.php` in one rewrite. After a second one, PHP there takes the path in between
 *   for the visitor's. So the first pass checks whether a cached file exists. One that goes after that check
 *   takes a second rewrite, and CACHE_GONE_VARIABLE tells PHP.
 */
final readonly class Htaccess
{
    /**
     * Apache's `%{TIME}` for PHP. No client can send it: a header reaches PHP under a name in capitals.
     * Apache's own tables ignore case, though, and there the header `Leporello-Time` would replace the
     * value, so the rule sets it only on a request without that header.
     */
    public const string TIME_VARIABLE = 'HTTP_leporello_time';

    /**
     * Tells PHP that a refresh deleted the cached file while Apache was serving it. Named like
     * TIME_VARIABLE, so no client can send it either.
     */
    public const string CACHE_GONE_VARIABLE = 'HTTP_leporello_cache_gone';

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
        $mediaExtensions = Upload::EXTENSION;
        $mediaTypes = self::mediaTypes();
        $feeds = implode('|', array_keys(Feed::TYPES));
        $feedTypes = self::feedTypes();
        $time = self::TIME_VARIABLE;
        $cacheGone = self::CACHE_GONE_VARIABLE;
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
            # that the folder exists. So a folder without its slash is not found, and PHP writes that
            # answer, as it does for a path that doesn't exist.
            ErrorDocument 404 /index.php
            RewriteCond %{REQUEST_FILENAME} -d
            RewriteCond %{REQUEST_URI} !/$
            RewriteRule ^ - [R=404,L]

            # The second pass of a request the rules below sent to cache/. Only they set the variable, so
            # no visitor reaches a file in cache/ by its own name.
            RewriteCond %{ENV:REDIRECT_LEP_CACHE} =1
            RewriteCond %{REQUEST_FILENAME} -f
            RewriteRule ^cache/ - [L]

            # Apache answers 403 when it can't open a file it has just found. A refresh deletes cached files at
            # any time, so PHP renders the page then, as it does when the file is gone a moment earlier.
            <If "%{ENV:REDIRECT_LEP_CACHE} == '1'">
            	ErrorDocument 403 /index.php
            </If>
            RewriteCond %{ENV:REDIRECT_REDIRECT_LEP_CACHE} =1
            RewriteRule ^index\\.php$ - [E=$cacheGone:1]

            # A document's address ends in a name people can read, under which the browser saves it. The
            # second pass finds it by the name it was stored under.
            RewriteRule ^media/(md_[0-9A-HJKMNP-TV-Z]{26})/([0-9a-f]{16})/[^/]+\\.pdf$ media/$1/$2.pdf [L]

            # A media file of the library, or one of the widths written beside an image, by the name it
            # was stored under, while its record exists beside it and no mark says that the version is an old
            # one. PHP leads whoever asks for an old one to the current one.
            RewriteCond %{REQUEST_FILENAME} -f
            RewriteCond %{REQUEST_FILENAME} ^(.+/)([0-9a-f]{16})[^/]*$
            RewriteCond %1media.json -f
            RewriteCond %1%2.old !-f
            RewriteRule ^media/md_[0-9A-HJKMNP-TV-Z]{26}/[0-9a-f]{16}(?:-[1-9][0-9]{0,3})?\\.(?:$mediaExtensions)$ - [L]

            # The search index: each language's manifest, and the gzip files of its versions.
            RewriteCond %{REQUEST_FILENAME} -f
            RewriteRule ^search/[a-z]+(?:-[a-z]+)*/(?:manifest\\.json|[0-9a-f]{16}/(?:t/[0-9a-f]+|[mf]/[0-9]+)\\.gz)$ - [L]

            # The doctor check's %{TIME} probe. Its deadline has long passed, so a host that honours
            # %{TIME}, as the wake-up needs, hands the probe to PHP.
            RewriteCond %{TIME} <20000101000000
            RewriteRule ^$timeProbePath$ $timeProbe [L,E=LEP_CACHE:1]

            # The HTML cache: anonymous, cookie-free GETs without a query string, for a path a Page or its
            # Feed can have. The first two rules name the file, the third serves it if it exists.
            RewriteRule ^(?:[a-z0-9-]+/)*$ - [E=LEP_INDEX:index.html]
            $cacheConditions
            RewriteRule ^(?:[a-z0-9-]+/)*(?:[a-z0-9-]+\\.(?:$feeds))?$ cache/$0%{ENV:LEP_INDEX} [DPI,E=LEP_CACHE:1]
            RewriteCond %{ENV:LEP_CACHE} =1
            RewriteCond %{REQUEST_FILENAME} -f
            RewriteRule ^cache/ - [L]

            # Everything else goes to PHP, which answers only for Pages. The second pass gives PHP the
            # Authorization header, which it never sees otherwise, and what Apache's clock says.
            # A client that sends a header of the clock's name gets no clock instead of its own.
            RewriteCond %{HTTP:Leporello-Time} =""
            RewriteRule ^index\\.php(?:/|$) - [E=$time:%{TIME}]
            RewriteRule ^index\\.php(?:/|$) - [L,E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]
            RewriteRule ^ index.php [L]

            AddType "text/html; charset=utf-8" .html
            $mediaTypes
            $feedTypes
            AddType application/gzip .gz
            # The search client inflates the index itself, so no host may have the browser inflate it first.
            RemoveEncoding .gz
            <IfModule mod_headers.c>
            	Header set X-Content-Type-Options "nosniff"
            	<FilesMatch "\\.(?:html|$feeds)$">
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

    /** The type Apache sends each file of the media library as. */
    public static function mediaTypes(): string
    {
        return implode("\n", array_map(static fn (string $extension, string $type): string => "AddType $type .$extension", Upload::EXTENSIONS, array_keys(Upload::EXTENSIONS)));
    }

    /** The type Apache sends each Feed as, and the search index's manifest among the JSON. */
    public static function feedTypes(): string
    {
        return implode("\n", array_map(static fn (string $format, string $type): string => "AddType \"$type\" .$format", array_keys(Feed::TYPES), Feed::TYPES));
    }

    /** Whether the rules in the docroot keep old versions of media files from visitors. Those of a release before this one don't, and it marked none. */
    public static function hidesOldVersions(string $docroot): bool
    {
        return str_contains((string) @file_get_contents("$docroot/.htaccess"), 'RewriteCond %1%2.old !-f');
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
