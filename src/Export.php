<?php

declare(strict_types=1);

namespace Leporello;

use Leporello\Changes\Schedule;
use Leporello\Http\ApacheZone;
use Leporello\Http\Htaccess;
use Leporello\Http\OAuth;
use Leporello\Http\PanelBundle;
use Leporello\Mcp\Server;
use Leporello\Media\Upload;
use Leporello\Render\Address;
use Leporello\Render\Feed;
use Leporello\Render\Redirects;
use Leporello\Render\Renderer;
use Leporello\Render\UrlTree;
use Leporello\Search\SearchIndex;

/**
 * The Export: the whole Site as static files in `public/`, for a host without PHP. It holds every live
 * Page in every language it exists in, with its Feeds and each part of its list, the media files and widths those Pages show, the built CSS,
 * scripts, pictures and fonts, the sitemap, the 404 and 410 pages of each language, and the redirects
 * twice: as `.htaccess` rules for Apache, and as meta-refresh pages for hosts that read no `.htaccess`,
 * where a gone URL is simply not found.
 *
 * `public/.export.json`, the manifest, lists the Pages and redirects and carries the next wake-up:
 * the earliest pending `publishAt`, or the earliest date boundary a Page compared with. A static host
 * cannot wake itself, so whatever runs the Export (CI, the Fleet) runs it again then. A Page that reads
 * the clock is exported as it renders now.
 *
 * It reads Content and writes only `public/`: nothing goes live, and the Change log stays as it is.
 * A new Export replaces the last one whole, and a refused one leaves it as it was.
 *
 * @phpstan-type Redirect array{status: 301|302|410, location: string|null}
 * @phpstan-type Manifest array{wakeUp: string|null, zone: string, pages: list<string>, redirects: array<string, Redirect>}
 * @phpstan-type Problem array{page: string, link?: string, message: string}
 */
