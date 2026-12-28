<?php

declare(strict_types=1);

namespace Leporello\Render;

use Leporello\Content\Ids;
use Leporello\Content\Page;
use Leporello\ContentError;
use Leporello\Design\ScreenUnits;
use Leporello\Forms\Inbox;
use Leporello\Forms\Outcome;
use Leporello\Media\Library;
use Leporello\Schema\Site;
use Leporello\SiteFiles;
use Leporello\TestHooks;

/**
 * Renders the Page at a URL path, in the language the path is in, through its Template.
 *
 * @phpstan-import-type OldAddress from OldAddresses
 */
final readonly class Renderer
{
    /** The ID of the Page that newPageFailures() renders. It is never stored, so it never clashes with a real one. */
    private const string NEW_PAGE = 'pg_00000000000000000000000000';

    /**
     * @param ?UrlTree $tree the Pages to render in place of the live ones, for a preview link
     * @param ?Library $library the media library to show in place of the live one, for a preview
     */
    public function __construct(private SiteFiles $site, private ?UrlTree $tree = null, private ?Library $library = null) {}

    /**
     * What $path serves: a Page, a part of its list, or its Feed. Null when no public Page answers the
     * canonical $path, or its list ends before that page. Its forms take posts only
     * on a webspace's live Site: in a preview and in an Export they show disabled.
     *
     * @param Dates|null $dates the clock the template reads, from dates(), for a caller that wants
     *     to know the boundaries it compared with
     * @param ?Outcome $outcome what became of this request's form post
     */
    public function render(string $path, ?Dates $dates = null, ?Outcome $outcome = null): ?Rendered
    {
        $tree = $this->tree();
        $address = $this->address($tree, $path);
        if ($address === null) {
            return null;
        }
        $schema = $this->site->schema();
        $forms = new Forms($this->tree === null && $this->site->webspace !== null ? Inbox::of($this->site) : null, $outcome);

        $rendered = $this->page($tree, $schema, self::dump($schema), $address, $dates ?? $this->dates(), forms: $forms);

        return $address->part->number > $address->part->count ? null : $rendered;
    }

    /**
     * What the canonical $path names, or null for nothing. A Page of its own comes before a part of
     * another's list. Whether a list has a page of that number, only rendering it says.
     */
    private function address(UrlTree $tree, string $path): ?Address
    {
        [$base, $format] = Feed::split($path) ?? [$path, null];
        $found = $tree->page($base);
        if ($format !== null) {
            return $found !== null && self::hasFeed($this->site->code, $found[0]->template, $format) ? new Address($found[0], $found[1], format: $format) : null;
        }
        $schema = $this->site->schema();
        $lang = self::language($path, $schema->sourceLanguage(), $schema->translationLanguages());
        $segments = explode('/', trim($path, '/'));
        $number = $found === null ? ListPart::number(end($segments), $lang) : null;
        $filter = null;
        if ($number !== null) {
            array_pop($segments);
            $found = $tree->page($base = self::path($segments));
        }
        if ($found === null && $segments !== []) {
            $filter = array_pop($segments);
            $found = $tree->page($base = self::path($segments));
        }
        if ($found === null) {
            return null;
        }
        $address = new Address($found[0], $found[1], new ListPart($filter, $number ?? 1));
        $template = $schema->template($found[0]->template);
        $allowed = ($address->part->number === 1 || $template?->pageSize() !== null) && ($filter === null || in_array($filter, $template?->filters($schema) ?? [], true));

        // Written back, so /aktuelles/seite-1/ is no second URL of /aktuelles/.
        return $allowed && $address->under($base) === $path ? $address : null;
    }

    /** @param list<string> $segments */
    private static function path(array $segments): string
    {
        return $segments === [] ? '/' : '/' . implode('/', $segments) . '/';
    }

    /** Whether the Pages of $template have a Feed in $format: a file beside the Template's own says so. */
    public static function hasFeed(string $code, string $template, string $format): bool
    {
        return isset(Feed::TYPES[$format]) && is_file("$code/site/templates/$template.$format.php");
    }

    /**
     * $page as the panel previews it, whether or not it is live yet, in the source language or in
     * $translation. Each Section's `<section>` names its path in `data-section`, and each element that
     * shows a Field's value names that Field in `data-leporello-field` (FieldTags). The Site Fields show on
     * the first Page, the home Page, whose own values get no tag then. Its styles measure the visitor's
     * screen and not the frame (ScreenUnits).
     */
    public function preview(Page $page, ?string $translation = null): string
    {
        $tree = $this->tree();
        $schema = $this->site->schema();
        $tags = new FieldTags();
        [$siteFields, $pageTags, $siteTags] = [$tree->site, $tags, $tags->forSite()];
        if ($page->id === Page::SITE) {
            [$siteFields, $pageTags, $siteTags] = [$page, null, $tags];
            [$page] = array_values($tree->pages())[0] ?? throw new ContentError('The Site has no Page to show its Site Fields on.');
        }

        return ScreenUnits::html($tags->apply($this->page($tree, $schema, self::dump($schema), new Address($page, $translation ?? $schema->sourceLanguage()), $this->dates(), $pageTags, siteFields: $siteFields, siteTags: $siteTags, all: $tags)->html));
    }

    /**
     * Renders all the Site has, for `check` and the Export: every Page in every language it exists in, each
     * part of its list with every page of it, and its Feeds. A Page that throws stands for the parts of its list.
     *
     * @param bool $drafts whether Pages no visitor can reach are among them
     * @return \Generator<int, array{at: string, url: string, address: Address, rendered: Rendered|\Throwable, boundary: ?int}> `at` is the Page's path in `content/`
     */
    public function all(bool $drafts): \Generator
    {
        $tree = $this->tree();
        $schema = $this->site->schema();
        $dump = self::dump($schema);
        // Nothing goes live meanwhile, so the Change log is read once for all.
        $replacements = new Replacements($this->site);
        foreach ($tree->pages() as $at => [$page, $urls]) {
            foreach ($urls as $lang => $base) {
                if (!$drafts && ($tree->page($base)[0] ?? null) !== $page) {
                    continue;
                }
                $addresses = [new Address($page, $lang)];
                foreach (array_keys(Feed::TYPES) as $format) {
                    if (self::hasFeed($this->site->code, $page->template, $format)) {
                        $addresses[] = new Address($page, $lang, format: $format);
                    }
                }
                for ($i = 0; $i < count($addresses); $i++) {
                    $address = $addresses[$i];
                    $url = $address->under($base);
                    if (($i > 0 && $tree->page($url) !== null) || ($address->format !== null && !Feed::isReachable($base, $address->format))) {
                        // A Page of its own is there, or something else that wins.
                        continue;
                    }
                    $dates = $this->dates();
                    try {
                        $rendered = $this->page($tree, $schema, $dump, $address, $dates, replacements: $replacements);
                    } catch (\Throwable $e) {
                        $rendered = $e;
                    }
                    yield ['at' => (string) $at, 'url' => $url, 'address' => $address, 'rendered' => $rendered, 'boundary' => $dates->nextBoundary()];
                    if ($rendered instanceof \Throwable || $address->format !== null) {
                        continue;
                    }
                    $part = $address->part;
                    foreach ($i === 0 ? $schema->template($page->template)?->filters($schema) ?? [] : [] as $filter) {
                        $addresses[] = new Address($page, $lang, new ListPart($filter));
                    }
                    for ($number = 2; $part->number === 1 && $number <= $part->count; $number++) {
                        $addresses[] = new Address($page, $lang, new ListPart($part->filter, $number));
                    }
                }
            }
        }
    }

    /**
     * Renders each Template a new Page can still have as the panel previews that Page before anyone fills it
     * in: each Field that has a default holds it, and the others are empty. No URL serves it here, since it
     * has no place yet.
     *
     * @return array<string, \Throwable> what each Template that failed threw, by its name
     */
    public function newPageFailures(): array
    {
        $tree = $this->tree();
        $schema = $this->site->schema();
        $dump = self::dump($schema);
        $replacements = new Replacements($this->site);
        $taken = array_map(static fn (array $entry): string => $entry[0]->template, $tree->pages());
        $failures = [];
        foreach ($schema->templateNames() as $name) {
            $template = $schema->template($name);
            if ($template === null || ($template->isOnce() && in_array($name, $taken, true))) {
                continue;
            }
            $page = Page::fromDecoded((object) [
                'format' => 1,
                'id' => self::NEW_PAGE,
                'template' => $name,
                'status' => 'listed',
                'fields' => (object) $template->defaults($this->site->now()),
            ], 'a new Page');
            try {
                $this->page($tree, $schema, $dump, new Address($page, $schema->sourceLanguage()), $this->dates(), replacements: $replacements);
            } catch (\Throwable $e) {
                $failures[$name] = $e;
            }
        }

        return $failures;
    }

    /**
     * The Page at $address through its Template, then through `site/layout.php`, which gets the
     * Template's HTML as `$body`, the design build's `<link>` as `$stylesheet` and the search client's
     * `<script>` as `$search`. A Feed has a template of its own and no layout.
     *
     * @param array<mixed> $dump the Schema dump, decoded to arrays
     * @param ?Page $siteFields the Page of the Site Fields to show in place of the tree's, for a preview
     * @param ?FieldTags $all for a preview: notes what the render reads of other Pages and of files
     */
    private function page(UrlTree $tree, Site $schema, array $dump, Address $address, Dates $dates, ?FieldTags $tags = null, Forms $forms = new Forms(), ?Replacements $replacements = null, ?Page $siteFields = null, ?FieldTags $siteTags = null, ?FieldTags $all = null): Rendered
    {
        [$page, $lang] = [$address->page, $address->lang];
        $translation = $lang === $dump['sourceLanguage'] ? null : $lang;
        $templates = is_array($dump['templates'] ?? null) ? $dump['templates'] : [];
        $template = $this->template($page->template, $templates, $address->format);
        $layout = "{$this->site->code}/site/layout.php";
        if (!is_file($layout)) {
            throw new ContentError('The Site has no site/layout.php.');
        }
        $links = new Links($tree, $lang, $this->library ?? Library::of($this->site), $replacements ?? new Replacements($this->site), $all);
        $headings = new HeadingIds();
        // What a list shows of a Page gets no tags: its Fields belong to that Page, not to the one being edited.
        $noted = static fn (Page $of): ?FieldTags => $all?->noting($tags !== null && $of->id === $page->id ? '' : $of->id);
        $values = fn (Page $page, Listing $pages, ?FieldTags $tags = null, ListPart $part = new ListPart()): Values
            => new Values($links, $dump, $schema, $this->site->code, $page, $translation, $dates, $pages, $headings, $tags ?? $noted($page), $forms, $siteFields ?? $tree->site, $siteTags, $part);
        $pages = new Listing($schema, $tree->pages(), $lang, $tree->origin, $page->id, $values);
        $menu = [];
        foreach ($tree->menu($lang) as [$item, $url]) {
            $title = $item->fieldIn('title', $translation);
            $menu[] = new MenuItem(new Url($item->id, '$path', $url, $tree->origin), new Text($item->id, 'title', is_string($title) ? $title : null, $noted($item)), static fn (): PageView => $values($item, $pages)->view());
        }

        TemplateClasses::load($this->site->code);
        $shown = $values($page, $pages, $tags, $address->part);
        $variables = [
            'page' => $shown->view(),
            'pages' => $pages,
            'dates' => $dates,
            'menu' => $menu,
        ] + $shown->site();

        $html = self::include($template, $variables);
        if ($address->format === null) {
            $html = self::include($layout, $variables + ['body' => $html, 'stylesheet' => self::stylesheet($this->site), 'search' => self::built($this->site, 'search.html')]);
        } elseif ($address->format === 'xml') {
            // A control character or a noncharacter pasted into a text, which HTML bears, would make the whole file unreadable.
            $html = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]|\xEF\xBF[\xBE\xBF]/', '', $html);
        }
        if ($address->format !== null || $address->part->path($lang) !== '') {
            // The cache knows a Page by its own URL. What else shows it goes with it this way.
            $pages->page($page->id);
        }

        return new Rendered($html, $forms->takesPosts(), [...$pages->shown(), ...$links->read()], $links->undeclaredCuts());
    }

    /** The `<link>` to the hashed bundle that `leporello build` writes; a Site without a design build has none. */
    public static function stylesheet(SiteFiles $site): string
    {
        return self::built($site, 'stylesheet.html');
    }

    /** A tag `leporello build` writes; a Site without a build has none. */
    private static function built(SiteFiles $site, string $file): string
    {
        $tag = @file_get_contents("$site->code/build/$file");

        return is_string($tag) ? $tag : '';
    }

    /** @return array<mixed> the Schema dump, decoded to arrays as `leporello build` writes it */
    public static function dump(Site $schema): array
    {
        $dump = json_decode(json_encode($schema->toDump(), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);

        return is_array($dump) ? $dump : [];
    }

    private function tree(): UrlTree
    {
        return $this->tree ?? UrlTree::of($this->site);
    }

    /**
     * Fresh date helpers for one render, at the current instant.
     *
     * @param ?string $moment the moment to render at instead, on the Site's wall clock: a Kit sample's
     */
    public function dates(?string $moment = null): Dates
    {
        $zone = $this->site->config()->zone;

        return new Dates($moment === null ? new \DateTimeImmutable('@' . TestHooks::time()) : new \DateTimeImmutable($moment, $zone), $zone);
    }

    /**
     * Where a canonical $path that serves no Page sends its visitor, with the status to send. An old URL
     * of a Page goes where the Page is now (Redirects), and one from before the Site ran on Leporello
     * where `site/redirects.php` says, which may also give a deleted Page's URL a new place. A path under
     * `/<lang>/` whose Page is there only in the source language goes to it with a 302: a Page without a
     * Translation is never an empty page, and the Translation may come. A Feed or a part of a list goes
     * along with its Page, so a calendar that parents subscribed to outlives a move.
     *
     * @return array{301|302, string}|array{410, null}|null
     */
    public function redirect(string $path): ?array
    {
        $tree = $this->tree();
        $to = $this->leaves($tree, $path);
        if ($to !== null) {
            return $to;
        }
        $feed = Feed::split(rtrim($path, '/'));
        foreach ($feed !== null ? [$feed[0]] : [dirname($path) . '/', dirname($path, 2) . '/'] as $base) {
            $to = $this->leaves($tree, $base);
            if ($to !== null && $to[1] !== null) {
                // `page-2` in one language is `seite-2` in another, so the part is read in the one and written in the other.
                $part = $feed !== null ? new ListPart() : ListPart::at(substr($path, strlen($base)), $this->languageOf($path));
                $url = $feed !== null ? Feed::at($to[1], $feed[1]) : $to[1] . $part->path($this->languageOf($to[1]));

                // Written back, so /aktuelles/seite-1/ stays the 404 it is where the list never moved.
                $isWritten = $feed !== null || $base . $part->path($this->languageOf($path)) === $path;

                return $isWritten && $this->address($tree, $url)?->part == $part ? [$to[0], $url] : null;
            }
        }

        return null;
    }

    private function languageOf(string $path): string
    {
        $schema = $this->site->schema();

        return self::language($path, $schema->sourceLanguage(), $schema->translationLanguages());
    }

    /** @return array{301|302, string}|array{410, null}|null where a Page that was at $path is, for redirect() */
    private function leaves(UrlTree $tree, string $path): ?array
    {
        $moved = Redirects::of($this->site, $tree)->at($path);
        if ($moved !== null && $moved[0] !== 410) {
            return $moved;
        }
        $address = $this->site->oldAddresses()[0]->at($path);
        $location = $tree->redirect($path);

        return ($address === null ? null : $this->leadsTo($address)) ?? $moved ?? ($location === null ? null : [302, $location]);
    }

    /**
     * Where an address with a query from before the Site ran on Leporello leads, such as `/?p=1003`, or
     * null. It goes before the Page at $path, which would ignore the query. The parameters that name the
     * address are gone from the `Location`, and the others stay. One that leads to a draft is a 404, not
     * the Page at $path.
     *
     * @return array{301|302, string}|array{404|410, null}|null
     */
    public function redirectQuery(string $path, string $query): ?array
    {
        $given = OldAddresses::parameters($query);
        $address = $given === [] ? null : $this->site->oldAddresses()[0]->at($path, $given);
        if ($address === null) {
            return null;
        }
        $to = $this->leadsTo($address) ?? [404, null];

        return $to[1] === null ? $to : [$to[0], OldAddresses::withQuery($to[1], OldAddresses::without($query, $address['query']))];
    }

    /**
     * The status and `Location` for an old address: for a Page as for its own old URLs, in the language of
     * the address. A media file's URL changes with its version, so a browser must not keep it: 302.
     *
     * @param OldAddress $address
     * @return array{301|302, string}|array{410, null}|null null when it leads to a draft, which nothing may give away
     */
    public function leadsTo(array $address): ?array
    {
        $to = substr($address['to'], 0, strcspn($address['to'], '?#'));
        if (Ids::isMedia($to)) {
            $url = Library::of($this->site)->url($to);

            return $url === null ? [410, null] : [302, $url];
        }
        if (!str_starts_with($to, 'pg_')) {
            return [301, $address['to']];
        }
        $schema = $this->site->schema();
        $source = $schema->sourceLanguage();
        $lang = self::language($address['path'], $source, $schema->translationLanguages());
        [$page, $urls] = $this->tree()->byId($to) ?? [null, []];

        return match (true) {
            $page === null => [410, null],
            $page->status === 'draft' => null,
            default => [isset($urls[$lang]) ? 301 : 302, ($urls[$lang] ?? $urls[$source]) . substr($address['to'], strlen($to))],
        };
    }

    /**
     * The URL of the Page that visitors see at a $path that serves none, in the language $path is in if
     * the Page has it: the one at `content/404/`. Null when the Site has none, or only a draft.
     */
    public function missingPage(string $path): ?string
    {
        $schema = $this->site->schema();
        $tree = $this->tree();
        $urls = $tree->urls(UrlTree::MISSING);
        $url = $urls[self::language($path, $schema->sourceLanguage(), $schema->translationLanguages())] ?? $urls[$schema->sourceLanguage()] ?? null;

        return $url === null || $tree->page($url) === null ? null : $url;
    }

    /**
     * The 404 or 410 page of a Site without a Page of its own for it (missingPage()), in the language $path
     * is in: the source language at the root, another language under `/<lang>/`. It links to the home Page.
     *
     * @param bool $gone whether the path had a Page that is gone (410) rather than none (404)
     */
    public function missing(string $path, bool $gone): string
    {
        $schema = $this->site->schema();
        $lang = self::language($path, $schema->sourceLanguage(), $schema->translationLanguages());
        [$title, $home] = $lang === 'de'
            ? [$gone ? 'Diese Seite gibt es nicht mehr' : 'Seite nicht gefunden', 'Zur Startseite']
            : [$gone ? 'This page is no longer here' : 'Page not found', 'To the home page'];
        $href = $lang === $schema->sourceLanguage() ? '/' : "/$lang/";

        return "<!doctype html>\n<html lang=\"$lang\">\n<meta charset=\"utf-8\">\n<title>$title</title>\n<h1>$title</h1>\n<p><a href=\"$href\">$home</a></p>\n</html>\n";
    }

    /**
     * The language a URL path is in: a translation language under `/<lang>/`, the source language elsewhere.
     *
     * @param list<string> $translations
     */
    public static function language(string $path, string $source, array $translations): string
    {
        $first = explode('/', $path)[1] ?? '';

        return in_array($first, $translations, true) ? $first : $source;
    }

    /** The ID of the public Page that $path shows, itself or a part of its list. */
    public function pageAt(string $path): ?string
    {
        return $this->address($this->tree(), $path)?->page->id;
    }

    /** Whether the canonical $path serves a Page, a part of its list or its Feed. A page after a list's last one counts too. */
    public function has(string $path): bool
    {
        return $this->address($this->tree(), $path) !== null;
    }

    /** Whether a visitor finds something at the canonical $path, for `check`. A numbered page is rendered to tell; one that throws is there, and `check` names it by itself. */
    public function serves(string $path): bool
    {
        $address = $this->address($this->tree(), $path);
        try {
            return $address !== null && ($address->part->number === 1 || $this->render($path) !== null);
        } catch (\Throwable) {
            return true;
        }
    }

    /**
     * The sitemap: every URL that serves a listed Page, in every language, and each filter of its list that a Page chose. The numbered pages stay out: they hold nothing
     * but links to Pages that are in it themselves.
     *
     * `lastmod` is when the Page or one below it last changed, since a Page usually lists those below it, and
     * the home Page shows some of all. A date that is too old would keep a search engine away from new entries.
     */
    public function sitemap(): string
    {
        $tree = $this->tree();
        $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n";
        $missing = $tree->urls(UrlTree::MISSING);
        $changed = LastChanges::of($this->site);
        $below = [];
        foreach ($tree->pages() as $at => [$page]) {
            // A draft's change gives nothing away.
            for ($path = (string) $at; $path !== '.' && $page->status !== 'draft' && isset($changed[$page->id]); $path = dirname($path)) {
                $below[$path] = max($below[$path] ?? '', $changed[$page->id]);
            }
        }
        $changes = [];
        foreach ($tree->pages() as $at => [$page]) {
            $changes[$page->id] = $at === 'home' && $below !== [] ? max($below) : $below[$at] ?? null;
        }
        foreach ($tree->live() as $url) {
            $page = $tree->page($url)[0] ?? null;
            // Whoever may open an unlisted Page has its link. The Page for paths without one has no path of its own.
            if ($page?->status !== 'listed' || in_array($url, $missing, true)) {
                continue;
            }
            $at = $changes[$page->id] ?? null;
            $lastmod = $at === null ? '' : '<lastmod>' . htmlspecialchars($at, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</lastmod>';
            foreach ([$url, ...$this->filled($tree, $url)] as $loc) {
                $xml .= '<url><loc>' . htmlspecialchars($tree->origin . $loc, ENT_XML1 | ENT_QUOTES, 'UTF-8') . "</loc>$lastmod</url>\n";
            }
        }

        return "$xml</urlset>\n";
    }

    /** @return list<array{string, Page, string, string}> each public Page whose Feed nobody can reach: its place in `content/`, the Page, the language and the Feed's URL */
    public function unreachableFeeds(): array
    {
        $unreachable = [];
        foreach ($this->tree()->pages() as $at => [$page, $urls]) {
            foreach ($urls as $lang => $url) {
                foreach (array_keys(Feed::TYPES) as $format) {
                    if (self::hasFeed($this->site->code, $page->template, $format) && !Feed::isReachable($url, $format)) {
                        $unreachable[] = [(string) $at, $page, $lang, Feed::at($url, $format)];
                    }
                }
            }
        }

        return $unreachable;
    }

    /** @return list<string> the URLs that filter the list of the Page at $url, for the options that a listed Page in its language chose */
    private function filled(UrlTree $tree, string $url): array
    {
        $schema = $this->site->schema();
        [$page, $lang] = $tree->page($url) ?? throw new \LogicException("No Page is at $url.");
        [$of, $field] = $schema->template($page->template)?->filter() ?? [null, ''];
        $chosen = [];
        foreach ($of === null ? [] : $tree->pages() as [$entry, $urls]) {
            if ($entry->template === $of && $entry->status === 'listed' && isset($urls[$lang])) {
                $isHidden = isset($schema->template($of)?->hidden((object) $entry->fields())[$field]);
                // A select with several options holds a list.
                array_push($chosen, ...($isHidden ? [] : array_values((array) $entry->field($field))));
            }
        }
        $chosen = array_filter($chosen, is_string(...));
        $filters = array_map(static fn (string $filter): string => "$url$filter/", array_intersect($schema->template($page->template)?->filters($schema) ?? [], $chosen));

        return array_values(array_filter($filters, static fn (string $at): bool => $tree->page($at) === null));
    }

    /**
     * Only a Template the Schema declares picks a file, so stored Content never names a path.
     *
     * @param array<mixed> $templates the dump's templates
     * @param ?string $format the Feed's, when it is one
     */
    private function template(string $name, array $templates, ?string $format): string
    {
        $path = "site/templates/$name" . ($format === null ? '' : ".$format") . '.php';
        $file = "{$this->site->code}/$path";
        if (!array_key_exists($name, $templates) || !is_file($file)) {
            throw new ContentError("The Template $name has no $path.");
        }

        return $file;
    }

    /**
     * Renders a template into a buffer, so a template that fails part-way sends
     * nothing, and any PHP warning fails it.
     *
     * @param array<string, mixed> $variables what the template sees, by name
     */
    public static function include(string $template, array $variables): string
    {
        $level = ob_get_level();
        ob_start();
        set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
            if ((error_reporting() & $severity) === 0) {
                return false;
            }
            throw new \ErrorException($message, 0, $severity, $file, $line);
        });
        try {
            (static function (string $templateFile, array $variables): void {
                extract($variables);
                require $templateFile;
            })($template, $variables);

            return (string) ob_get_clean();
        } finally {
            restore_error_handler();
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
    }
}