final readonly class Export
{
    /** A media file a Page names, as the webspace's `.htaccess` serves it: the current version or one of its widths. */
    private const string MEDIA = '~/media/(md_[0-9A-HJKMNP-TV-Z]{26})/([0-9a-f]{16}(?:-[1-9][0-9]{0,3})?\.(?:' . Upload::EXTENSION . '))\b~';
    /** A document at the address with a readable name at its end. */
    private const string DOCUMENT = '~(/media/md_[0-9A-HJKMNP-TV-Z]{26}/[0-9a-f]{16})/[^/"\'\s<>?#&]+\.pdf\b~';

    /** A root-relative URL in an attribute that makes the browser follow it. */
    private const string LINK = '~\b(?:href|src|action|formaction)\s*=\s*["\']?(/(?!/)[^"\'\s>?#]*)~i';

    /** The prefix of the paths only Leporello's PHP answers: the cron tick, the snapshot endpoint, the doctor's probes. */
    private const string SYSTEM_PREFIX = '/_leporello/';

    private string $root;

    public function __construct(private SiteFiles $site)
    {
        $this->root = dirname($site->content);
    }

    /**
     * Writes the Export to `public/`, or nothing when a Page fails or links to a path only PHP serves.
     *
     * @param bool $keepsPreviousIndex false after a redaction, whose old value the last search index may hold
     * @return array{manifest: Manifest}|array{error: string, problems: list<Problem>}
     */
    public function __invoke(bool $keepsPreviousIndex = true): array
    {
        $schema = $this->site->schema();
        $tree = UrlTree::of($this->site);
        // With the tree, so it isn't read again for each Page and each old address.
        $renderer = new Renderer($this->site, $tree);
        $source = $schema->sourceLanguage();
        $translations = $schema->translationLanguages();

        $files = [];
        $copies = [];
        $problems = [];
        $wakeUp = (new Schedule("{$this->site->content}/.changes/pending", $source))->next();
        $pages = [];
        foreach ($renderer->all(drafts: false) as ['url' => $url, 'address' => $address, 'rendered' => $rendered, 'boundary' => $boundary]) {
            if ($rendered instanceof \Throwable) {
                $problems[] = ['page' => $url, 'message' => $rendered->getMessage()];
                continue;
            }
            $wakeUp = $boundary === null ? $wakeUp : min($wakeUp ?? $boundary, $boundary);
            $pages[$url] = $address;
            $files[self::file($url)] = $rendered->html;
            $copies += $this->media($rendered->html);
            array_push($problems, ...self::phpOnlyLinks($url, $rendered->html));
        }
        if ($problems !== []) {
            $count = count($problems) === 1 ? '1 problem' : count($problems) . ' problems';

            return ['error' => "The Export has $count, so it wrote nothing.", 'problems' => $problems];
        }

        $redirects = $this->redirects($renderer, $tree, $source, $translations, $pages);
        foreach ([$source, ...$translations] as $lang) {
            $prefix = $lang === $source ? '/' : "/$lang/";
            $page = $renderer->missingPage($prefix);
            $files["{$prefix}404.html"] = $page === null ? $renderer->missing($prefix, false) : $files["{$page}index.html"];
            $files["{$prefix}410.html"] = $page === null ? $renderer->missing($prefix, true) : $files["{$page}index.html"];
        }
        [$index, $previousIndex] = SearchIndex::exported($this->site, $keepsPreviousIndex ? "$this->root/public" : null);
        $files += $index;
        $copies += $previousIndex;
        $files['/sitemap.xml'] = $renderer->sitemap();
        $files['/.htaccess'] = self::htaccess($this->queryRules($renderer), $redirects, $translations);
        $copies += $this->media($files['/.htaccess']);
        foreach (glob("{$this->site->code}/build/assets/*") ?: [] as $asset) {
            $copies['/assets/' . basename($asset)] = $asset;
        }
        foreach ($redirects as $url => ['location' => $location]) {
            // An old address such as /index.html may name a file of the Export, which then answers there.
            // A Feed's reader would take the page for the Feed, so an old one has the rule alone.
            if ($location !== null && str_ends_with($url, '/') && !isset($files[rtrim($url, '/')])) {
                $files["{$url}index.html"] = self::refresh(Renderer::language($url, $source, $translations), $location, str_starts_with($location, '/') ? $tree->origin . $location : $location);
            }
        }

        $pages = array_map(strval(...), array_keys($pages));
        sort($pages, SORT_STRING);
        $zone = ApacheZone::fromFile(@file_get_contents("$this->root/cache/.zone"))->zone;
        $manifest = [
            'wakeUp' => $wakeUp === null ? null : self::onWallClock($wakeUp, $zone),
            'zone' => $zone->getName(),
            'pages' => $pages,
            'redirects' => $redirects,
        ];
        $files['/.export.json'] = Json::encode($manifest);
        $this->write($files, $copies);

        return ['manifest' => $manifest];
    }

    private static function file(string $url): string
    {
        return str_ends_with($url, '/') ? "{$url}index.html" : $url;
    }

    /** Whether the Site has an Export, or what is left of one that was cut short. */
    public function exists(): bool
    {
        return is_dir("$this->root/public") || is_dir("$this->root/public.part") || is_dir("$this->root/public.old");
    }

    /**
     * The media files a Page names that the library holds, so a static host serves what the webspace serves.
     *
     * @return array<string, string> path in the Export => the file to copy
     */
    private function media(string $html): array
    {
        // Also where it was before its address had a name.
        preg_match_all(self::DOCUMENT, $html, $documents, PREG_SET_ORDER);
        preg_match_all(self::MEDIA, $html . implode(' ', array_map(static fn (array $document): string => " $document[1].pdf", $documents)), $matches, PREG_SET_ORDER);
        $copies = [];
        foreach ($matches as [$path, $id, $name]) {
            $file = "$this->root/media/$id/$name";
            if (is_file("$this->root/media/$id/media.json") && is_file($file)) {
                $copies[$path] = $file;
            }
        }
        foreach ($documents as [$path, $stored]) {
            if (isset($copies["$stored.pdf"])) {
                $copies[rawurldecode($path)] = $copies["$stored.pdf"];
            }
        }

        return $copies;
    }

    /**
     * Every link on a Page to a path only Leporello's PHP answers: the panel, the MCP endpoint, OAuth
     * and Leporello's own system paths. A static host has none of them, so the link would be dead.
     *
     * @return list<Problem>
     */
    private static function phpOnlyLinks(string $page, string $html): array
    {
        preg_match_all(self::LINK, $html, $matches);
        $problems = [];
        foreach (array_unique($matches[1]) as $link) {
            $prefix = match (true) {
                $link === '/panel', str_starts_with($link, PanelBundle::PREFIX) => PanelBundle::PREFIX,
                str_starts_with($link, self::SYSTEM_PREFIX) => self::SYSTEM_PREFIX,
                $link === Server::PATH, OAuth::handles($link) => $link,
                default => null,
            };
            if ($prefix !== null) {
                $problems[] = ['page' => $page, 'link' => $link, 'message' => "only the webspace serves $prefix, a static host has no PHP"];
            }
        }

        return $problems;
    }

    /**
     * What the webspace answers at each URL that serves no Page but leads somewhere: every old URL a Page
     * had (Redirects) or that `site/redirects.php` names without a query, and the source-language path of
     * each Page under `/<lang>/`, which goes to the Page in that language or, without a Translation, in the
     * source language. The Feeds of these Pages and the parts of their lists come along. A static host can't
     * match paths that were never Pages, so these are all the URLs the webspace redirects.
     *
     * @param list<string> $translations
     * @param array<string, Address> $pages what the Export serves, by URL
     * @return array<string, Redirect> by URL, sorted
     */
    private function redirects(Renderer $renderer, UrlTree $tree, string $source, array $translations, array $pages): array
    {
        $redirects = [];
        foreach (Redirects::of($this->site, $tree)->all() as $url => [$status, $location]) {
            $redirects[$url] = ['status' => $status, 'location' => $location];
        }
        foreach ($this->site->oldAddresses()[0]->all() as $address) {
            $url = $address['path'];
            // The order of Renderer::redirect(): a Page, then where a Page that was here went, then this.
            $open = $address['query'] === [] && !isset($pages[$url]) && !isset($pages[rtrim($url, '/')]) && ($redirects[$url]['location'] ?? null) === null;
            $to = $open ? $renderer->leadsTo($address) : null;
            if ($to !== null) {
                $redirects[$url] = ['status' => $to[0], 'location' => $to[1]];
            }
        }
        foreach ($tree->live() as $url) {
            if (($tree->page($url)[1] ?? null) !== $source) {
                continue;
            }
            foreach ($translations as $lang) {
                $location = $tree->redirect("/$lang$url");
                if ($location !== null && !isset($redirects["/$lang$url"])) {
                    $redirects["/$lang$url"] = ['status' => 302, 'location' => $location];
                }
            }
        }
        $below = [];
        foreach ($pages as $url => $address) {
            $base = $tree->href($address->page->id, $address->lang) ?? $url;
            if ($base !== $url) {
                $below[$base][$url] = $address;
            }
        }
        foreach ($redirects as $from => ['status' => $status, 'location' => $location]) {
            foreach ($below[$location] ?? [] as $url => $address) {
                $old = $address->under($from, Renderer::language($from, $source, $translations));
                if (!isset($redirects[$old])) {
                    $redirects[$old] = ['status' => $status, 'location' => $url];
                }
            }
        }
        // Last, so the parts below an address that a list took over still go where its old Page went, as on the webspace.
        $redirects = array_diff_key($redirects, $pages);
        ksort($redirects, SORT_STRING);

        return $redirects;
    }

    /**
     * The rules for the addresses of `site/redirects.php` with a query, which only `.htaccess` can redirect:
     * a file server sends the Page at the path. Parameters beside those that name the address get lost.
     */
    private function queryRules(Renderer $renderer): string
    {
        $rules = '';
        foreach ($this->site->oldAddresses()[0]->all() as $address) {
            if ($address['query'] === []) {
                continue;
            }
            foreach ($address['query'] as $name => $value) {
                $given = self::asSent((string) $name) . ($value === '' ? '=?' : '=' . self::asSent($value));
                $rules .= "RewriteCond %{QUERY_STRING} (?:^|&)$given(?:&|$)\n";
            }
            [$status, $location] = $renderer->leadsTo($address) ?? [404, null];
            $rules .= self::rule($address['path'], $status, $location, 'QSD');
        }

        return $rules;
    }

    /** A pattern for $text as a browser sends it in a query: a space as + or %20, and other signs percent-encoded or, where that is allowed, as they are. */
    private static function asSent(string $text): string
    {
        return (string) preg_replace_callback('/[^A-Za-z0-9_-]/', static function (array $sign): string {
            $encoded = '(?i:' . rawurlencode($sign[0]) . ')';

            return match (true) {
                $sign[0] === ' ' => '(?:\+|%20)',
                $sign[0] === '.', $sign[0] === '~' => preg_quote($sign[0]),
                str_contains("!$'()*,/:;=?@[]^`{|}", $sign[0]) => '(?:' . preg_quote($sign[0]) . "|$encoded)",
                default => $encoded,
            };
        }, $text);
    }

    /** The rule for one URL that serves no Page. */
    private static function rule(string $url, int $status, ?string $location, string $flag = ''): string
    {
        // `/?`: the same rule takes the URL without its slash, so that is one hop too.
        $pattern = '^' . strtr(preg_quote(trim($url, '/')), [' ' => '\x20', '"' => '\x22']) . ($url === '/' ? '$' : '/?$');
        if ($location === null) {
            return "RewriteRule $pattern - [" . ($status === 404 ? 'R=404,L' : 'G') . "]\n";
        }
        // mod_rewrite reads % and $ in a target as references, and escapes a # unless told not to.
        $to = strtr($location, ['%' => '\%', '$' => '\$']);
        $flags = implode(',', array_filter(["R=$status", 'L', $to === $location && !str_contains($location, '#') ? '' : 'NE', $flag]));

        return "RewriteRule $pattern $to [$flags]\n";
    }

    /**
     * `.htaccess` for a static Apache host: the redirects, then the 404 and 410 pages in the language
     * of the path, then types and headers as the webspace sends them.
     *
     * @param string $rules those for addresses with a query, which go first
     * @param array<string, Redirect> $redirects
     * @param list<string> $translations
     */
    private static function htaccess(string $rules, array $redirects, array $translations): string
    {
        foreach ($redirects as $url => ['status' => $status, 'location' => $location]) {
            $rules .= self::rule($url, $status, $location);
        }
        $errors = "ErrorDocument 404 /404.html\nErrorDocument 410 /410.html\n";
        foreach ($translations as $lang) {
            $errors .= "<If \"%{REQUEST_URI} =~ m#^/$lang/#\">\n\tErrorDocument 404 /$lang/404.html\n\tErrorDocument 410 /$lang/410.html\n</If>\n";
        }

        $mediaTypes = Htaccess::mediaTypes();
        $feedTypes = Htaccess::feedTypes();
        $feeds = implode('|', array_keys(Feed::TYPES));

        return <<<HTACCESS
            # Written by leporello export. Edits here are overwritten.
            RewriteEngine On
            RewriteBase /

            # The manifest is for whatever runs the Export, not for visitors.
            RewriteRule ^\\.export\\.json$ - [R=404,L]

            # Old URLs of Pages, addresses from before Leporello, and Pages under a language they have no Translation into.
            $rules
            $errors
            AddType "text/html; charset=utf-8" .html
            AddType "text/css; charset=utf-8" .css
            AddType "text/javascript; charset=utf-8" .js
            AddType font/woff2 .woff2
            AddType font/woff .woff
            AddType image/svg+xml .svg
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
            	# Their names hold a hash of their bytes, so a name never changes what it serves. So does a version of the search index.
            	<If "%{REQUEST_URI} =~ m#^/(assets|media|search/[^/]+/[0-9a-f]{16})/#">
            		Header set Cache-Control "public, max-age=31536000, immutable"
            	</If>
            </IfModule>

            HTACCESS;
    }

    /** A redirect for a host that reads no `.htaccess`: a page that sends the browser on at once, and asks search engines to index the target. */
    private static function refresh(string $lang, string $location, string $canonical): string
    {
        $title = $lang === 'de' ? 'Weiter zur Seite' : 'Continue to the page';
        $location = htmlspecialchars($location, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $canonical = htmlspecialchars($canonical, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return <<<HTML
            <!doctype html>
            <html lang="$lang">
            <meta charset="utf-8">
            <meta name="robots" content="noindex">
            <meta http-equiv="refresh" content="0; url=$location">
            <link rel="canonical" href="$canonical">
            <title>$title</title>
            <p><a href="$location">$title</a></p>
            </html>

            HTML;
    }

    /** RFC 3339 on the wall clock of $zone, with `Z` for UTC. */
    private static function onWallClock(int $time, \DateTimeZone $zone): string
    {
        $wallClock = (new \DateTimeImmutable("@$time"))->setTimezone($zone);

        return $zone->getName() === 'UTC' ? $wallClock->format('Y-m-d\TH:i:s\Z') : $wallClock->format(DATE_RFC3339);
    }

    /**
     * Builds the Export in `public.part/`, then swaps it in for `public/`, so a crash or a failed write
     * never leaves half an Export where the last one was. Leftovers of a cut-short run go first.
     *
     * @param array<string, string> $files path in the Export => bytes
     * @param array<string, string> $copies path in the Export => the file to copy
     */
    private function write(array $files, array $copies): void
    {
        $part = "$this->root/public.part";
        $old = "$this->root/public.old";
        foreach ([$part, $old] as $leftover) {
            self::remove($leftover);
        }
        foreach ($files + $copies as $path => $from) {
            $to = $part . $path;
            if (!is_dir(dirname($to)) && !mkdir(dirname($to), 0777, true) && !is_dir(dirname($to))) {
                throw new \RuntimeException('Could not create ' . dirname($to) . '.');
            }
            if (isset($files[$path]) ? file_put_contents($to, $from) === false : !copy($from, $to)) {
                throw new \RuntimeException("Could not write $to.");
            }
        }
        if (is_dir("$this->root/public") && !rename("$this->root/public", $old)) {
            throw new \RuntimeException('Could not move the last Export aside.');
        }
        if (!rename($part, "$this->root/public")) {
            throw new \RuntimeException('Could not move the Export to public/.');
        }
        self::remove($old);
    }

    private static function remove(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (array_diff(scandir($path) ?: [], ['.', '..']) as $entry) {
                self::remove("$path/$entry");
            }
            rmdir($path);
        } elseif (file_exists($path) || is_link($path)) {
            unlink($path);
        }
    }
}
